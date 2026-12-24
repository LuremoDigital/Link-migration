<?php

namespace luremo\linkmigrator\services;

use Craft;
use craft\base\Component;
use craft\fieldlayoutelements\CustomField;
use luremo\linkmigrator\LinkMigrator;
use luremo\linkmigrator\models\AuditResult;
use luremo\linkmigrator\models\CutoverResult;
use luremo\linkmigrator\models\FieldMapping;
use luremo\linkmigrator\models\MappingDecision;

class CutoverService extends Component
{
    public function finalize(AuditResult $audit, array $options): CutoverResult
    {
        $result = new CutoverResult();
        $fieldsService = Craft::$app->getFields();

        foreach ($audit->fields as $fieldAudit) {
            if ($fieldAudit->mapping->status === MappingDecision::STATUS_UNSUPPORTED) {
                $result->skipped[] = [
                    'field' => $fieldAudit->handle,
                    'reason' => 'Unsupported fields cannot be finalized.',
                ];
                continue;
            }

            try {
                $mapping = LinkMigrator::$plugin->getState()->getFieldMapping($fieldAudit->uid);
                if (!$mapping instanceof FieldMapping || !$mapping->targetHandle) {
                    throw new \RuntimeException('Field has not been prepared.');
                }

                // A source field that is back in a layout, for example in older project config, needs a new check.
                if ($mapping->phase === FieldMapping::PHASE_FINALIZED && $fieldAudit->containers === []) {
                    $result->finalized[] = [
                        'field' => $fieldAudit->handle,
                        'target' => $mapping->targetHandle,
                        'mode' => 'already-finalized',
                    ];
                    continue;
                }

                $targetField = $this->findFieldByHandle($mapping->targetHandle);
                $sourceField = $fieldsService->getFieldById($fieldAudit->fieldId);
                if (!$sourceField || !$targetField) {
                    throw new \RuntimeException('Source or target field could not be loaded.');
                }

                $reconciliation = LinkMigrator::$plugin->getContentMigration()->reconcileField($fieldAudit, $mapping);
                if ($reconciliation['unverified'] !== []) {
                    if ($reconciliation['checked'] === 0) {
                        throw new \RuntimeException(
                            $reconciliation['unverified'][0]['warnings'][0]
                                ?? 'No source values were checked; field is not ready to finalize.'
                        );
                    }

                    throw new \RuntimeException(sprintf(
                        '%d of %d source value(s) are not verified.',
                        count($reconciliation['unverified']),
                        $reconciliation['checked']
                    ));
                }

                // Either a bool for every field, or the handles of the fields to keep it for.
                $keepHandles = $options['keepHandles'] ?? false;
                $keepHandle = is_array($keepHandles)
                    ? in_array($fieldAudit->handle, $keepHandles, true)
                    : (bool)$keepHandles;

                if (!empty($options['dryRun'])) {
                    $result->finalized[] = [
                        'field' => $fieldAudit->handle,
                        'target' => $mapping->targetHandle,
                        'handleKept' => $keepHandle,
                        'mode' => 'dry-run',
                    ];
                    continue;
                }

                $this->replaceFieldInLayouts($sourceField, $targetField, $keepHandle);
                LinkMigrator::$plugin->getState()->markFinalized($fieldAudit->uid);

                $result->finalized[] = [
                    'field' => $fieldAudit->handle,
                    'target' => $mapping->targetHandle,
                    'handleKept' => $keepHandle,
                    'mode' => 'write',
                ];
            } catch (\Throwable $e) {
                $result->errors[] = [
                    'field' => $fieldAudit->handle,
                    'reason' => $e->getMessage(),
                ];
            }
        }

        return $result;
    }

    /**
     * @param bool $keepHandle Whether the native field takes over the handle that the source field
     * has in each layout, so that templates can keep using it.
     */
    private function replaceFieldInLayouts(object $sourceField, object $targetField, bool $keepHandle): void
    {
        $layouts = LinkMigrator::$plugin->getLayouts();
        $changed = [];

        foreach (Craft::$app->getFields()->findFieldUsages($sourceField) as $layout) {
            $layout = $layouts->copy($layout);
            $sourceElement = $layouts->findElement($layout, $sourceField);
            $targetElement = $layouts->findElement($layout, $targetField);
            $isPlaced = $targetElement !== null;
            $targetElement ??= $layouts->nativeElement($sourceElement, $targetField);

            if ($targetElement->label === $layouts->interimLabel($sourceElement)) {
                $targetElement->label = $sourceElement->label;
            }
            if ($keepHandle) {
                $targetElement->handle = $sourceElement->attribute();
            }
            // The element copies its label and handle to the field when the field is set.
            $targetElement->setField($targetField);

            foreach ($layout->getTabs() as $tab) {
                $elements = $tab->getElements();
                $updated = [];

                foreach ($elements as $element) {
                    if (!$element instanceof CustomField || $element->getFieldUid() !== $sourceField->uid) {
                        $updated[] = $element;
                    } elseif (!$isPlaced) {
                        $updated[] = $targetElement;
                        $isPlaced = true;
                    }
                }

                if ($updated !== $elements) {
                    $tab->setElements($updated);
                }
            }

            $layouts->assertValid($layout);
            $changed[] = $layout;
        }

        // Only save when every layout is valid, so that a field is not switched over in half of them.
        foreach ($changed as $layout) {
            $layouts->save($layout);
        }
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
}
