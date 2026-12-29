<?php

namespace luremo\linkmigrator\services;

use Craft;
use craft\base\Component;
use craft\console\Controller;
use luremo\linkmigrator\models\AuditResult;
use luremo\linkmigrator\models\ContentMigrationResult;
use luremo\linkmigrator\models\CutoverResult;
use luremo\linkmigrator\models\FieldMigrationResult;
use luremo\linkmigrator\models\MigrationReport;

class ReportService extends Component
{
    public function beginRun(string $action, bool $dryRun, bool $verbose): MigrationReport
    {
        $runId = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $baseDir = $this->directory();

        return new MigrationReport([
            'runId' => $runId,
            'action' => $action,
            'dryRun' => $dryRun,
            'verbose' => $verbose,
            'reportPath' => $baseDir . DIRECTORY_SEPARATOR . $runId . '-' . $action . '.log',
            'jsonPath' => $baseDir . DIRECTORY_SEPARATOR . $runId . '-' . $action . '.json',
        ]);
    }

    public function directory(): string
    {
        $directory = Craft::getAlias('@storage/runtime/link-migrator');
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Could not create report directory: %s', $directory));
        }

        return $directory;
    }

    public function writeAudit(MigrationReport $report, AuditResult $audit, Controller $controller): void
    {
        $payload = [
            'summary' => [
                'fields' => count($audit->fields),
                'supported' => count(array_filter($audit->fields, fn($field) => $field->mapping->status === 'supported')),
                'partial' => count(array_filter($audit->fields, fn($field) => $field->mapping->status === 'partial')),
                'unsupported' => count(array_filter($audit->fields, fn($field) => $field->mapping->status === 'unsupported')),
                'references' => count($audit->codeReferences),
                'mismatches' => count($audit->mismatchReferences),
            ],
            'fields' => array_map(function ($field) {
                return [
                    'fieldId' => $field->fieldId,
                    'uid' => $field->uid,
                    'handle' => $field->handle,
                    'name' => $field->name,
                    'sourceKind' => $field->sourceKind,
                    'sourcePluginAvailable' => $field->sourcePluginAvailable,
                    'multi' => $field->multi,
                    'allowedHyperTypes' => $field->allowedHyperTypes,
                    'customFieldLayouts' => $field->customFieldLayouts,
                    'warnings' => $field->warnings,
                    'mapping' => $field->mapping->toArray(),
                ];
            }, $audit->fields),
            'references' => $audit->codeReferences,
            'mismatches' => $audit->mismatchReferences,
            'notes' => $audit->notes,
        ];

        $this->persist($report, $payload);
        $controller->stdout($this->renderSummary($payload['summary']));
    }

    public function writePayload(MigrationReport $report, array $payload): void
    {
        $this->persist($report, $payload);
    }

    public function writePreflight(MigrationReport $report, AuditResult $audit, Controller $controller, string $label): void
    {
        $summary = [
            'fields' => count($audit->fields),
            'supported' => count(array_filter($audit->fields, fn($field) => $field->mapping->status === 'supported')),
            'partial' => count(array_filter($audit->fields, fn($field) => $field->mapping->status === 'partial')),
            'unsupported' => count(array_filter($audit->fields, fn($field) => $field->mapping->status === 'unsupported')),
        ];

        $controller->stdout(strtoupper($label) . "\n");
        $controller->stdout($this->renderSummary($summary));
        $controller->stdout("Warnings:\n");
        $controller->stdout("- Back up the database and project config before non-dry runs.\n");
        $controller->stdout("- Keep each source plugin installed and enabled through the staged workflow.\n");
        $controller->stdout("- Prepare creates new native fields instead of overwriting source fields.\n");
        $controller->stdout("- Finalize only updates field layouts; v1 does not delete source fields automatically.\n\n");
    }

    public function writeFieldResult(MigrationReport $report, FieldMigrationResult $result, ?Controller $controller = null): void
    {
        $payload = [
            'summary' => [
                'migrated' => count($result->migrated),
                'skipped' => count($result->skipped),
                'warnings' => count($result->warnings),
                'errors' => count($result->errors),
            ],
            'migrated' => $result->migrated,
            'skipped' => $result->skipped,
            'warnings' => $result->warnings,
            'errors' => $result->errors,
            'mappings' => $result->mappings,
        ];

        $this->persist($report, $payload);
        $controller?->stdout($this->renderSummary($payload['summary']));
    }

    public function writeContentResult(MigrationReport $report, ContentMigrationResult $result, ?Controller $controller = null): void
    {
        $payload = [
            'summary' => [
                'migrated' => $result->migratedCount,
                'skipped' => $result->skippedCount,
                'warnings' => $result->warningCount,
                'errors' => $result->errorCount,
                'backups' => $result->backupCount,
                'deadLinks' => $result->deadLinkCount,
                'revisionLosses' => $result->revisionLossCount,
                'revisionTexts' => $result->revisionTextCount,
            ],
            'detailLimit' => $result->detailLimit(),
            'truncatedDetails' => [
                'migrated' => max(0, $result->migratedCount - count($result->migrated)),
                'skipped' => max(0, $result->skippedCount - count($result->skipped)),
                'warnings' => max(0, $result->warningCount - count($result->warnings)),
                'errors' => max(0, $result->errorCount - count($result->errors)),
                'backups' => max(0, $result->backupCount - count($result->backups)),
                'deadLinks' => max(0, $result->deadLinkCount - count($result->deadLinks)),
                'revisionLosses' => max(0, $result->revisionLossCount - count($result->revisionLosses)),
                'revisionTexts' => max(0, $result->revisionTextCount - count($result->revisionTexts)),
            ],
            'migrated' => $result->migrated,
            'skipped' => $result->skipped,
            'warnings' => $result->warnings,
            'errors' => $result->errors,
            'backups' => $result->backups,
            'deadLinks' => $result->deadLinks,
            'revisionLosses' => $result->revisionLosses,
            'revisionTexts' => $result->revisionTexts,
        ];

        $this->persist($report, $payload);
        $controller?->stdout($this->renderSummary($payload['summary']));
    }

    public function writeCutoverResult(MigrationReport $report, CutoverResult $result, ?Controller $controller = null): void
    {
        $payload = [
            'summary' => [
                'finalized' => count($result->finalized),
                'skipped' => count($result->skipped),
                'errors' => count($result->errors),
            ],
            'finalized' => $result->finalized,
            'skipped' => $result->skipped,
            'errors' => $result->errors,
        ];

        $this->persist($report, $payload);
        $controller?->stdout($this->renderSummary($payload['summary']));
    }

    private function persist(MigrationReport $report, array $payload): void
    {
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Could not encode migration report JSON.');
        }

        foreach ([$report->jsonPath, $report->reportPath] as $path) {
            if (file_put_contents($path, $json . PHP_EOL) === false) {
                throw new \RuntimeException(sprintf('Could not write migration report: %s', $path));
            }
        }
    }

    private function renderSummary(array $summary): string
    {
        $lines = [];
        foreach ($summary as $key => $value) {
            $lines[] = sprintf("%s: %s", $key, $value);
        }

        return implode(PHP_EOL, $lines) . PHP_EOL . PHP_EOL;
    }
}
