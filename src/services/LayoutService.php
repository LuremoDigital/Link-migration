<?php

namespace luremo\linkmigrator\services;

use Craft;
use craft\base\Component;
use craft\base\FieldInterface;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Link;
use craft\models\FieldLayout;
use luremo\linkmigrator\LinkMigrator;

class LayoutService extends Component
{
    /**
     * Until the switch, both fields are in the edit form. Editors have to keep using the source
     * field, because its value is copied over the native one.
     */
    private const INTERIM_LABEL = '%s (new, not in use yet)';

    /**
     * Saves a layout in the project config as well as the database. `Fields::saveLayout()` alone
     * only updates the database, so the change would never reach another environment.
     */
    public function save(FieldLayout $layout): void
    {
        // The project config only refuses layouts that it contains itself.
        if (!LinkMigrator::$plugin->getPlan()->canChangeFields()) {
            throw new \RuntimeException('Field layouts cannot be changed in this environment, because `allowAdminChanges` is off.');
        }
        $this->assertValid($layout);

        $projectConfig = Craft::$app->getProjectConfig();
        $path = self::findLayoutPath($projectConfig->get(), (string)$layout->uid);
        if ($path !== null) {
            $projectConfig->set($path, $layout->getConfig(), 'Update a field layout for Link Migrator');
        }

        if (!Craft::$app->getFields()->saveLayout($layout, false)) {
            throw new \RuntimeException('saveLayout() returned false.');
        }
    }

    public function assertValid(FieldLayout $layout): void
    {
        if (!$layout->validate()) {
            throw new \RuntimeException(sprintf(
                'A field layout could not be saved: %s',
                implode(' ', $layout->getFirstErrors())
            ));
        }
    }

    /**
     * A copy to change. Craft keeps one object for each layout, so a change that is not saved would
     * otherwise be saved along with the next field in that layout.
     */
    public function copy(FieldLayout $layout): FieldLayout
    {
        $copy = FieldLayout::createFromConfig($layout->getConfig() ?? []);
        $copy->id = $layout->id;
        $copy->uid = $layout->uid;
        $copy->type = $layout->type;

        return $copy;
    }

    /**
     * Whether a field is in this layout, both in the database and in the project config.
     */
    public function hasField(FieldLayout $layout, FieldInterface $field): bool
    {
        if ($this->findElement($layout, $field) === null) {
            return false;
        }

        $projectConfig = Craft::$app->getProjectConfig();
        $path = self::findLayoutPath($projectConfig->get(), (string)$layout->uid);

        return $path === null
            || in_array($field->uid, self::fieldUids((array)$projectConfig->get($path)), true);
    }

    public function findElement(FieldLayout $layout, FieldInterface $field): ?CustomField
    {
        foreach ($layout->getCustomFieldElements() as $element) {
            if ($element->getFieldUid() === $field->uid) {
                return $element;
            }
        }

        return null;
    }

    /**
     * A layout element for the native field with the settings of the source element, such as its
     * label, width and conditions.
     */
    public function nativeElement(CustomField $sourceElement, Link $targetField): CustomField
    {
        return new CustomField($targetField, array_diff_key(
            $sourceElement->toArray(),
            array_flip(['uid', 'fieldUid', 'handle', 'oldFieldUid', 'type', 'dateAdded']),
        ));
    }

    /**
     * The label of the native field for as long as the source field is in the layout too.
     */
    public function interimLabel(CustomField $sourceElement): ?string
    {
        return $sourceElement->label === '__blank__'
            ? $sourceElement->label
            : sprintf(self::INTERIM_LABEL, $sourceElement->label ?? $sourceElement->getField()->name);
    }

    public static function findLayoutPath(array $config, string $layoutUid, string $prefix = ''): ?string
    {
        foreach ($config as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            if ((string)$key === $layoutUid) {
                return $prefix . $key;
            }

            $path = self::findLayoutPath($value, $layoutUid, $prefix . $key . '.');
            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    private static function fieldUids(array $layoutConfig): array
    {
        $uids = [];
        foreach ((array)($layoutConfig['tabs'] ?? []) as $tab) {
            foreach ((array)($tab['elements'] ?? []) as $element) {
                $uids[] = $element['fieldUid'] ?? null;
            }
        }

        return $uids;
    }
}
