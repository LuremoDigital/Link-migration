<?php

namespace luremo\linkmigrator\console\controllers;

use Craft;
use craft\base\ElementInterface;
use craft\console\Controller;
use craft\elements\Category;
use craft\elements\Entry;
use craft\helpers\Console;
use luremo\linkmigrator\LinkMigrator;
use luremo\linkmigrator\models\AuditResult;
use luremo\linkmigrator\models\ContentMigrationResult;
use luremo\linkmigrator\models\FieldAudit;
use luremo\linkmigrator\models\FieldPlan;
use luremo\linkmigrator\services\AgentPromptService;
use luremo\linkmigrator\services\ContentMigrationService;
use yii\base\InvalidConfigException;
use yii\console\ExitCode;

/**
 * Walks through the whole migration, and continues where it stopped.
 */
class GuideController extends Controller
{
    private const COMMAND = 'php craft link-migrator';
    private const REVIEW_URL = 'https://console.craftcms.com/accounts/me/plugin-store/reviews/link-migrator';
    /** Problems with the same cause are listed together, with this many examples. */
    private const EXAMPLE_LIMIT = 5;

    /**
     * Only an edit of the link itself solves these, and nobody can edit a revision. A failed save, an unknown
     * warning, or a warning that an update or a setting solves is no reason to remove revisions.
     */
    private const REVISION_WARNINGS = [
        ContentMigrationService::ALIAS_WARNING,
        ContentMigrationService::CUSTOM_FIELDS_WARNING,
        ContentMigrationService::TYPE_WARNING,
        ContentMigrationService::TYPE_AS_URL_WARNING,
        ContentMigrationService::MISSING_ELEMENT_WARNING,
    ];

    /** @var string|null The handle of the only source field to migrate. */
    public ?string $field = null;

    private AuditResult $audit;
    /** @var FieldPlan[] */
    private array $plans = [];
    private bool $hasBackup = false;

    // What this run found for the prompt for a coding agent.
    private bool $hasManualWork = false;
    private bool $isBlockedByRevision = false;
    private bool $isBlockedByTrashedRevision = false;
    /** @var int[] The elements with a problem that are an old revision, or are in one */
    private array $revisionIds = [];
    private array $problems = [];
    private array $templateChanges = [];
    /** @var array<string, string[]> The field handles for each action that failed */
    private array $failedFields = [];
    /** @var array<string, string> The JSON report of each action */
    private array $reports = [];

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'field'];
    }

    public function optionAliases(): array
    {
        return [...parent::optionAliases(), 'f' => 'field'];
    }

    /**
     * Migrates Hyper, Typed Link and Linkit fields to Craft's Link field, one confirmed step at a time.
     *
     * Run it again at any time to continue. Without an interactive terminal it only shows
     * how far each field is.
     */
    public function actionIndex(): int
    {
        if (Craft::$app->getProjectConfig()->areChangesPending()) {
            $this->failure('This environment has project config changes that are not applied yet. Run `php craft project-config/apply`, then `' . self::COMMAND . '` again.');
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->heading('1 of 5', 'Check');
        $this->refresh();

        if ($this->audit->fields === []) {
            if ($this->field !== null) {
                $this->failure("There is no Hyper, Typed Link or Linkit field with the handle `{$this->field}`.");
                return ExitCode::UNSPECIFIED_ERROR;
            }
            $this->success('There are no Hyper, Typed Link or Linkit fields here.');
            return ExitCode::OK;
        }

        $this->showPlans();

        if (!$this->interactive) {
            $this->line('Nothing was changed. Run `' . self::COMMAND . '` in a terminal to continue, or use the separate `link-migrator/migrate` commands in a script.');
            return ExitCode::OK;
        }

        if ($this->plansAt(FieldPlan::STEP_TOO_EARLY) !== []) {
            $this->failure('For the fields marked “too early”, the source field was removed from the layouts before the content of this environment was copied. Do not edit content now: saving an entry drops its old link. Deploy the previous project config again, run `' . self::COMMAND . '` here, and only then deploy the final project config.');
            return ExitCode::UNSPECIFIED_ERROR;
        }

        foreach ([$this->prepare(...), $this->content(...), $this->otherEnvironments(...), $this->templates(...), $this->finalize(...)] as $step) {
            $exitCode = $step();
            if ($exitCode !== null) {
                break;
            }
        }
        $exitCode ??= $this->finish();
        $this->showAgentPrompt();

        return $exitCode;
    }

    private function prepare(): ?int
    {
        $new = $this->plansAt(FieldPlan::STEP_PREPARE);
        $deployed = $this->plansAt(FieldPlan::STEP_ADOPT);
        $waiting = $this->plansAt(FieldPlan::STEP_WAIT);

        if ($waiting !== []) {
            $this->failure(sprintf(
                'The native field for %s is not in this environment, and fields cannot be changed here. Run `%s` where you normally edit fields, deploy the project config, and then run it here again.',
                $this->handles($waiting),
                self::COMMAND,
            ));
            return ExitCode::UNSPECIFIED_ERROR;
        }

        if ($new === [] && $deployed === []) {
            return null;
        }

        $this->heading('2 of 5', 'Add the native fields');
        $service = LinkMigrator::$plugin->getFieldMigration();

        if ($new !== []) {
            $preview = $service->migrate($this->auditOf($new), ['dryRun' => true]);
            foreach ([...$preview->migrated, ...$preview->skipped] as $item) {
                $this->line(sprintf('  %s  →  %s', $item['field'], $item['target'] ?? '?'));
            }
            $this->line('Each native field is placed next to its source field. Nothing is removed, and your templates keep working.');
            $this->line('Editors keep using the source field until the switch. The native one is labeled “new, not in use yet”.');
        }
        foreach ($deployed as $plan) {
            $this->line("  {$plan->field->handle}  →  {$plan->targetHandle} (already here through the project config)");
        }

        if (!$this->confirmWrite($new !== [] ? 'Add these fields now?' : 'Use these fields now?')) {
            return $this->stop();
        }

        $results = [];
        if ($new !== []) {
            $results['prepare-fields'] = $service->migrate($this->auditOf($new), []);
            // A question follows, so do not leave the config lock and unsaved changes open.
            Craft::$app->getProjectConfig()->flush();
        }
        if ($deployed !== []) {
            $results['adopt-prepared'] = $service->adoptPrepared($this->auditOf($deployed), []);
        }

        $errors = [];
        foreach ($results as $action => $result) {
            $report = LinkMigrator::$plugin->getReport()->beginRun($action, false, false);
            LinkMigrator::$plugin->getReport()->writeFieldResult($report, $result);
            if ($result->hasErrors()) {
                $this->hasManualWork = true;
                $this->failedFields[$action] = array_column($result->errors, 'field');
                $this->reports[$action] = $this->relativePath($report->jsonPath);
            }
            foreach ($result->warnings as $item) {
                $this->warning("{$item['field']}: " . implode(' ', $item['warnings']));
            }
            array_push($errors, ...$result->errors);
        }

        $this->refresh();
        if ($errors !== []) {
            foreach ($errors as $item) {
                $this->failure("{$item['field']}: {$item['reason']}");
            }
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->success('The native fields are in place.');
        return null;
    }

    private function content(): ?int
    {
        $plans = $this->plansAt(FieldPlan::STEP_CONTENT, FieldPlan::STEP_FINALIZE);
        if ($plans === []) {
            return null;
        }

        $this->heading('3 of 5', 'Copy the content');
        $service = LinkMigrator::$plugin->getContentMigration();
        $preview = $service->migrate($this->auditOf($plans), ['dryRun' => true]);

        if ($preview->migratedCount === 0 && $this->problems($preview) === [] && $this->plansAt(FieldPlan::STEP_CONTENT) === []) {
            $this->showRevisionLosses($preview);
            $this->showRevisionTexts($preview);
            $this->success('All content is copied and up to date.');
            return null;
        }

        $this->line($preview->migratedCount > 0
            ? sprintf('%s to copy, counting every site, draft and revision. The source values are not changed.', $this->count($preview->migratedCount, 'link'))
            : 'There is nothing left to copy, but the content has not been checked yet.');
        $this->showDeadLinks($preview);
        $this->showRevisionLosses($preview);
        $this->showRevisionTexts($preview);
        $this->showProblems($preview);

        if (!$this->confirmWrite('Copy and check the content now?')) {
            return $this->stop();
        }

        $result = $service->migrate($this->auditOf($plans), ['createBackup' => true]);
        $report = LinkMigrator::$plugin->getReport()->beginRun('content', false, false);
        LinkMigrator::$plugin->getReport()->writeContentResult($report, $result);
        $this->refresh();

        $blocked = $this->plansAt(FieldPlan::STEP_CONTENT);
        $ready = $this->plansAt(FieldPlan::STEP_FINALIZE);
        $summary = $result->migratedCount > 0 ? $this->count($result->migratedCount, 'link') . ' copied.' : '';
        if ($result->migratedCount > $preview->migratedCount) {
            $summary .= sprintf(' %d of them are in revisions that Craft made while saving.', $result->migratedCount - $preview->migratedCount);
        }
        if ($blocked === []) {
            $exceptions = array_keys(array_filter([
                'texts without a destination' => $result->revisionTextCount,
                'lost attributes or custom fields' => $result->revisionLossCount,
            ]));
            $exception = $exceptions !== [] ? ', apart from the ' . implode(' and ', $exceptions) . ' in old revisions' : '';
            $this->success(trim("$summary Every link was read back and matches its source$exception."));
            return null;
        }

        $this->warning(trim("$summary These still need your attention:"));
        $this->problems = $this->showProblems($result);
        $this->hasManualWork = true;
        $this->reports['content'] = $this->relativePath($report->jsonPath);
        $this->line("Full report: {$report->reportPath}");

        if ($ready === [] || !$this->confirm(sprintf('Go on without %s for now?', $this->handles($blocked)))) {
            return $this->stop('Fix the links above, then run');
        }

        return null;
    }

    private function otherEnvironments(): ?int
    {
        if ($this->plansAt(FieldPlan::STEP_FINALIZE) === []) {
            return null;
        }

        if (!LinkMigrator::$plugin->getPlan()->canChangeFields()) {
            // An unsupported field with a native field was prepared elsewhere, so the switch will reach it too.
            $blocked = array_values(array_filter(
                $this->plansAt(FieldPlan::STEP_CONTENT, FieldPlan::STEP_UNSUPPORTED),
                static fn(FieldPlan $plan) => $plan->step === FieldPlan::STEP_CONTENT || $plan->targetHandle !== null,
            ));
            if ($blocked !== []) {
                $this->hasManualWork = true;
                $this->warning(sprintf(
                    'This environment is not ready yet. Ready: %s. Not ready: %s. Do not deploy a project config that removes the fields that are not ready: their links would be lost.',
                    $this->handles($this->plansAt(FieldPlan::STEP_FINALIZE)),
                    $this->handles($blocked),
                ));
                return $this->stop('Solve what is listed above for these fields, then run');
            }
            if ($this->field !== null) {
                $this->success("{$this->field} is ready in this environment. Run `" . self::COMMAND . '` without `--field` to check the other fields.');
                return ExitCode::OK;
            }
            $this->success('This environment is ready. When all your environments are, run `' . self::COMMAND . '` where you normally edit fields to finish the migration.');
            return ExitCode::OK;
        }

        $this->line('Does this site also run somewhere else, such as staging or production?');
        $this->line('  only   no, this is the only environment');
        $this->line('  done   yes, and `' . self::COMMAND . '` says that each of them is ready');
        $this->line('  todo   yes, and their content still has to be copied');
        $answer = $this->select('Your answer', [
            'only' => 'This is the only environment',
            'done' => 'The other environments are ready',
            'todo' => 'The other environments still have to be done',
        ], 'todo');

        if ($answer !== 'todo') {
            return null;
        }

        $this->line('Do this first:');
        $this->line('  1. Commit `config/project` and deploy it. Do not change your templates yet.');
        $this->line('  2. In each other environment, run `php craft project-config/apply` and then `' . self::COMMAND . '`.');
        $this->line('  3. When each of them says it is ready, run `' . self::COMMAND . '` here again and answer `done`.');
        return ExitCode::OK;
    }

    private function templates(): ?int
    {
        $plans = $this->plansAt(FieldPlan::STEP_FINALIZE);
        if ($plans === []) {
            return null;
        }

        $this->heading('4 of 5', 'Check your templates');
        $audit = LinkMigrator::$plugin->getAudit();
        $handles = array_merge(...array_map(static fn(FieldPlan $plan) => $plan->field->templateHandles(), $plans));
        $changes = [];
        foreach ($audit->findMismatchReferences(
            array_values(array_unique($handles)),
            $audit->linkitHandles(array_map(static fn(FieldPlan $plan) => $plan->field, $plans)),
        ) as $item) {
            $place = $this->relativePath($item['file']) . ':' . $item['line'];
            $note = "`{$item['pattern']}` becomes {$item['replacement']}";
            $changes[$place][$item['snippet']][] = $note;
            // Direct Linkit output includes the actual Twig expression in both parts of the note.
            $this->templateChanges[$place][] = str_starts_with($item['pattern'], '{{')
                ? 'Replace direct Linkit output with the native link renderer and handle empty links.'
                : $note;
        }

        $renamed = $this->renamedPlans($plans);
        foreach ($renamed as $plan) {
            foreach ($audit->findHandleReferences($plan->field->templateHandles()) as $handle => $references) {
                foreach ($references as $item) {
                    $place = $this->relativePath($item['file']) . ':' . $item['line'];
                    $note = "`$handle` becomes `{$plan->targetHandle}`";
                    $changes[$place][$item['snippet']][] = $note;
                    $this->templateChanges[$place][] = $note;
                }
            }
        }

        $kept = array_udiff($plans, $renamed, static fn($a, $b) => $a->field->uid <=> $b->field->uid);
        if ($kept !== []) {
            $this->line(sprintf(
                'The native fields take over the handles that your templates already use: %s.',
                $this->handles($kept),
            ));
        }
        if ($renamed !== []) {
            $this->line(sprintf(
                'Your templates already use the new handles of these fields, so those stay: %s.',
                implode(', ', array_map(static fn(FieldPlan $plan) => $plan->targetHandle, $renamed)),
            ));
        }
        $this->line('An empty native link is `null`. Where a link can be empty, use `{% if entry.myLink.url ?? null %}` around it.');

        if ($changes === []) {
            $this->success('No other template code needs a change, as far as the scan can tell.');
            return null;
        }

        $this->line('These lines use something that a native link does not have:');
        ksort($changes, SORT_NATURAL);
        $this->hasManualWork = true;
        foreach ($changes as $place => $snippets) {
            foreach ($snippets as $snippet => $notes) {
                $this->stdout("\n  $place\n", Console::FG_CYAN);
                $this->line("    $snippet");
                foreach (array_unique($notes) as $note) {
                    $this->line("    → $note");
                }
            }
        }

        $this->line("\nPages with these lines need both your edit and the next step, so do the two together.");
        if (!$this->confirm('Continue to the next step with these lines as they are?')) {
            return $this->stop('Change the lines above, then run');
        }

        return null;
    }

    private function finalize(): ?int
    {
        $plans = $this->plansAt(FieldPlan::STEP_FINALIZE);
        if ($plans === []) {
            return null;
        }

        $this->heading('5 of 5', 'Switch over');
        $service = LinkMigrator::$plugin->getCutover();
        $renamed = $this->renamedPlans($plans);
        $keepHandles = [];
        foreach ($plans as $plan) {
            $isRenamed = in_array($plan, $renamed, true);
            if (!$isRenamed) {
                $keepHandles[] = $plan->field->handle;
            }
            $this->line(sprintf(
                '  %s  →  native Link field, in templates: %s',
                $plan->field->handle,
                $isRenamed ? $plan->targetHandle : implode(', ', $plan->field->templateHandles()),
            ));
        }
        $this->line('The source fields leave the field layouts. The fields themselves are not deleted.');

        if (!$this->confirmWrite('Switch over now?')) {
            return $this->stop();
        }

        $result = $service->finalize($this->auditOf($plans), ['keepHandles' => $keepHandles]);
        Craft::$app->getProjectConfig()->flush();
        $report = LinkMigrator::$plugin->getReport()->beginRun('finalize', false, false);
        LinkMigrator::$plugin->getReport()->writeCutoverResult($report, $result);
        $this->refresh();

        if ($result->hasErrors()) {
            $this->hasManualWork = true;
            $this->failedFields['finalize'] = array_column($result->errors, 'field');
            $this->reports['finalize'] = $this->relativePath($report->jsonPath);
            foreach ($result->errors as $item) {
                $this->failure("{$item['field']}: {$item['reason']}");
            }
            $this->line('The fields above still use the source plugin, in some or all of their field layouts. The source fields and their values are still there.');
            $this->stop('Solve this, then run');
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->success(sprintf('%s switched over to the native Link field.', $this->count(count($result->finalized), 'field')));
        return null;
    }

    private function finish(): int
    {
        $left = $this->plansAt(FieldPlan::STEP_CONTENT, FieldPlan::STEP_UNSUPPORTED);
        $done = $this->plansAt(FieldPlan::STEP_DONE);
        $missing = $this->plansAt(FieldPlan::STEP_MISSING);

        if ($missing !== []) {
            $this->warning(sprintf('The native field of %s is not in any field layout anymore. Put it back, or make sure that you do not need its links, before you delete the old field.', $this->handles($missing)));
        }
        if ($left !== []) {
            // Rebuilding a skipped field starts where fields can be changed.
            $this->hasManualWork = $this->hasManualWork || LinkMigrator::$plugin->getPlan()->canChangeFields();
            $this->line(sprintf('Still on the source plugin: %s. Keep that plugin installed.', $this->handles($left)));
        }
        if ($done === []) {
            return ExitCode::OK;
        }

        if (LinkMigrator::$plugin->getPlan()->canChangeFields()) {
            $this->line('What is left to do:');
            $this->line('  - Check the pages of your site that show links.');
            $this->line('  - Commit `config/project` together with your template changes. Deploy them together to other environments.');
            $this->line(sprintf('  - When everything works everywhere, delete the old fields under Settings → Fields: %s.', $this->handles($done)));
            if ($left === [] && $missing === [] && $this->field === null) {
                $this->line('  - After that you can uninstall the source plugin and Link Migrator.');
            }
        } elseif ($left === [] && $missing === []) {
            $this->success(($this->field ?? 'This environment') . ' is finished.');
        }
        if ($left === [] && $missing === [] && $this->field === null && !$this->hasManualWork) {
            $this->askForReview();
        }

        return ExitCode::OK;
    }

    private function askForReview(): void
    {
        $this->line("\nThat was it, all your links have moved. Thank you for using Link Migrator! :)");
        $this->line('I made it to save you a boring job. If it did, would you leave a short review on the Craft Plugin Store? It helps others find it, and it would make my day:');
        $this->stdout('  ' . self::REVIEW_URL . "\n", Console::FG_CYAN);
        $this->line('Luuk');
    }

    /**
     * Without an interactive terminal the guide does not get here: it changes nothing, and an agent uses it
     * that way to see how far each field is.
     */
    private function showAgentPrompt(): void
    {
        if (!$this->hasManualWork) {
            return;
        }

        $path = LinkMigrator::$plugin->getAgentPrompt()->write(
            $this->plans,
            $this->problems,
            $this->templateChanges,
            $this->failedFields,
            $this->reports,
            $this->isBlockedByRevision,
            $this->revisionIds,
            $this->isBlockedByTrashedRevision,
        );
        $this->line("\nA coding agent, such as Claude Code or Cursor, can do the manual work for you. Open it in your project and paste this:");
        $this->stdout("  Read {$this->relativePath($path)} and follow it.\n", Console::FG_CYAN);
        if (!LinkMigrator::$plugin->getPlan()->canChangeFields()) {
            $this->line('Do that in a local copy of your site, not in this environment. Copy that file' . ($this->reports !== [] ? ' and ' . implode(', ', $this->reports) : '') . ' to it first.');
        }
        $this->line('The agent reads content of your site, such as titles and links.');
    }

    private function refresh(): void
    {
        $this->audit = LinkMigrator::$plugin->getAudit()->buildAudit($this->field);
        $this->plans = LinkMigrator::$plugin->getPlan()->plan($this->audit);
    }

    /**
     * @return FieldPlan[]
     */
    private function plansAt(string ...$steps): array
    {
        return array_values(array_filter($this->plans, static fn(FieldPlan $plan) => in_array($plan->step, $steps, true)));
    }

    /**
     * @param FieldPlan[] $plans
     */
    private function auditOf(array $plans): AuditResult
    {
        return new AuditResult(['fields' => array_map(static fn(FieldPlan $plan) => $plan->field, $plans)]);
    }

    /**
     * The fields whose templates already use the handle of the native field.
     *
     * @param FieldPlan[] $plans
     * @return FieldPlan[]
     */
    private function renamedPlans(array $plans): array
    {
        $references = LinkMigrator::$plugin->getAudit()->findHandleReferences(
            array_map(static fn(FieldPlan $plan) => (string)$plan->targetHandle, $plans),
        );

        return array_values(array_filter($plans, static fn(FieldPlan $plan) => $references[$plan->targetHandle] !== []));
    }

    /**
     * Asks before a write, and offers a database backup before the first one.
     */
    private function confirmWrite(string $question): bool
    {
        if (!$this->confirm("\n$question")) {
            return false;
        }

        if (!$this->hasBackup && $this->confirm('Make a database backup first?', true)) {
            try {
                $this->line('Backup: ' . Craft::$app->getDb()->backup());
            } catch (\Throwable $e) {
                $this->failure('The backup failed: ' . trim($e->getMessage()));
                if (!$this->confirm('Continue without this backup?')) {
                    return false;
                }
            }
        }
        $this->hasBackup = true;

        // A question can stay open for a long time, and this process would write back the layouts
        // that it loaded before.
        $storedVersion = (new \craft\db\Query())->select(['configVersion'])->from(['{{%info}}'])->scalar();
        if ($storedVersion !== Craft::$app->getInfo()->configVersion) {
            $this->failure('Someone changed the fields or settings of this site in the meantime.');
            return false;
        }

        return true;
    }

    private function stop(string $lead = 'To continue later, run'): int
    {
        $this->line("\n$lead `" . self::COMMAND . ($this->field !== null ? " --field={$this->field}" : '') . '` again. It continues where you left off.');
        return ExitCode::OK;
    }

    private function showPlans(): void
    {
        foreach ($this->plans as $plan) {
            $field = $plan->field;
            $source = FieldAudit::SOURCE_LABELS[$field->sourceKind];
            $this->line(sprintf('  %s (%s): %s', $field->handle, $source, $plan->description()));
            if (!in_array($plan->step, [FieldPlan::STEP_DONE, FieldPlan::STEP_UNUSED, FieldPlan::STEP_UNSUPPORTED], true)) {
                foreach ([...$field->warnings, ...$field->mapping->unsupportedReasons] as $warning) {
                    $this->stdout("      note: $warning\n", Console::FG_YELLOW);
                }
            }
        }
    }

    /**
     * Groups the problems of a run by field and cause.
     *
     * @return array<string, array<string, array>> The elements for each cause
     */
    private function problems(ContentMigrationResult $result): array
    {
        $problems = [];
        foreach ([...$result->errors, ...$result->warnings, ...$result->migrated] as $item) {
            foreach ((array)($item['warnings'] ?? $item['reason'] ?? []) as $message) {
                $problems["{$item['field']}: $message"][($item['elementId'] ?? '') . ':' . ($item['siteId'] ?? '')] = $item;
            }
        }

        return $problems;
    }

    private function showProblems(ContentMigrationResult $result): array
    {
        $this->isBlockedByRevision = false;
        $this->isBlockedByTrashedRevision = false;
        $this->revisionIds = [];
        $isInDeletedSource = false;
        $problems = $this->problems($result);
        foreach ($problems as $message => $items) {
            $this->stdout("\n  $message", Console::FG_YELLOW);
            $this->line(' (' . $this->count(count($items), 'place') . ')');

            $current = [];
            $revisions = [];
            foreach ($items as $item) {
                $element = !empty($item['elementId'])
                    ? Craft::$app->getElements()->getElementById((int)$item['elementId'], null, $item['siteId'] ?? null, ['trashed' => null])
                    : null;
                if ($element === null) {
                    continue;
                }
                $root = $this->rootElement($element);
                $isGone = $this->deletedSource($root) !== null;
                $isInDeletedSource = $isInDeletedSource || $isGone;
                if ($root->getIsRevision()) {
                    $revisions[] = $this->describe($element);
                    $this->revisionIds[] = (int)$item['elementId'];
                    // Without its section, removing its revisions does not release the field.
                    if (!$isGone && $this->needsAnEdit($item['warnings'] ?? [])) {
                        // Craft does not find the revisions of something in the trash when it prunes them.
                        if ($root->trashed) {
                            $this->isBlockedByTrashedRevision = true;
                        } else {
                            $this->isBlockedByRevision = true;
                        }
                    }
                } else {
                    $current[] = $this->describe($element);
                }
            }

            // The places that can be edited come first.
            foreach (array_slice([...$current, ...$revisions], 0, self::EXAMPLE_LIMIT) as $place) {
                $this->line("    $place");
            }
            if (count($items) > self::EXAMPLE_LIMIT) {
                $this->line(sprintf('    and %d more, see the report', count($items) - self::EXAMPLE_LIMIT));
            }
        }

        if ($this->isBlockedByRevision) {
            $this->line("\n  A revision cannot be edited. Solve everything else first, such as errors, field settings and updates of Craft or Commerce, and retry. If a link in an old revision still blocks migration and you can discard all old revisions, back up the database before running `php craft utils/prune-revisions --max-revisions=0`.");
        }
        if ($this->isBlockedByTrashedRevision) {
            $this->line("\n  An old revision of something in the trash stays when you remove old revisions. If you do not need that item, back up the database and delete it permanently from the trash. Otherwise, restore it first and run the guide again.");
        }
        if ($isInDeletedSource) {
            $this->line("\n  An entry of a deleted section, or a category of a deleted group, cannot be edited or restored, and removing old revisions does not help. Craft deletes it for good a while after its section or group was deleted, by default 30 days (`softDeleteDuration`). Run the guide again after that.");
        }
        $this->line('');
        return $problems;
    }

    /**
     * @param string[] $warnings The warnings of one link
     */
    private function needsAnEdit(array $warnings): bool
    {
        foreach ($warnings as $warning) {
            // An update of Commerce solves this one.
            if (preg_match('/[ "](?:craftcommerce-)?product(?:"|$)/', $warning)) {
                continue;
            }
            foreach (self::REVISION_WARNINGS as $template) {
                if (AgentPromptService::isMessage($warning, $template)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function showDeadLinks(ContentMigrationResult $result): void
    {
        if ($result->deadLinkCount === 0) {
            return;
        }

        $this->line(sprintf(
            "\n%s to something that was deleted, or that is not in that site. This does not hold up the migration: the text is copied, and the link goes nowhere, just like now.",
            $result->deadLinkCount === 1 ? '1 link leads' : "{$result->deadLinkCount} links lead",
        ));

        $places = [];
        foreach ($result->deadLinks as $item) {
            $element = Craft::$app->getElements()->getElementById((int)$item['elementId'], null, $item['siteId']);
            if ($element !== null && !$this->rootElement($element)->getIsRevision()) {
                $places[] = "{$item['field']}: {$this->describe($element)}";
            }
        }
        if ($places !== []) {
            $this->line('To repair them, now or later:');
        }
        foreach (array_slice($places, 0, self::EXAMPLE_LIMIT) as $place) {
            $this->line("    $place");
        }
        if (count($places) > self::EXAMPLE_LIMIT) {
            $this->line(sprintf('    and %d more, see the report', count($places) - self::EXAMPLE_LIMIT));
        }
    }

    private function showRevisionLosses(ContentMigrationResult $result): void
    {
        if ($result->revisionLossCount === 0) {
            return;
        }

        $names = [];
        foreach (['attributes' => 'custom attributes', 'customFields' => 'custom fields of a link without a destination'] as $key => $label) {
            $lost = array_unique(array_merge(...array_column($result->revisionLosses, $key)));
            if ($lost !== []) {
                $names[] = "$label (" . implode(', ', $lost) . ')';
            }
        }

        $this->line(sprintf(
            "\n%s in old revisions will lose something that a Craft link cannot hold: %s. This does not hold up the migration, but it is missing if someone restores such a revision.",
            $this->count($result->revisionLossCount, 'link'),
            implode(' and ', $names),
        ));
    }

    private function showRevisionTexts(ContentMigrationResult $result): void
    {
        if ($result->revisionTextCount === 0) {
            return;
        }

        $this->line(sprintf(
            "\n%s in old revisions %s a text but no destination. Craft cannot store that, so the text is not copied. This does not hold up the migration, but the text is missing if someone restores such a revision:",
            $this->count($result->revisionTextCount, 'link'),
            $result->revisionTextCount === 1 ? 'has' : 'have',
        ));

        $texts = array_values(array_unique(array_map(
            static fn(array $item) => "{$item['field']}: “{$item['text']}”",
            $result->revisionTexts,
        )));
        foreach (array_slice($texts, 0, self::EXAMPLE_LIMIT) as $text) {
            $this->line("    $text");
        }
        if (count($texts) > self::EXAMPLE_LIMIT) {
            $this->line('    and more, see `revisionTexts` in the report');
        }
    }

    private function describe(ElementInterface $element): string
    {
        $root = $this->rootElement($element);
        $deletedSource = $this->deletedSource($root);
        $label = '“' . ($deletedSource !== null ? $root : $root->getUiLabel()) . '”';
        if ($root !== $element) {
            $label .= ', in a nested ' . $element::lowerDisplayName();
        }
        if (Craft::$app->getIsMultiSite()) {
            $label .= ", site {$element->getSite()->handle}";
        }
        if ($deletedSource !== null) {
            $label .= ", in a deleted $deletedSource";
        }

        return match (true) {
            $root->getIsRevision() => "$label, an old revision" . ($root->trashed ? ' of something in the trash' : ''),
            $root->trashed => "$label, in the trash",
            default => $label . ($root->getIsDraft() ? ', a draft' : '') . ($deletedSource !== null ? '' : '  ' . $root->getCpEditUrl()),
        };
    }

    /**
     * Craft keeps what was in a deleted section or category group for a while, but throws when you ask for its label
     * or edit URL.
     */
    private function deletedSource(ElementInterface $element): ?string
    {
        try {
            match (true) {
                $element instanceof Entry => $element->getSection(),
                $element instanceof Category => $element->getGroup(),
                default => null,
            };
            return null;
        } catch (InvalidConfigException) {
            return $element instanceof Category ? 'category group' : 'section';
        }
    }

    private function rootElement(ElementInterface $element): ElementInterface
    {
        return LinkMigrator::$plugin->getContentMigration()->rootElement($element);
    }

    /**
     * @param FieldPlan[] $plans
     */
    private function handles(array $plans): string
    {
        return implode(', ', array_map(static fn(FieldPlan $plan) => $plan->field->handle, $plans));
    }

    private function count(int $number, string $noun): string
    {
        return "$number $noun" . ($number === 1 ? '' : 's');
    }

    private function relativePath(string $path): string
    {
        $root = rtrim((string)Craft::getAlias('@root'), '/\\') . DIRECTORY_SEPARATOR;
        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    private function heading(string $step, string $title): void
    {
        $this->stdout("\n$step  $title\n", Console::BOLD);
    }

    private function line(string $text): void
    {
        $this->stdout("$text\n");
    }
}
