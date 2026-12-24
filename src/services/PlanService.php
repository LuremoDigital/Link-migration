<?php

namespace luremo\linkmigrator\services;

use Craft;
use craft\base\Component;
use craft\fields\Link;
use luremo\linkmigrator\LinkMigrator;
use luremo\linkmigrator\models\AuditResult;
use luremo\linkmigrator\models\FieldAudit;
use luremo\linkmigrator\models\FieldMapping;
use luremo\linkmigrator\models\FieldPlan;
use luremo\linkmigrator\models\MappingDecision;

/**
 * Works out the next step of each field from what is in this environment.
 */
class PlanService extends Component
{
    /**
     * @return FieldPlan[]
     */
    public function plan(AuditResult $audit): array
    {
        return array_map(fn(FieldAudit $field) => $this->planField($field), $audit->fields);
    }

    /**
     * Whether fields and layouts can be changed here, instead of through deployed project config.
     */
    public function canChangeFields(): bool
    {
        return Craft::$app->getConfig()->getGeneral()->allowAdminChanges
            && !Craft::$app->getProjectConfig()->readOnly;
    }

    /**
     * @param bool $isMapped Whether this environment has linked the source field to a native field
     * @param bool $isPlaced Whether the native field, mapped or found by its handle, is in every
     * layout of the source field or, when the source field is in no layout, in any layout
     */
    public static function nextStep(
        bool $isInUse,
        bool $isSupported,
        bool $isMapped,
        bool $isPlaced,
        bool $isContentCopied,
        bool $canChangeFields,
        string $phase = FieldMapping::PHASE_AUDITED,
    ): string {
        if (!$isInUse) {
            return match (true) {
                $isContentCopied => FieldPlan::STEP_DONE,
                $isPlaced => FieldPlan::STEP_TOO_EARLY,
                default => FieldPlan::STEP_UNUSED,
            };
        }

        return match (true) {
            !$isSupported => FieldPlan::STEP_UNSUPPORTED,
            $isMapped && $isPlaced => $phase === FieldMapping::PHASE_READY_TO_FINALIZE
                ? FieldPlan::STEP_FINALIZE
                : FieldPlan::STEP_CONTENT,
            $isPlaced => FieldPlan::STEP_ADOPT,
            $canChangeFields => FieldPlan::STEP_PREPARE,
            default => FieldPlan::STEP_WAIT,
        };
    }

    private function planField(FieldAudit $field): FieldPlan
    {
        $fields = Craft::$app->getFields();
        $layouts = LinkMigrator::$plugin->getLayouts();
        $mapping = LinkMigrator::$plugin->getState()->getFieldMapping($field->uid);
        $target = $mapping?->targetHandle ? $fields->getFieldByHandle($mapping->targetHandle) : null;
        $isMapped = $target instanceof Link;

        if (!$isMapped) {
            $target = $fields->getFieldByHandle($field->handle . 'Native');
            $target = $target instanceof Link ? $target : null;
        }

        $isPlaced = $target !== null && ($field->containers === []
            ? $fields->findFieldUsages($target) !== []
            : array_filter($field->containers, static fn($layout) => !$layouts->hasField($layout, $target)) === []);

        return new FieldPlan([
            'field' => $field,
            'targetHandle' => $isMapped || $isPlaced ? $target->handle : null,
            'step' => self::nextStep(
                isInUse: $field->containers !== [],
                isSupported: $field->mapping->status !== MappingDecision::STATUS_UNSUPPORTED,
                isMapped: $isMapped,
                isPlaced: $isPlaced,
                isContentCopied: $mapping?->contentMigratedAt !== null || $mapping?->finalizedAt !== null,
                canChangeFields: $this->canChangeFields(),
                phase: $mapping?->phase ?? FieldMapping::PHASE_AUDITED,
            ),
        ]);
    }
}
