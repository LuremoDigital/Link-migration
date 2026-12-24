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
}
