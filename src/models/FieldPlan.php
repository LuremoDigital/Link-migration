<?php

namespace luremo\linkmigrator\models;

use yii\base\Model;

/**
 * What still has to happen to one source field in this environment.
 */
class FieldPlan extends Model
{
    /** No field layout uses the field, so there is nothing to migrate. */
    public const STEP_UNUSED = 'unused';
    /** The field stays on its source plugin. */
    public const STEP_UNSUPPORTED = 'unsupported';
    /** The native field has to be created, or placed in the layouts. */
    public const STEP_PREPARE = 'prepare';
    /** The native field arrived through the project config and has to be linked to its source. */
    public const STEP_ADOPT = 'adopt';
    /** The native field is missing and can't be created in this environment. */
    public const STEP_WAIT = 'wait';
    /** The source field has left the layouts before its content was copied here. */
    public const STEP_TOO_EARLY = 'tooEarly';
    /** The field was switched over, but no field layout has its native field anymore. */
    public const STEP_MISSING = 'missing';
    public const STEP_CONTENT = 'content';
    public const STEP_FINALIZE = 'finalize';
    public const STEP_DONE = 'done';

    public FieldAudit $field;
    public string $step;
    public ?string $targetHandle = null;

    public function description(): string
    {
        return match ($this->step) {
            self::STEP_UNUSED => 'not in any field layout, nothing to migrate',
            self::STEP_UNSUPPORTED => 'cannot be migrated. ' . implode(' ', $this->field->mapping->unsupportedReasons),
            self::STEP_PREPARE => $this->targetHandle === null
                ? 'needs a native field'
                : "native field {$this->targetHandle} is not in every field layout, or not in the project config",
            self::STEP_ADOPT => 'native field was deployed, content not copied yet',
            self::STEP_WAIT => 'native field is missing here',
            self::STEP_TOO_EARLY => 'too early, content was not copied',
            self::STEP_MISSING => 'switched over, but its native field is not in any field layout anymore',
            self::STEP_CONTENT => 'content has to be copied',
            self::STEP_FINALIZE => 'content is copied, ready to switch over',
            self::STEP_DONE => 'done',
        };
    }
}
