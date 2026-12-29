<?php

namespace luremo\linkmigrator\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\base\NestedElementInterface;
use craft\db\Query;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\db\ElementQuery;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\events\ElementEvent;
use craft\events\RevisionEvent;
use craft\fields\data\LinkData;
use craft\fields\linktypes\Email;
use craft\fields\linktypes\Phone;
use craft\fields\linktypes\Sms;
use craft\fields\linktypes\Url;
use craft\fields\Range;
use craft\helpers\Html;
use craft\services\Elements;
use craft\services\Revisions;
use luremo\linkmigrator\LinkMigrator;
use luremo\linkmigrator\models\AuditResult;
use luremo\linkmigrator\models\ContentMigrationResult;
use luremo\linkmigrator\models\FieldAudit;
use luremo\linkmigrator\models\MappingDecision;
use yii\base\Event;
use yii\base\Model;
use yii\base\ModelEvent;
use yii\db\BaseActiveRecord;

class ContentMigrationService extends Component
{
    // The prompt for a coding agent recognizes these warnings, and has to say how to solve each of them.
    public const CLEARED_WARNING = 'The source link was cleared after it was copied, but the native field still has it. Clear the native field too, or fill in the source link again. Then run the content migration again.';

    public const TYPE_WARNING = 'Unsupported %s type for content migration: %s';
    public const TYPE_AS_URL_WARNING = 'Custom or unsupported Hyper link type "%s" was migrated as a native URL link.';
    public const PRODUCT_AS_URL_WARNING = 'Hyper product links were migrated as native URL links.';
    public const SMS_WARNING = 'SMS links need Craft 5.7 or later.';
    public const CUSTOM_FIELDS_WARNING = 'Custom Hyper link fields were preserved in backup only.';
    public const ATTRIBUTES_WARNING = 'Craft links cannot hold these attributes of the Hyper link: %s. Move them to your template if you need them, remove them from the Hyper link and run the content migration again.';
    public const NO_DESTINATION_WARNING = 'The link has a text but no destination, and Craft cannot store that. Give it a destination, or move the text to another field and clear the link. Then run the content migration again.';
    public const FIELDS_NO_DESTINATION_WARNING = 'The Hyper link has no destination, but something in its custom fields, and Craft cannot store that. Store the data somewhere else if you need it, and empty the custom fields or remove the link. Then run the content migration again.';
    public const ALIAS_WARNING = 'The link starts with an alias, such as `@web`, and Craft links cannot hold aliases. Replace it with a full address or a path. Then run the content migration again.';
    public const MISSING_ELEMENT_WARNING = 'Linked element is missing or invalid.';

    private const NATIVE_LINK_TYPES = ['asset', 'category', 'email', 'entry', 'phone', 'tel', 'url'];
    private const ELEMENT_LINK_TYPES = ['asset', 'category', 'entry', 'product'];
    private const ADVANCED_FIELD_LABELS = [
        'urlSuffix' => 'URL Suffix',
        'target' => 'Target',
        'title' => 'Title Text',
        'class' => 'Class Name',
        'id' => 'ID',
        'rel' => 'Relation (rel)',
        'ariaLabel' => 'ARIA Label',
        'download' => 'Download',
    ];
    private const TYPED_LINK_FIELD = 'lenz\\linkfield\\fields\\LinkField';
    private const TYPED_LINK_RECORD = 'lenz\\linkfield\\records\\LinkRecord';
    private array $fieldContextCache = [];
    private array $rawContentCache = [];
    private array $typedLinkRows = [];

    public function migrate(AuditResult $audit, array $options): ContentMigrationResult
    {
        $result = new ContentMigrationResult();
        $batchSize = (int)($options['batchSize'] ?? 100);

        foreach ($audit->fields as $fieldAudit) {
            if (!$fieldAudit->sourcePluginAvailable) {
                $result->recordError([
                    'field' => $fieldAudit->handle,
                    'reason' => FieldAudit::PLUGIN_NAMES[$fieldAudit->sourceKind] . ' must be installed and enabled so its values can be hydrated before content migration.',
                ]);
                continue;
            }

            if ($fieldAudit->mapping->status === MappingDecision::STATUS_UNSUPPORTED) {
                $result->addSkipped([
                    'field' => $fieldAudit->handle,
                    'reason' => $fieldAudit->mapping->unsupportedReasons,
                ]);
                continue;
            }

            $fieldMapping = LinkMigrator::$plugin->getState()->getFieldMapping($fieldAudit->uid);
            if (!$fieldMapping?->targetHandle) {
                $result->recordError([
                    'field' => $fieldAudit->handle,
                    'reason' => 'Field has not been prepared here. Run prepare-fields locally, deploy and apply project config, then run adopt-prepared --force=1.',
                ]);
                continue;
            }

            $targetField = $this->findFieldByHandle($fieldMapping->targetHandle);
            if (!$fieldMapping->targetFieldId || !$targetField instanceof \craft\fields\Link) {
                $result->recordError([
                    'field' => $fieldAudit->handle,
                    'reason' => sprintf(
                        'Prepared target field `%s` is missing. Re-run prepare-fields.',
                        $fieldMapping->targetHandle
                    ),
                ]);
                continue;
            }

            $layoutIds = $this->extractLayoutIds($fieldAudit->containers);
            if ($layoutIds === []) {
                $result->addWarning([
                    'field' => $fieldAudit->handle,
                    'warnings' => ['The source field is not present in any field layout; content was not migrated.'],
                ]);
                continue;
            }

            $fieldHadErrors = false;
            $fieldHadWarnings = false;
            $queries = $this->buildElementQueries($fieldAudit->containers);
            if (empty($options['dryRun'])) {
                // The first save of an entry without revisions makes Craft store one of all its sites
                // (before Craft 5.6, every save does), including the ones this run has not reached yet. Migrate those last.
                $lastElementId = (int)(new Query())->from(['{{%elements}}'])->max('[[id]]');
                array_push($queries, ...$this->buildElementQueries($fieldAudit->containers, $lastElementId));
            }
            foreach ($queries as $query) {
                foreach ($query->batch($batchSize) as $batch) {
                    $this->primeBatchCaches($batch, $fieldAudit);

                    foreach ($batch as $element) {
                        $fieldContext = $this->resolveFieldContext($element, $fieldAudit->fieldId);
                        $runtimeFieldHandle = $fieldContext['runtimeHandle'] ?? null;
                        if ($runtimeFieldHandle === null || !$this->elementSupportsField($element, $runtimeFieldHandle, $layoutIds)) {
                            continue;
                        }

                        try {
                            if (!$this->elementSupportsField($element, $fieldMapping->targetHandle, $layoutIds)) {
                                throw new \RuntimeException(sprintf(
                                    'Prepared target field `%s` is missing from the element field layout.',
                                    $fieldMapping->targetHandle
                                ));
                            }

                            $value = $this->getStoredFieldValue($element, $fieldAudit, $fieldContext);
                            if ($this->isNativeLinkValue($value)) {
                                $this->recordSkipped($result, $options, $fieldAudit->handle, $fieldAudit->uid, $element, 'Already a native Link value.');
                                continue;
                            }

                            $lost = $this->contentLostInRevision($value, $element, $fieldAudit);
                            if ($lost !== []) {
                                $this->writeWarningBackup($result, $options, $fieldAudit->handle, $element, $this->backupPayload($value));
                                $item = [
                                    'field' => $fieldAudit->handle,
                                    'elementId' => $element->id,
                                    'siteId' => $element->siteId,
                                ];
                                if (isset($lost['text'])) {
                                    $result->addRevisionText([...$item, 'text' => $lost['text']]);
                                }
                                if (isset($lost['customFields'])) {
                                    $result->addRevisionLoss([...$item, 'customFields' => $lost['customFields']]);
                                }
                            }

                            if ($lost !== [] || $this->isEmptyHyperValue($value, $fieldAudit)) {
                                if (!$this->isClearedAfterCopy($element, $fieldAudit, $targetField)) {
                                    $this->recordSkipped(
                                        $result,
                                        $options,
                                        $fieldAudit->handle,
                                        $fieldAudit->uid,
                                        $element,
                                        $lost !== [] ? 'Link without a destination in an old revision.' : 'Empty value.',
                                    );
                                } elseif ($fieldAudit->sourceKind === 'typed-link') {
                                    // A real run reports this when it reads the field back.
                                    if (!empty($options['dryRun'])) {
                                        $this->recordWarning($result, $options, $fieldAudit->handle, $fieldAudit->uid, $element, [self::CLEARED_WARNING], []);
                                    }
                                } else {
                                    if (empty($options['dryRun'])) {
                                        if (!$this->saveNativeLink($element, $runtimeFieldHandle, $targetField, null)) {
                                            throw new \RuntimeException('saveElement() returned false.');
                                        }
                                    }
                                    $result->addMigrated([
                                        'field' => $fieldAudit->handle,
                                        'elementId' => $element->id,
                                        'siteId' => $element->siteId,
                                        'mode' => empty($options['dryRun']) ? 'cleared' : 'dry-run',
                                        'payload' => null,
                                        'warnings' => [],
                                    ]);
                                }
                                continue;
                            }

                            $conversion = $this->convertSourceValue($fieldAudit, $value, $element->siteId);
                            if ($conversion['status'] === 'ok') {
                                $conversion = $this->validateTargetPayload($conversion, $targetField, $fieldAudit->sourceKind);
                                $conversion = $this->allowAttributeLossInRevision($conversion, $element);
                            }
                            if ($conversion['status'] === 'unsupported') {
                                $fieldHadWarnings = true;
                                $backupPath = $this->writeWarningBackup($result, $options, $fieldAudit->handle, $element, $conversion['backup']);
                                $this->recordWarning($result, $options, $fieldAudit->handle, $fieldAudit->uid, $element, $conversion['warnings'], $conversion['backup'], $backupPath);
                                continue;
                            }

                            if ($conversion['isDead']) {
                                $result->addDeadLink([
                                    'field' => $fieldAudit->handle,
                                    'elementId' => $element->id,
                                    'siteId' => $element->siteId,
                                ]);
                            }

                            if (!empty($conversion['lostInRevision'])) {
                                $result->addRevisionLoss([
                                    'field' => $fieldAudit->handle,
                                    'elementId' => $element->id,
                                    'siteId' => $element->siteId,
                                    'attributes' => $conversion['lostInRevision'],
                                ]);
                            }

                            // A real run counts these when it reads the field back, also for links copied earlier.
                            if (!empty($options['dryRun']) && $conversion['warnings'] !== []) {
                                $this->recordWarning($result, $options, $fieldAudit->handle, $fieldAudit->uid, $element, $conversion['warnings'], $conversion['backup']);
                            }

                            if ($this->migratedTargetIsCurrent($element, $targetField, $conversion['payload'])) {
                                $this->recordSkipped($result, $options, $fieldAudit->handle, $fieldAudit->uid, $element, 'Already migrated.');
                                continue;
                            }

                            if ($conversion['warnings'] !== []) {
                                $fieldHadWarnings = true;
                            }

                            $backupPath = null;
                            if (empty($options['dryRun']) && !empty($options['createBackup'])) {
                                $backupPath = LinkMigrator::$plugin->getState()->writeBackup('content', $fieldAudit->handle, $element, $conversion['backup']);
                                $result->addBackup($backupPath);
                            }

                            if (!empty($options['dryRun'])) {
                                $result->addMigrated([
                                    'field' => $fieldAudit->handle,
                                    'elementId' => $element->id,
                                    'siteId' => $element->siteId,
                                    'mode' => 'dry-run',
                                    'payload' => $conversion['summary'],
                                    'warnings' => $conversion['warnings'],
                                    'backupPath' => $backupPath,
                                ]);
                                continue;
                            }

                            if (!$this->saveNativeLink($element, $runtimeFieldHandle, $targetField, $conversion['payload'])) {
                                throw new \RuntimeException('saveElement() returned false.');
                            }

                            LinkMigrator::$plugin->getState()->markMigrated(
                                'content',
                                $fieldAudit->handle,
                                $fieldAudit->uid,
                                $element,
                                $conversion['warnings'],
                                $conversion['backup'],
                                $backupPath
                            );
                            $result->addMigrated([
                                'field' => $fieldAudit->handle,
                                'elementId' => $element->id,
                                'siteId' => $element->siteId,
                                'warnings' => $conversion['warnings'],
                                'backupPath' => $backupPath,
                            ]);
                        } catch (\Throwable $e) {
                            $fieldHadErrors = true;
                            if (empty($options['dryRun']) && $element instanceof ElementInterface) {
                                LinkMigrator::$plugin->getState()->markError('content', $fieldAudit->handle, $fieldAudit->uid, $element, $e->getMessage());
                            }
                            $result->recordError([
                                'field' => $fieldAudit->handle,
                                'elementId' => $element->id ?? null,
                                'siteId' => $element->siteId ?? null,
                                'reason' => $e->getMessage(),
                            ]);
                        }
                    }
                }
            }

            if (empty($options['dryRun']) && $fieldHadErrors) {
                // An earlier run can have marked the field as ready.
                LinkMigrator::$plugin->getState()->markContentMigrated($fieldAudit->uid, false);
            } elseif (empty($options['dryRun'])) {
                $reconciliation = $this->reconcileField($fieldAudit, $fieldMapping);
                foreach ($reconciliation['unverified'] as $item) {
                    $fieldHadWarnings = true;
                    $result->addWarning($item);
                }

                LinkMigrator::$plugin->getState()->markContentMigrated($fieldAudit->uid, !$fieldHadWarnings);
            }
        }

        return $result;
    }

    public function reconcileField(FieldAudit $fieldAudit, object $fieldMapping): array
    {
        $layoutIds = $this->extractLayoutIds($fieldAudit->containers);
        if ($layoutIds === []) {
            return [
                'checked' => 0,
                'unverified' => [[
                    'field' => $fieldAudit->handle,
                    'warnings' => ['The source field is not present in any field layout.'],
                ]],
            ];
        }

        $targetField = $this->findFieldByHandle($fieldMapping->targetHandle);
        $checked = 0;
        $unverified = [];
        foreach ($this->buildElementQueries($fieldAudit->containers) as $query) {
            foreach ($query->batch(100) as $batch) {
                $this->primeBatchCaches($batch, $fieldAudit);

                foreach ($batch as $element) {
                    $fieldContext = $this->resolveFieldContext($element, $fieldAudit->fieldId);
                    $runtimeFieldHandle = $fieldContext['runtimeHandle'] ?? null;
                    if ($runtimeFieldHandle === null || !$this->elementSupportsField($element, $runtimeFieldHandle, $layoutIds)) {
                        continue;
                    }

                    $value = $this->getStoredFieldValue($element, $fieldAudit, $fieldContext);
                    if ($this->isNativeLinkValue($value)) {
                        continue;
                    }
                    if ($this->isEmptyHyperValue($value, $fieldAudit) || $this->contentLostInRevision($value, $element, $fieldAudit) !== []) {
                        if ($targetField instanceof \craft\fields\Link && $this->isClearedAfterCopy($element, $fieldAudit, $targetField)) {
                            $unverified[] = [
                                'field' => $fieldAudit->handle,
                                'elementId' => $element->id,
                                'siteId' => $element->siteId,
                                'warnings' => [self::CLEARED_WARNING],
                            ];
                        }
                        continue;
                    }

                    $checked++;
                    $conversion = $this->convertSourceValue($fieldAudit, $value, $element->siteId);
                    if ($conversion['status'] === 'ok') {
                        $conversion = $targetField instanceof \craft\fields\Link
                            ? $this->validateTargetPayload($conversion, $targetField, $fieldAudit->sourceKind)
                            : [
                                'status' => 'unsupported',
                                'warnings' => [sprintf('Prepared target field `%s` is missing.', $fieldMapping->targetHandle)],
                                'backup' => $conversion['backup'],
                            ];
                        $conversion = $this->allowAttributeLossInRevision($conversion, $element);
                    }
                    if (
                        $conversion['status'] !== 'ok' ||
                        $conversion['warnings'] !== [] ||
                        !$this->elementSupportsField($element, $fieldMapping->targetHandle, $layoutIds) ||
                        !$this->migratedTargetIsCurrent($element, $targetField, $conversion['payload'])
                    ) {
                        $unverified[] = [
                            'field' => $fieldAudit->handle,
                            'elementId' => $element->id,
                            'siteId' => $element->siteId,
                            'warnings' => $conversion['warnings'] ?: ['Native Link target does not match the current source value.'],
                        ];
                    }
                }
            }
        }

        return [
            'checked' => $checked,
            'unverified' => $unverified,
        ];
    }

    /**
     * @return ElementQuery[]
     */
    private function buildElementQueries(array $containers, ?int $afterElementId = null): array
    {
        $classes = [];

        foreach ($containers as $container) {
            if (
                is_object($container) &&
                isset($container->type) &&
                is_string($container->type) &&
                is_a($container->type, ElementInterface::class, true)
            ) {
                $classes[$container->type] = true;
            }
        }

        $queries = [];
        foreach (array_keys($classes) as $class) {
            /** @var ElementQuery $query */
            $query = $class::find()->status(null)->site('*')->drafts(null)->revisions(null)->provisionalDrafts(null)->trashed(null);
            if ($afterElementId !== null) {
                $query->id("> $afterElementId");
            }
            $queries[] = $query;
        }

        return $queries;
    }

    private function extractLayoutIds(array $containers): array
    {
        $layoutIds = [];

        foreach ($containers as $container) {
            if (is_object($container) && isset($container->id) && is_numeric($container->id)) {
                $layoutIds[(int)$container->id] = true;
            }
        }

        return array_keys($layoutIds);
    }

    private function primeBatchCaches(array $batch, FieldAudit $fieldAudit): void
    {
        $this->rawContentCache = [];
        $this->typedLinkRows = [];

        $condition = $this->buildElementSiteCondition($batch);
        if ($condition === null) {
            return;
        }

        // Typed Link can replace a disabled type with the field default while loading it.
        // Keep the original destinations for this field and batch, including each site's revisions.
        if ($fieldAudit->sourceKind === 'typed-link') {
            $recordClass = self::TYPED_LINK_RECORD;
            $rows = (new Query())
                ->select(['elementId', 'siteId', 'type', 'linkedId', 'linkedSiteId', 'linkedUrl', 'payload'])
                ->from($recordClass::tableName())
                ->where($condition)
                ->andWhere(['fieldId' => $fieldAudit->fieldId])
                ->all();
            foreach ($rows as $row) {
                $this->typedLinkRows[$row['elementId'] . ':' . $row['siteId']] = $row;
            }
        }

        $rows = (new Query())
            ->select(['elementId', 'siteId', 'content'])
            ->from(['{{%elements_sites}}'])
            ->where($condition)
            ->all();

        foreach ($rows as $row) {
            $cacheKey = $row['elementId'] . ':' . $row['siteId'];
            $content = $row['content'] ?? null;

            if (!is_string($content) || $content === '') {
                $this->rawContentCache[$cacheKey] = null;
                continue;
            }

            $decoded = json_decode($content, true);
            $this->rawContentCache[$cacheKey] = is_array($decoded) ? $decoded : null;
        }

        foreach ($batch as $element) {
            if ($element instanceof ElementInterface) {
                $this->rawContentCache[$this->elementKey($element)] ??= null;
            }
        }
    }

    private function buildElementSiteCondition(array $elements): ?array
    {
        $pairs = [];

        foreach ($elements as $element) {
            if (!$element instanceof ElementInterface || $element->id === null || $element->siteId === null) {
                continue;
            }

            $pairs[$this->elementKey($element)] = [
                'and',
                ['elementId' => (int)$element->id],
                ['siteId' => (int)$element->siteId],
            ];
        }

        if ($pairs === []) {
            return null;
        }

        return ['or', ...array_values($pairs)];
    }

    /**
     * Whether the native field was filled by an earlier copy, and the source link was cleared since.
     * A native link that differs from what was copied is left alone: someone entered it by hand.
     */
    private function isClearedAfterCopy(ElementInterface $element, FieldAudit $fieldAudit, \craft\fields\Link $targetField): bool
    {
        if (empty($this->readNativePayload($element, $targetField->handle))) {
            return false;
        }

        // Typed Link also empties a link when its element is deleted for good, so its copies are only
        // reported, and a revision cannot be edited to solve that.
        if ($fieldAudit->sourceKind === 'typed-link' && $this->rootElement($element)->getIsRevision()) {
            return false;
        }

        $copied = $this->lastCopiedValue($element, $fieldAudit);
        if ($copied === null) {
            return false;
        }

        // Craft drops the source value when an element is saved while the source field is not in its
        // layout, such as after a switch that was undone. The native link is then the only one left.
        if ($fieldAudit->sourceKind !== 'typed-link' && !$this->hasStoredSourceValue($element, $fieldAudit)) {
            return false;
        }

        $conversion = $this->convertSourceValue($fieldAudit, $copied, $element->siteId);
        if ($conversion['status'] === 'ok') {
            $conversion = $this->validateTargetPayload($conversion, $targetField, $fieldAudit->sourceKind);
        }

        if ($conversion['status'] !== 'ok') {
            return false;
        }

        $payload = $conversion['payload'];
        return $this->migratedTargetIsCurrent($element, $targetField, $payload)
            || (isset($conversion['valueWithPlus']) && $this->migratedTargetIsCurrent(
                $element, $targetField, [...$payload, 'value' => $conversion['valueWithPlus']],
            ));
    }

    protected function lastCopiedValue(ElementInterface $element, FieldAudit $fieldAudit): ?array
    {
        return LinkMigrator::$plugin->getState()->copiedSourceValue($fieldAudit->uid, $element);
    }

    /**
     * Whether the content has the source field at all. Clearing a Hyper or Linkit link stores an empty one. A new
     * revision or draft leaves that out, so the element it was made from counts too.
     */
    protected function hasStoredSourceValue(ElementInterface $element, FieldAudit $fieldAudit): bool
    {
        $keys = array_filter([$this->resolveFieldContext($element, $fieldAudit->fieldId)['layoutElementUid'] ?? null, $fieldAudit->uid]);
        $contents = (new Query())
            ->select(['content'])
            ->from(['{{%elements_sites}}'])
            ->where([
                'elementId' => array_unique([(int)$element->id, (int)$element->getCanonicalId()]),
                'siteId' => $element->siteId,
            ])
            ->column();
        foreach ($contents as $content) {
            $decoded = is_string($content) ? json_decode($content, true) : null;
            if (is_array($decoded) && array_intersect_key($decoded, array_flip($keys)) !== []) {
                return true;
            }
        }

        return false;
    }

    private function migratedTargetIsCurrent(ElementInterface $element, \craft\fields\Link $targetField, array $expectedPayload): bool
    {
        $stored = $this->readNativePayload($element, $targetField->handle);

        // Let the field itself say what it would store: it leaves out what its settings do not allow.
        $storable = $targetField->serializeValue($targetField->normalizeValue($expectedPayload, null), null);
        foreach (['label', 'urlSuffix', 'target', 'title', 'class', 'id', 'rel', 'ariaLabel', 'download', 'filename'] as $attribute) {
            if (is_array($stored) && (($stored[$attribute] ?? null) ?: null) !== (($storable[$attribute] ?? null) ?: null)) {
                return false;
            }
        }

        // Versions up to 1.5.0 let every site link to the element in the primary site.
        $expectedSite = $this->referencedSiteId($expectedPayload['value'] ?? null);
        if ($expectedSite !== null && is_array($stored) && $this->referencedSiteId($stored['value'] ?? null) !== $expectedSite) {
            return false;
        }

        $actual = $this->normalizeNativePayload($stored);
        $expected = $this->normalizeNativePayload($expectedPayload);

        return $actual !== null && $expected !== null && $actual === $expected;
    }

    /**
     * The value Craft stores for a link to an element. An ID alone would become a link to the
     * element in the current site, which is the primary site for every console command.
     */
    private function elementReference(string $type, int $elementId, int $siteId): string
    {
        return sprintf('{%s:%d@%d:url}', $type, $elementId, $siteId);
    }

    /**
     * The value for a link whose element is gone. A native link keeps its label and has no URL then,
     * just like the source link, so nothing is lost by copying it.
     */
    private function deadElementReference(string $type, mixed $elementId, mixed $siteId): ?string
    {
        $elementId = is_array($elementId) && count($elementId) === 1 ? reset($elementId) : $elementId;
        if (!is_numeric($elementId) || (int)$elementId <= 0 || !is_numeric($siteId)) {
            return null;
        }

        // Hyper 3 finds the published element for a link to its draft. A native link does not.
        if ($this->isDerivative((int)$elementId)) {
            return null;
        }

        return $this->elementReference($type, (int)$elementId, (int)$siteId);
    }

    protected function isDerivative(int $elementId): bool
    {
        return (new Query())
            ->from(['{{%elements}}'])
            ->where(['id' => $elementId])
            ->andWhere(['not', ['canonicalId' => null]])
            ->exists();
    }

    private function referencedSiteId(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^\{\w+:\d+@(\d+)/', $value, $matches) === 1 ? (int)$matches[1] : null;
    }

    private function readNativePayload(ElementInterface $element, string $targetHandle): mixed
    {
        $values = $element->getSerializedFieldValues([$targetHandle]);
        return $this->unwrapStoredFieldValue($values[$targetHandle] ?? null);
    }

    private function normalizeNativePayload(mixed $payload): ?array
    {
        if (is_object($payload)) {
            $payload = [
                'type' => $this->readHyperProperty($payload, ['type']),
                'value' => $this->readHyperProperty($payload, ['value', 'linkValue', 'url']),
            ];
        }

        if (!is_array($payload) || !isset($payload['type'])) {
            return null;
        }

        $type = $this->normalizeNativeType($payload['type']);
        $value = $payload['value'] ?? $payload['elementId'] ?? $payload['id'] ?? null;

        if (is_string($value)) {
            $decoded = $this->decodeSerializedJson($value);
            if (is_array($decoded)) {
                $value = $decoded['elementId'] ?? $decoded['id'] ?? $decoded['value'] ?? $value;
            }
        } elseif (is_array($value)) {
            $value = $value['elementId'] ?? $value['id'] ?? $value['value'] ?? $value;
        } elseif ($value instanceof ElementInterface) {
            $value = $value->id;
        }

        if (in_array($type, self::ELEMENT_LINK_TYPES, true)) {
            if (is_string($value) && preg_match('/^\{(?:asset|category|entry|product):(\d+)@/', $value, $matches)) {
                $value = $matches[1];
            }
            $value = is_numeric($value) ? (int)$value : $value;
        } elseif ($type === 'email' && is_string($value)) {
            $value = trim((string)preg_replace('/^mailto:/i', '', trim($value)));
        } elseif ($type === 'tel' && is_string($value)) {
            $value = trim((string)preg_replace('/^tel:/i', '', trim($value)));
        } elseif (is_scalar($value)) {
            $value = trim((string)$value);
        }

        if ($type === '' || $value === null || $value === '') {
            return null;
        }

        return [
            'type' => $type,
            'value' => $value,
        ];
    }

    private function normalizeNativeType(mixed $type): string
    {
        $type = $this->normalizeType($type);
        return $type === 'phone' ? 'tel' : $type;
    }

    private function findFieldByHandle(string $handle): ?object
    {
        foreach (Craft::$app->getFields()->getAllFields(false) as $field) {
            if ((string)$field->handle === $handle) {
                return $field;
            }
        }

        return null;
    }

    private function elementSupportsField(ElementInterface $element, string $fieldHandle, array $layoutIds): bool
    {
        $fieldLayout = $element->getFieldLayout();
        if ($fieldLayout === null) {
            return false;
        }

        if ($layoutIds !== [] && !in_array((int)$fieldLayout->id, $layoutIds, true)) {
            return false;
        }

        return $fieldLayout->getFieldByHandle($fieldHandle) !== null;
    }

    private function resolveFieldContext(ElementInterface $element, int $fieldId): ?array
    {
        $fieldLayout = $element->getFieldLayout();
        if ($fieldLayout === null) {
            return null;
        }

        $cacheKey = (int)$fieldLayout->id . ':' . $fieldId;
        if (array_key_exists($cacheKey, $this->fieldContextCache)) {
            return $this->fieldContextCache[$cacheKey];
        }

        foreach ($fieldLayout->getTabs() as $tab) {
            foreach ($tab->getElements() as $layoutElement) {
                if (!method_exists($layoutElement, 'getField')) {
                    continue;
                }

                $field = $layoutElement->getField();
                if ($field && (int)$field->id === $fieldId) {
                    return $this->fieldContextCache[$cacheKey] = [
                        'runtimeHandle' => (string)$field->handle,
                        'layoutElementUid' => isset($layoutElement->uid) ? (string)$layoutElement->uid : null,
                    ];
                }
            }
        }

        foreach ($fieldLayout->getCustomFields() as $field) {
            if ((int)$field->id === $fieldId) {
                return $this->fieldContextCache[$cacheKey] = [
                    'runtimeHandle' => (string)$field->handle,
                    'layoutElementUid' => null,
                ];
            }
        }

        return $this->fieldContextCache[$cacheKey] = null;
    }

    private function getStoredFieldValue(ElementInterface $element, FieldAudit $fieldAudit, array $fieldContext): mixed
    {
        $fieldHandle = $fieldContext['runtimeHandle'] ?? null;
        if (!is_string($fieldHandle) || $fieldHandle === '') {
            return null;
        }

        if ($fieldAudit->sourceKind === 'typed-link') {
            $value = $this->readTypedLink($element->getFieldValue($fieldHandle));
            $stored = $this->typedLinkRows[$this->elementKey($element)] ?? null;
            if ($stored && (
                !is_array($value) ||
                $stored['type'] !== ($value['type'] ?? null) ||
                $this->isEmptyHyperValue($value)
            )) {
                // A site ID alone is a destination only for site links. Element links also store their owner's site.
                if ($this->hasDestination($stored) || ($stored['type'] === 'site' && !empty($stored['linkedSiteId']))) {
                    return $stored + ['hasOtherDestination' => true, 'unresolvedTypedLink' => true];
                }
            }
        } else {
            $values = $element->getSerializedFieldValues([$fieldHandle]);
            $value = $this->unwrapStoredFieldValue($values[$fieldHandle] ?? null);
        }

        if (!$this->isEmptyHyperValue($value, $fieldAudit)) {
            return $value;
        }

        $rawKeys = array_values(array_filter([
            $fieldContext['layoutElementUid'] ?? null,
            $fieldAudit->uid,
        ], static fn($key) => is_string($key) && $key !== ''));

        return $this->unwrapStoredFieldValue($this->getRawFieldValue($element, $rawKeys));
    }

    /**
     * Reads the link object instead of its serialized value: Typed Link serializes a link to a deleted
     * element as an empty one, and emoji as HTML entities.
     */
    private function readTypedLink(mixed $link): mixed
    {
        if (!$link instanceof Model || !method_exists($link, 'getLinkType')) {
            return $link;
        }

        $value = ['type' => $link->getLinkType()->name, ...$link->getAttributes()];
        // Typed Link ignores the stored site if the field does not allow links to other sites.
        if (method_exists($link, 'getSiteId')) {
            $value['linkedSiteId'] = $link->getSiteId();
        }
        // Only the link itself knows where such a type keeps its destination. A link to a site has just a site ID.
        if (
            !isset(MappingStrategyService::TYPED_LINK_TYPE_MAP[$this->normalizeType($value['type'])]) &&
            !$this->hasDestination($value) &&
            !$link->isEmpty()
        ) {
            $value['hasOtherDestination'] = true;
        }

        return $value;
    }

    /**
     * Craft marks a field that is saved in a draft as changed there, and publishing the draft then puts its
     * value over that of the entry. So a draft only keeps that mark if its source link was changed too.
     */
    private function saveNativeLink(ElementInterface $element, string $sourceHandle, \craft\fields\Link $targetField, ?array $payload): bool
    {
        // Read before the save, which adds the native field.
        $isChanged = array_intersect([$sourceHandle, $targetField->handle], $element->getModifiedFields()) !== [];
        $element->setFieldValue($targetField->handle, $payload);
        if (!$this->saveNativeValue($element)) {
            return false;
        }

        // `$element->resaving` would prevent the mark, but it also makes Craft save all other fields again.
        if (!$isChanged && $element->getIsDerivative()) {
            Craft::$app->getDb()->createCommand()->delete('{{%changedfields}}', [
                'elementId' => $element->id,
                'siteId' => $element->siteId,
                'fieldId' => $targetField->id,
            ])->execute();
        }

        return true;
    }

    /**
     * Saves only the native value: no new revisions, and no changes to the source values.
     */
    private function saveNativeValue(ElementInterface $element): bool
    {
        // Craft leaves native links to deleted elements out of new revisions. It only skips a revision
        // if the element already has one. Before 5.6 it ignores this, but keeps those links.
        $skipRevision = static function(RevisionEvent $event): void {
            $event->handled = true;
        };

        // Typed Link writes its value whenever the owner is saved, and not always as it was: it clears
        // links to deleted elements and links of a type that the field no longer allows, and would undo
        // an edit made after this element was loaded.
        $keepSourceRow = static function(ModelEvent $event): void {
            $event->isValid = false;
        };

        // New rows, such as those of a revision, also lose links to deleted elements, unless the field
        // is required. So act as if it is, also for nested elements that are saved along.
        $fields = [];
        $keepTypedLinks = static function(ElementEvent $event) use (&$fields): void {
            foreach ($event->element->getFieldLayout()?->getCustomFields() ?? [] as $layoutField) {
                if (!is_a($layoutField, self::TYPED_LINK_FIELD)) {
                    continue;
                }

                $link = $event->element->getFieldValue($layoutField->handle);
                $field = $link->getField();
                $fields[spl_object_id($field)] ??= [$field, $field->required];
                // Leave empty links alone, because a required field stores them differently.
                $field->required = $fields[spl_object_id($field)][1] || array_filter($link->getAttributes()) !== [];
            }
        };

        $elements = Craft::$app->getElements();
        $revisions = Craft::$app->getRevisions();
        Event::on(self::TYPED_LINK_RECORD, BaseActiveRecord::EVENT_BEFORE_UPDATE, $keepSourceRow);
        $elements->on(Elements::EVENT_BEFORE_SAVE_ELEMENT, $keepTypedLinks);
        $revisions->on(Revisions::EVENT_BEFORE_CREATE_REVISION, $skipRevision);
        try {
            return $elements->saveElement($element, false, false, false);
        } finally {
            Event::off(self::TYPED_LINK_RECORD, BaseActiveRecord::EVENT_BEFORE_UPDATE, $keepSourceRow);
            $elements->off(Elements::EVENT_BEFORE_SAVE_ELEMENT, $keepTypedLinks);
            $revisions->off(Revisions::EVENT_BEFORE_CREATE_REVISION, $skipRevision);
            foreach ($fields as [$field, $required]) {
                $field->required = $required;
            }
        }
    }

    private function getRawFieldValue(ElementInterface $element, array $rawKeys): mixed
    {
        $cacheKey = $this->elementKey($element);
        if (!array_key_exists($cacheKey, $this->rawContentCache)) {
            $content = (new Query())
                ->select(['content'])
                ->from(['{{%elements_sites}}'])
                ->where([
                    'elementId' => $element->id,
                    'siteId' => $element->siteId,
                ])
                ->scalar();

            if (!is_string($content) || $content === '') {
                $this->rawContentCache[$cacheKey] = null;
            } else {
                $decoded = json_decode($content, true);
                $this->rawContentCache[$cacheKey] = is_array($decoded) ? $decoded : null;
            }
        }

        $decoded = $this->rawContentCache[$cacheKey];
        if (!is_array($decoded)) {
            return null;
        }

        foreach ($rawKeys as $key) {
            if (array_key_exists($key, $decoded)) {
                return $decoded[$key];
            }
        }

        return null;
    }

    private function recordSkipped(
        ContentMigrationResult $result,
        array $options,
        string $fieldHandle,
        string $sourceFieldUid,
        ElementInterface $element,
        string $reason
    ): void {
        if (empty($options['dryRun'])) {
            LinkMigrator::$plugin->getState()->markSkipped('content', $fieldHandle, $sourceFieldUid, $element, $reason);
        }

        $result->addSkipped([
            'field' => $fieldHandle,
            'elementId' => $element->id,
            'reason' => $reason,
        ]);
    }

    private function recordWarning(
        ContentMigrationResult $result,
        array $options,
        string $fieldHandle,
        string $sourceFieldUid,
        ElementInterface $element,
        array $warnings,
        array $backup,
        ?string $backupPath = null
    ): void {
        if (empty($options['dryRun'])) {
            LinkMigrator::$plugin->getState()->markWarning('content', $fieldHandle, $sourceFieldUid, $element, $warnings, $backup, $backupPath);
        }

        $result->addWarning([
            'field' => $fieldHandle,
            'elementId' => $element->id,
            'siteId' => $element->siteId,
            'warnings' => $warnings,
        ]);
    }

    private function writeWarningBackup(
        ContentMigrationResult $result,
        array $options,
        string $fieldHandle,
        ElementInterface $element,
        array $backup
    ): ?string {
        if (!empty($options['dryRun']) || empty($options['createBackup'])) {
            return null;
        }

        $backupPath = LinkMigrator::$plugin->getState()->writeBackup('content', $fieldHandle, $element, $backup);
        $result->addBackup($backupPath);
        return $backupPath;
    }

    private function elementKey(ElementInterface $element): string
    {
        return $element->id . ':' . $element->siteId;
    }

    private function unwrapStoredFieldValue(mixed $value): mixed
    {
        if (is_string($value)) {
            $decoded = $this->decodeSerializedJson($value);
            if ($decoded !== null) {
                return $this->unwrapStoredFieldValue($decoded);
            }

            return $value;
        }

        if (!is_array($value)) {
            return $value;
        }

        if ($this->looksLikeNativeLinkPayload($value)) {
            $decoded = $this->decodeSerializedJson((string)$value['value']);
            if ($decoded !== null) {
                return $this->unwrapStoredFieldValue($decoded);
            }

            return $value;
        }

        if (array_is_list($value) && count($value) === 1) {
            return $this->unwrapStoredFieldValue($value[0]);
        }

        return $value;
    }

    private function decodeSerializedJson(string $value): mixed
    {
        $value = trim($value);
        if ($value === '' || (!str_starts_with($value, '[') && !str_starts_with($value, '{'))) {
            return null;
        }

        $decoded = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    private function looksLikeNativeLinkPayload(array $value): bool
    {
        return isset($value['type'], $value['value'])
            && is_string($value['type'])
            && in_array($value['type'], self::NATIVE_LINK_TYPES, true);
    }

    private function isNativeLinkValue(mixed $value): bool
    {
        return is_array($value)
            && $this->looksLikeNativeLinkPayload($value)
            && $this->decodeSerializedJson((string)$value['value']) === null;
    }

    private function isEmptyHyperValue(mixed $value, ?FieldAudit $fieldAudit = null): bool
    {
        if ($value === null || $value === '' || $value === []) {
            return true;
        }

        if ($this->contentWithoutDestination($value, $fieldAudit) !== []) {
            return false;
        }

        if (is_array($value) && isset($value['value']) && trim((string)$value['value']) === '') {
            return true;
        }

        if (
            is_array($value) &&
            (isset($value['type']) || isset($value['linkTypeHandle'])) &&
            !$this->hasDestination($value)
        ) {
            return true;
        }

        if (is_object($value) && method_exists($value, 'isEmpty')) {
            return (bool)$value->isEmpty();
        }

        if (is_object($value) && method_exists($value, 'isEditorEmpty')) {
            return (bool)$value->isEditorEmpty();
        }

        return false;
    }

    private function hasDestination(array $value): bool
    {
        foreach (['linkValue', 'value', 'url', 'linkedUrl', 'linkedId', 'hasOtherDestination'] as $key) {
            $destination = $value[$key] ?? null;
            // Hyper 2 stores a cleared link to an element as `[null]`.
            if (is_string($destination) ? trim($destination) !== '' : array_filter((array)$destination) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a link that leads nowhere still has, and Craft cannot store.
     *
     * @return array{text?: string, customFields?: string[]}
     */
    private function contentWithoutDestination(mixed $value, ?FieldAudit $fieldAudit): array
    {
        return array_filter([
            'text' => $this->textWithoutDestination($value),
            'customFields' => $this->customFieldsWithoutDestination($value, $fieldAudit),
        ], static fn($item) => $item !== null && $item !== []);
    }

    /**
     * The text of a link that leads nowhere, such as one of Hyper's Passive type. A native link
     * without a destination is `null`, so it cannot hold the text.
     */
    private function textWithoutDestination(mixed $value): ?string
    {
        if (!is_array($value)) {
            return null;
        }

        if ($this->hasDestination($value)) {
            return null;
        }

        // Typed Link keeps its text in a JSON payload.
        $payload = $value['payload'] ?? null;
        $payload = is_string($payload) ? $this->decodeSerializedJson($payload) : $payload;
        foreach ([
            $value['text'] ?? null,
            $value['label'] ?? null,
            $value['linkText'] ?? null,
            $value['customText'] ?? null,
            is_array($payload) ? $payload['customText'] ?? null : null,
        ] as $text) {
            if (is_scalar($text) && trim((string)$text) !== '') {
                return trim((string)$text);
            }
        }

        return null;
    }

    /**
     * The handles of the custom fields that someone filled in, of a Hyper link that leads nowhere.
     *
     * @return string[]
     */
    private function customFieldsWithoutDestination(mixed $value, ?FieldAudit $fieldAudit): array
    {
        if ($fieldAudit?->sourceKind !== 'hyper' || !is_array($value) || $this->hasDestination($value)) {
            return [];
        }

        $values = array_filter((array)($value['fields'] ?? []), $this->hasFilledValue(...));
        if ($values === []) {
            return [];
        }

        // Hyper stores the fields of a link by the UID of their place in the layout. Older links have the handle.
        $fields = [];
        $typeHandle = $value['linkTypeHandle'] ?? $value['handle'] ?? null;
        foreach ((array)($fieldAudit->rawSettings['linkTypes'] ?? []) as $linkType) {
            if ($typeHandle !== null && ($linkType['handle'] ?? null) !== $typeHandle) {
                continue;
            }

            foreach ((array)($linkType['layoutConfig']['tabs'] ?? []) as $tab) {
                foreach ((array)($tab['elements'] ?? []) as $layoutElement) {
                    $field = isset($layoutElement['fieldUid']) ? $this->findFieldByUid($layoutElement['fieldUid']) : null;
                    if ($field !== null) {
                        $handle = ($layoutElement['handle'] ?? null) ?: $field->handle;
                        $fields[$layoutElement['uid'] ?? $handle] = $fields[$handle] = [$handle, $field];
                    }
                }
            }
        }

        $handles = [];
        foreach ($values as $key => $stored) {
            [$handle, $field] = $fields[$key] ?? [(string)$key, null];
            if ($this->isFilledIn($stored, $field)) {
                $handles[] = $handle;
            }
        }

        return $handles;
    }

    /**
     * Whether a custom field has something else than when nobody touched it. Hyper stores what the form of a link
     * sends, and that has a value for each switch, dropdown, number and date, also when the link is cleared.
     */
    private function isFilledIn(mixed $stored, ?FieldInterface $field): bool
    {
        if ($field === null) {
            // Without the field there is no default to compare with. The form adds these to numbers and dates.
            if (is_array($stored) && isset($stored['locale']) && is_numeric($stored['value'] ?? null)) {
                return true;
            }
            $stored = is_array($stored) ? array_diff_key($stored, ['locale' => true, 'timezone' => true]) : [$stored];
            $isFilled = false;
            array_walk_recursive($stored, static function(mixed $item) use (&$isFilled): void {
                $isFilled = $isFilled || $item === '0' || !empty($item);
            });

            return $isFilled;
        }

        try {
            $value = $field->normalizeValue($stored, null);
            // The elements themselves can be gone, or in another site.
            if ($value instanceof ElementQueryInterface || $value instanceof ElementCollection) {
                return true;
            }

            $serialize = static fn(mixed $item): mixed => $field->serializeValue($field->normalizeValue($item, null), null);
            $default = $serialize(null);
            if ($default === null && $field instanceof Range) {
                // A slider without a default starts in the middle.
                $default = (string)($field->min + round(($field->max - $field->min) / 2 / $field->step) * $field->step);
            }

            // Read the default like a stored value, so that `5.0` and `5` are the same.
            return !in_array($serialize($stored), [$serialize($default ?? ''), $serialize('')], true);
        } catch (\Throwable) {
            return true;
        }
    }

    protected function findFieldByUid(string $uid): ?FieldInterface
    {
        return Craft::$app->getFields()->getFieldByUid($uid);
    }

    /**
     * Nobody can edit a revision, so what a link without a destination has does not hold up the field there.
     * It is reported apart from the warnings.
     *
     * @return array{text?: string, customFields?: string[]}
     */
    private function contentLostInRevision(mixed $value, ElementInterface $element, FieldAudit $fieldAudit): array
    {
        $lost = $this->contentWithoutDestination($value, $fieldAudit);

        return $lost !== [] && $this->rootElement($element)->getIsRevision() ? $lost : [];
    }

    private function convertHyperValue(mixed $value, ?int $elementSiteId = null, array $linkTypes = []): array
    {
        $backup = $this->backupPayload($value);
        $warnings = [];
        $isDead = false;

        $type = $this->readHyperProperty($value, ['type', 'linkType', 'handle'])
            ?? $this->resolveHyperTypeHandle($this->readHyperProperty($value, ['linkTypeHandle']), $linkTypes);
        $type = MappingStrategyService::hyperType((string)$type);
        $text = $this->readHyperProperty($value, ['text', 'label', 'linkText']);
        $target = $this->readHyperProperty($value, ['target', 'newWindow']);
        $urlSuffix = $this->readHyperProperty($value, ['urlSuffix']);
        $title = $this->readHyperProperty($value, ['linkTitle', 'title']);
        $ariaLabel = $this->readHyperProperty($value, ['ariaLabel']);
        $class = $this->readHyperProperty($value, ['class', 'classes']);
        $id = $this->readHyperProperty($value, ['id']);
        $rel = $this->readHyperProperty($value, ['rel']);
        $customFields = $this->readHyperProperty($value, ['fields']);
        $linkValue = $this->readHyperProperty($value, ['linkValue', 'value', 'url']);
        $linkedSiteId = $this->readHyperProperty($value, ['linkSiteId', 'siteId']) ?? $elementSiteId;
        $element = $this->readElement($value) ?? $this->resolveLinkedElement($type, $linkValue, $linkedSiteId);

        if ($this->hasFilledValue($customFields)) {
            $warnings[] = self::CUSTOM_FIELDS_WARNING;
        }

        $nativeType = match ($type) {
            'asset' => 'asset',
            'category' => 'category',
            'email' => 'email',
            'entry' => 'entry',
            'phone' => 'tel',
            'product' => MappingStrategyService::supportsLinkType('product') ? 'product' : null,
            'sms' => MappingStrategyService::supportsLinkType('sms') ? 'sms' : null,
            'url' => 'url',
            default => null,
        };

        if ($type === 'sms' && $nativeType === null) {
            return [
                'status' => 'unsupported',
                'warnings' => [self::SMS_WARNING],
                'backup' => $backup,
            ];
        }

        if ($nativeType === null) {
            if ($type === 'product' && $element instanceof ElementInterface) {
                $resolvedUrl = method_exists($element, 'getUrl') ? $element->getUrl() : ($element->url ?? null);
                if (is_string($resolvedUrl) && $resolvedUrl !== '') {
                    $nativeType = 'url';
                    $linkValue = $resolvedUrl;
                    $warnings[] = self::PRODUCT_AS_URL_WARNING;
                }
            }

            if ($nativeType === null && (!$linkValue || !is_scalar($linkValue) || !$this->isUrlLike((string)$linkValue))) {
                return [
                    'status' => 'unsupported',
                    'warnings' => [sprintf(self::TYPE_WARNING, 'Hyper link', $type ?: 'unknown')],
                    'backup' => $backup,
                ];
            }

            if ($nativeType === null) {
                $nativeType = 'url';
                $warnings[] = sprintf(self::TYPE_AS_URL_WARNING, $type ?: 'unknown');
            }
        }

        if (in_array($nativeType, self::ELEMENT_LINK_TYPES, true)) {
            $isDead = !$element;
            $linkValue = $element
                ? $this->elementReference($nativeType, (int)$element->getCanonicalId(), (int)$element->siteId)
                : $this->deadElementReference($nativeType, $linkValue, $linkedSiteId);
            if ($linkValue === null) {
                return [
                    'status' => 'unsupported',
                    'warnings' => [self::MISSING_ELEMENT_WARNING],
                    'backup' => $backup,
                ];
            }
        }

        $payload = array_filter([
            'type' => $nativeType,
            'value' => $linkValue,
            'label' => $text,
            'target' => $target ? '_blank' : null,
            'urlSuffix' => $urlSuffix,
            'title' => $title,
            'class' => $class,
            'id' => $id,
            'rel' => $rel,
            'ariaLabel' => $ariaLabel,
        ], static fn($item) => $item !== null && $item !== '');

        return [
            'status' => 'ok',
            'payload' => $payload,
            'summary' => [
                'type' => $nativeType,
                'value' => $linkValue,
                'label' => $text,
                'target' => $target ? '_blank' : null,
            ],
            'customAttributes' => $this->readHyperProperty($value, ['customAttributes']),
            'warnings' => $warnings,
            'isDead' => $isDead,
            'backup' => $backup,
        ];
    }

    /**
     * Whether a custom field value holds anything. `false` and `0` count, because an editor can have chosen them.
     */
    private function hasFilledValue(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->hasFilledValue($item)) {
                    return true;
                }
            }

            return false;
        }

        return $value !== null && $value !== '';
    }

    /**
     * Hyper 3 values name their link type by the handle it has on the field, not by class.
     * A handle the field no longer knows is returned as is, so the report can name it.
     */
    private function resolveHyperTypeHandle(mixed $handle, array $linkTypes): mixed
    {
        foreach ($linkTypes as $linkType) {
            if (is_array($linkType) && isset($linkType['type']) && ($linkType['handle'] ?? null) === $handle) {
                return $linkType['type'];
            }
        }

        return $handle;
    }

    private function convertSourceValue(FieldAudit $fieldAudit, mixed $value, ?int $elementSiteId): array
    {
        $lost = $this->contentWithoutDestination($value, $fieldAudit);
        if ($lost !== []) {
            return [
                'status' => 'unsupported',
                'warnings' => array_values(array_intersect_key([
                    'text' => self::NO_DESTINATION_WARNING,
                    'customFields' => self::FIELDS_NO_DESTINATION_WARNING,
                ], $lost)),
                'backup' => $this->backupPayload($value),
            ];
        }

        $conversion = match ($fieldAudit->sourceKind) {
            'typed-link' => $this->convertTypedLinkValue($value, $elementSiteId),
            'linkit' => $this->convertLinkitValue($value, $elementSiteId, !empty($fieldAudit->rawSettings['allowTarget'])),
            default => $this->convertHyperValue($value, $elementSiteId, (array)($fieldAudit->rawSettings['linkTypes'] ?? [])),
        };

        // A Hyper 3 link that stores no choice follows its field. Hyper 2, which has no shared configs, does not.
        if (
            $fieldAudit->sourceKind === 'hyper' &&
            $conversion['status'] === 'ok' &&
            isset($fieldAudit->rawSettings['linkTypeConfig']) &&
            !empty($fieldAudit->rawSettings['newWindow']) &&
            !empty($fieldAudit->rawSettings['defaultNewWindow']) &&
            $this->readHyperProperty($value, ['newWindow']) === null
        ) {
            $conversion['payload']['target'] = '_blank';
            $conversion['summary']['target'] = '_blank';
        }

        if ($fieldAudit->sourceKind !== 'hyper' && $conversion['status'] === 'ok') {
            $allowCustomText = $fieldAudit->rawSettings['allowCustomText'] ?? true;
            $defaultText = $fieldAudit->rawSettings['defaultText'] ?? '';
            if (!$allowCustomText) {
                unset($conversion['payload']['label']);
                $conversion['summary']['label'] = null;
            }
            if (
                is_scalar($defaultText) &&
                trim((string)$defaultText) !== '' &&
                (!$allowCustomText || empty($conversion['payload']['label']))
            ) {
                $site = Craft::$app && is_numeric($elementSiteId)
                    ? Craft::$app->getSites()->getSiteById((int)$elementSiteId)
                    : null;
                // Linkit does not translate it.
                $label = $fieldAudit->sourceKind === 'linkit'
                    ? (string)$defaultText
                    : Craft::t('site', (string)$defaultText, [], $site?->language);
                $conversion['payload']['label'] = $label;
                $conversion['summary']['label'] = $label;
            }
        }

        if (
            $conversion['status'] === 'ok' &&
            (!empty($fieldAudit->rawSettings['autoNoReferrer']) || $fieldAudit->sourceKind === 'linkit') &&
            ($conversion['payload']['target'] ?? null) === '_blank'
        ) {
            $conversion['payload']['rel'] = 'noopener noreferrer';
        }

        return $conversion;
    }

    private function validateTargetPayload(array $conversion, \craft\fields\Link $targetField, string $sourceKind): array
    {
        $payload = $conversion['payload'];
        $type = $payload['type'] ?? null;
        if (is_string($payload['value'] ?? null)) {
            $payload['value'] = trim($payload['value']);
        }
        // Source plugins keep SMS links in their URL type, but the URL type of Craft only accepts them with custom schemes on.
        if (
            $type === 'url' &&
            is_string($payload['value'] ?? null) &&
            str_starts_with(strtolower($payload['value']), 'sms:') &&
            MappingStrategyService::supportsLinkType('sms') &&
            !(new Url($targetField->typeSettings['url'] ?? []))->validateValue($payload['value'])
        ) {
            $type = $payload['type'] = $conversion['summary']['type'] = 'sms';
        }
        if (!is_string($type) || !in_array($type, $targetField->types, true)) {
            return [
                'status' => 'unsupported',
                'warnings' => [sprintf('Prepared native Link field does not allow the %s link type. Enable it in the settings of the native field and run the content migration again.', (string)$type)],
                'backup' => $conversion['backup'],
            ];
        }

        if (in_array($type, ['email', 'sms', 'tel', 'url'], true)) {
            // Not `Link::types()`, which is private before Craft 5.9.5.
            $linkTypeClass = ['email' => Email::class, 'sms' => Sms::class, 'tel' => Phone::class, 'url' => Url::class][$type];
            $linkType = new $linkTypeClass($targetField->typeSettings[$type] ?? []);
            $value = $payload['value'] ?? null;
            $error = null;
            $normalized = is_scalar($value) ? $linkType->normalizeValue((string)$value) : '';
            // Craft puts a `+` in place of a space, which makes it another address. Older versions also do that in phone numbers.
            if (is_string($value) && str_contains($value, ' ') && str_contains($linkType->normalizeValue('0 0'), '+')) {
                // Earlier Linkit copies already escaped spaces in URLs and phone numbers.
                if ($sourceKind !== 'linkit' || !in_array($type, ['url', 'tel'], true)) {
                    $conversion['valueWithPlus'] = $normalized;
                }
                $normalized = $linkType->normalizeValue(str_replace(' ', $type === 'tel' ? '-' : '%20', (string)$value));
            }
            if (
                !is_scalar($value) ||
                !$linkType->validateValue($normalized, $error) ||
                strlen($normalized) > $targetField->maxLength
            ) {
                return [
                    'status' => 'unsupported',
                    'warnings' => [$error ?: sprintf('Prepared native Link field rejects the %s value.', $type)],
                    'backup' => $conversion['backup'],
                ];
            }
            $payload['value'] = $normalized;
            $conversion['summary']['value'] = $normalized;
        }

        if ($sourceKind !== 'typed-link') {
            $sourceLabel = FieldAudit::SOURCE_LABELS[$sourceKind];
            [$customPayload, $lostAttributes] = $this->mapCustomAttributes(
                $conversion['customAttributes'] ?? null,
                (string)($payload['class'] ?? ''),
                property_exists($targetField, 'advancedFields'),
            );
            $payload = [...$payload, ...$customPayload];
            // Craft rewrites characters like the colon in `md:flex`, also in the link's own classes.
            if (property_exists($targetField, 'advancedFields') && !$this->isKeptByCraft((string)($payload['class'] ?? ''))) {
                unset($payload['class']);
                $lostAttributes = array_values(array_unique([...$lostAttributes, 'class']));
            }
            if ($lostAttributes !== []) {
                $conversion['lostAttributes'] = $lostAttributes;
                $conversion['lostAttributesWarning'] = sprintf(self::ATTRIBUTES_WARNING, implode(', ', $lostAttributes));
                $conversion['warnings'][] = $conversion['lostAttributesWarning'];
            }

            if (!empty($payload['label']) && property_exists($targetField, 'showLabelField') && !$targetField->showLabelField) {
                unset($payload['label']);
                $conversion['warnings'][] = "Prepared native Link field cannot store the $sourceLabel text. Turn on “Show the Label field” in the settings of the native field and run the content migration again.";
            }

            foreach (self::ADVANCED_FIELD_LABELS as $attribute => $label) {
                if (empty($payload[$attribute])) {
                    continue;
                }

                if (!property_exists($targetField, 'advancedFields')) {
                    if ($attribute === 'target' && property_exists($targetField, 'showTargetField')) {
                        if ($targetField->showTargetField) {
                            continue;
                        }
                        $conversion['warnings'][] = "Prepared native Link field cannot store the $sourceLabel Target. Turn on “Show the “Open in a new tab” field” in the settings of the native field and run the content migration again.";
                    }
                    // This Craft version has no place for the attribute, so a warning could never be resolved.
                    unset($payload[$attribute]);
                } elseif (!in_array($attribute, $targetField->advancedFields, true)) {
                    unset($payload[$attribute]);
                    $conversion['warnings'][] = sprintf(
                        'Prepared native Link field cannot store the %2$s %1$s. Enable %1$s under Advanced Fields of the native field and run the content migration again.',
                        $label,
                        $sourceLabel,
                    );
                }
            }

            if (empty($payload['download'])) {
                unset($payload['filename']);
            }
        }

        if ($sourceKind === 'typed-link') {
            if (isset($payload['urlSuffix'])) {
                if (!is_scalar($payload['urlSuffix'])) {
                    unset($payload['urlSuffix']);
                    $conversion['warnings'][] = 'Typed Link custom query could not be represented and was preserved in the optional backup.';
                } else {
                    $payload['urlSuffix'] = trim((string)$payload['urlSuffix']);
                    if ($payload['urlSuffix'] !== '' && !str_starts_with($payload['urlSuffix'], '#') && !str_starts_with($payload['urlSuffix'], '?')) {
                        $payload['urlSuffix'] = '?' . $payload['urlSuffix'];
                    }
                }
            }

            if (!property_exists($targetField, 'showLabelField') || !$targetField->showLabelField) {
                if (isset($payload['label'])) {
                    $conversion['warnings'][] = 'Prepared native Link field cannot store the Typed Link label; it was preserved in the optional backup.';
                }
                unset($payload['label']);
            }

            $advancedFields = property_exists($targetField, 'advancedFields') ? $targetField->advancedFields : [];
            foreach (['target', 'urlSuffix', 'title', 'ariaLabel', 'rel'] as $attribute) {
                $supported = in_array($attribute, $advancedFields, true)
                    || ($attribute === 'target' && property_exists($targetField, 'showTargetField') && $targetField->showTargetField)
                    || ($attribute === 'target' && method_exists($targetField, 'getShowTargetField') && $targetField->getShowTargetField());
                if (!$supported) {
                    if (isset($payload[$attribute])) {
                        $conversion['warnings'][] = sprintf(
                            'Prepared native Link field cannot store Typed Link %s; it was preserved in the optional backup.',
                            $attribute,
                        );
                    }
                    unset($payload[$attribute]);
                }
            }
        }

        $conversion['payload'] = $payload;
        return $conversion;
    }

    /**
     * Nobody can edit a revision, so custom attributes that get lost there do not hold up the field.
     * They are reported apart from the warnings.
     */
    private function allowAttributeLossInRevision(array $conversion, ElementInterface $element): array
    {
        if (!empty($conversion['lostAttributes']) && $this->rootElement($element)->getIsRevision()) {
            $conversion['warnings'] = array_values(array_diff($conversion['warnings'], [$conversion['lostAttributesWarning']]));
            $conversion['lostInRevision'] = $conversion['lostAttributes'];
        }

        return $conversion;
    }

    /**
     * The element that a nested element is edited in, or the element itself.
     */
    public function rootElement(ElementInterface $element): ElementInterface
    {
        while ($element instanceof NestedElementInterface && ($owner = $element->getOwner()) !== null) {
            $element = $owner;
        }

        return $element;
    }

    /**
     * Gives custom attributes of a Hyper link the place that a native link has for them. As in Hyper,
     * they replace the link's own value but add to its classes.
     *
     * @return array{0: array<string, mixed>, 1: string[]} The payload, and the names that have no place in it
     */
    private function mapCustomAttributes(mixed $rows, string $ownClass, bool $hasAdvancedFields): array
    {
        $attributes = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $name = is_array($row) && is_scalar($row['attribute'] ?? null) ? trim((string)$row['attribute']) : '';
            if ($name !== '') {
                $value = $row['value'] ?? '';
                $attributes[strtolower($name)] = [$name, is_scalar($value) ? trim((string)$value) : ''];
            }
        }

        $payload = [];
        $lost = [];
        foreach ($attributes as $key => [$name, $value]) {
            $native = match ((string)$key) {
                'title', 'id' => [$key => $value],
                'aria-label' => ['ariaLabel' => $value],
                'rel' => ['rel' => $this->normalizeSpaces($value)],
                'class' => ['class' => $value === '' ? '' : $this->normalizeSpaces("$ownClass $value")],
                'target' => ['target' => strtolower($value) === '_blank' ? '_blank' : ''],
                'download' => ['download' => true, ...($value === '' ? [] : ['filename' => $value])],
                default => [],
            };

            $hasPlace = $hasAdvancedFields && $native !== [] && property_exists(LinkData::class, array_key_first($native));
            // Craft drops empty values and rewrites characters like the colon in `md:flex`.
            $isKept = array_filter($native) === $native && match ((string)$key) {
                'id' => Html::id($value) === $value,
                'class', 'rel' => $this->isKeptByCraft(reset($native)),
                default => true,
            };

            if ($hasPlace && $isKept) {
                $payload = [...$payload, ...$native];
            } else {
                $lost[] = $name;
            }
        }

        return [$payload, $lost];
    }

    private function isKeptByCraft(string $tokens): bool
    {
        return array_filter(explode(' ', $this->normalizeSpaces($tokens)), static fn($token) => $token !== '' && Html::id($token) !== $token) === [];
    }

    private function normalizeSpaces(string $value): string
    {
        return implode(' ', array_unique(preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY)));
    }

    private function convertTypedLinkValue(mixed $value, ?int $elementSiteId = null): array
    {
        $backup = $this->backupPayload($value);
        if (is_array($value) && !empty($value['unresolvedTypedLink'])) {
            return [
                'status' => 'unsupported',
                'warnings' => [sprintf('Typed Link could not load the stored "%s" link. Restore its type or replace the link before migrating.', $value['type'])],
                'backup' => $backup,
            ];
        }
        $warnings = [];
        $isDead = false;
        $payload = $this->readTypedLinkProperty($value, 'payload');
        if (is_string($payload)) {
            $decoded = $this->decodeSerializedJson($payload);
            $payload = is_array($decoded) ? $decoded : [];
        }
        $payload = is_array($payload) ? $payload : [];

        $type = $this->normalizeType($this->readTypedLinkProperty($value, 'type'));
        $linkedSiteId = $this->readTypedLinkProperty($value, 'linkedSiteId') ?? $elementSiteId;
        $linkedId = $this->readTypedLinkProperty($value, 'linkedId');
        $linkValue = $this->readTypedLinkProperty($value, 'linkedUrl');
        $element = $this->readElement($value) ?? $this->resolveLinkedElement($type, $linkedId, $linkedSiteId);

        $nativeType = MappingStrategyService::TYPED_LINK_TYPE_MAP[$type] ?? null;
        if ($type === 'craftcommerce-product' && MappingStrategyService::supportsLinkType('product')) {
            $nativeType = 'product';
        }

        if ($nativeType === null) {
            return [
                'status' => 'unsupported',
                'warnings' => [sprintf(self::TYPE_WARNING, 'Typed Link', $type ?: 'unknown')],
                'backup' => $backup,
            ];
        }

        if (in_array($nativeType, self::ELEMENT_LINK_TYPES, true)) {
            $isDead = !$element;
            $linkValue = $element
                ? $this->elementReference($nativeType, (int)$element->getCanonicalId(), (int)$element->siteId)
                : $this->deadElementReference($nativeType, $linkedId, $linkedSiteId);
            if ($linkValue === null) {
                return [
                    'status' => 'unsupported',
                    'warnings' => [self::MISSING_ELEMENT_WARNING],
                    'backup' => $backup,
                ];
            }
        } elseif (!is_string($linkValue) || trim($linkValue) === '') {
            return [
                'status' => 'unsupported',
                'warnings' => [sprintf('Typed Link %s value is empty or invalid for a native Link field.', $type)],
                'backup' => $backup,
            ];
        }

        $advanced = [
            'label' => $payload['customText'] ?? $this->readTypedLinkProperty($value, 'customText'),
            'target' => $payload['target'] ?? $this->readTypedLinkProperty($value, 'target'),
            'urlSuffix' => $payload['customQuery'] ?? $this->readTypedLinkProperty($value, 'customQuery'),
            'title' => $payload['title'] ?? $this->readTypedLinkProperty($value, 'title'),
            'ariaLabel' => $payload['ariaLabel'] ?? $this->readTypedLinkProperty($value, 'ariaLabel'),
        ];
        $resultPayload = array_filter([
            'type' => $nativeType,
            'value' => $linkValue,
            ...$advanced,
        ], static fn($item) => $item !== null && $item !== '');

        return [
            'status' => 'ok',
            'payload' => $resultPayload,
            'summary' => [
                'type' => $nativeType,
                'value' => $linkValue,
                'label' => $advanced['label'],
                'target' => $advanced['target'],
            ],
            'warnings' => $warnings,
            'isDead' => $isDead,
            'backup' => $backup,
        ];
    }

    private function convertLinkitValue(mixed $value, ?int $elementSiteId, bool $allowTarget): array
    {
        $type = MappingStrategyService::linkitType((string)$this->readHyperProperty($value, ['type']));
        $linkValue = (string)$this->readHyperProperty($value, ['value']);
        $warning = null;

        if (in_array($type, MappingStrategyService::LINKIT_SOCIAL_TYPES, true)) {
            $type = 'url';
        } elseif ($type === 'product' && MappingStrategyService::supportsLinkType('product')) {
            $type = 'craftcommerce-product';
        }

        if (!in_array($type, ['asset', 'category', 'craftcommerce-product', 'email', 'entry', 'phone', 'url'], true)) {
            $warning = sprintf(self::TYPE_WARNING, 'Linkit link', $type ?: 'unknown');
        } elseif ($type === 'url' && str_starts_with($linkValue, '@')) {
            $warning = self::ALIAS_WARNING;
        }
        if ($warning !== null) {
            return ['status' => 'unsupported', 'warnings' => [$warning], 'backup' => $this->backupPayload($value)];
        }

        return [
            ...$this->convertTypedLinkValue([
                'type' => $type,
                'linkedId' => $linkValue,
                'linkedUrl' => $linkValue,
                'customText' => $this->readHyperProperty($value, ['customText']),
                // Linkit ignores a stored choice if the field does not offer it.
                'target' => $allowTarget && $this->readHyperProperty($value, ['target']) ? '_blank' : null,
            ], $elementSiteId),
            'backup' => $this->backupPayload($value),
        ];
    }

    private function readTypedLinkProperty(mixed $value, string $key): mixed
    {
        return $this->readHyperProperty($value, [$key]);
    }

    private function normalizeType(mixed $type): string
    {
        $value = strtolower((string)$type);
        return preg_replace('/^.*\\\\/', '', $value);
    }

    private function isUrlLike(string $value): bool
    {
        $value = trim($value);
        return $value !== ''
            && (
                filter_var($value, FILTER_VALIDATE_URL) !== false
                || preg_match('/^(\/|#|\.\/|\.\.\/|[a-z][a-z0-9+.-]*:)/i', $value) === 1
            );
    }

    private function readHyperProperty(mixed $value, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (is_array($value) && array_key_exists($key, $value)) {
                return $value[$key];
            }

            if (is_object($value)) {
                if (isset($value->$key)) {
                    return $value->$key;
                }

                $getter = 'get' . ucfirst($key);
                if (method_exists($value, $getter)) {
                    return $value->$getter();
                }
            }
        }

        return null;
    }

    private function readElement(mixed $value): ?ElementInterface
    {
        $element = $this->readHyperProperty($value, ['element']);
        if ($element instanceof ElementInterface) {
            return $element;
        }

        if (is_object($value) && method_exists($value, 'getElement')) {
            $candidate = $value->getElement();
            return $candidate instanceof ElementInterface ? $candidate : null;
        }

        return null;
    }

    private function resolveLinkedElement(string $type, mixed $value, mixed $siteId): ?ElementInterface
    {
        $elementId = match (true) {
            is_numeric($value) => (int)$value,
            is_array($value) && count($value) === 1 && is_numeric(reset($value)) => (int)reset($value),
            default => null,
        };

        return $elementId ? $this->findLinkedElement($type, $elementId, $siteId) : null;
    }

    protected function findLinkedElement(string $type, int $elementId, mixed $siteId): ?ElementInterface
    {
        $elementClass = match ($type) {
            'asset' => Asset::class,
            'category' => Category::class,
            'entry' => Entry::class,
            'product', 'craftcommerce-product' => class_exists('craft\\commerce\\elements\\Product') ? 'craft\\commerce\\elements\\Product' : null,
            default => null,
        };

        if ($elementClass === null) {
            return null;
        }

        /** @var ElementQuery $query */
        $query = $elementClass::find()->id($elementId)->status(null);

        if (method_exists($query, 'siteId') && is_numeric($siteId)) {
            $query->siteId((int)$siteId);
        }

        foreach (['drafts', 'provisionalDrafts', 'trashed', 'revisions'] as $method) {
            if (method_exists($query, $method)) {
                $query->{$method}(null);
            }
        }

        $element = $query->one();
        return $element instanceof ElementInterface ? $element : null;
    }

    private function backupPayload(mixed $value): array
    {
        if (is_object($value) && method_exists($value, 'toArray')) {
            return $value->toArray();
        }

        if ($value instanceof \JsonSerializable) {
            return (array)$value->jsonSerialize();
        }

        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return ['unserializable' => get_debug_type($value)];
        }

        $decoded = json_decode($encoded, true);
        return is_array($decoded) ? $decoded : ['scalar' => $decoded];
    }
}
