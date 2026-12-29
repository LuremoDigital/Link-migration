<?php

namespace luremo\linkmigrator\models;

use yii\base\Model;

class FieldAudit extends Model
{
    public const SOURCE_LABELS = ['hyper' => 'Hyper', 'typed-link' => 'Typed Link', 'linkit' => 'Linkit'];
    public const PLUGIN_NAMES = ['hyper' => 'Hyper', 'typed-link' => 'Typed Link Field', 'linkit' => 'Linkit'];

    public int $fieldId;
    public string $uid;
    public string $handle;
    public string $name;
    public string $sourceKind = 'hyper';
    public bool $sourcePluginAvailable = true;
    public bool $multi = false;
    public array $allowedHyperTypes = [];
    public array $customFieldLayouts = [];
    public array $containers = [];
    public MappingDecision $mapping;
    public array $warnings = [];
    public array $rawSettings = [];
    /** @var string[] The handles this field has in the field layouts that use it. */
    public array $layoutHandles = [];

    /**
     * @return string[] The handles that templates can reach this field by.
     */
    public function templateHandles(): array
    {
        return array_values(array_unique($this->layoutHandles ?: [$this->handle]));
    }
}
