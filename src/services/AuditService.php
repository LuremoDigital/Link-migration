<?php

namespace luremo\linkmigrator\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\fields\Link;
use craft\fields\MissingField;
use craft\fields\linktypes\Url;
use craft\services\ElementSources;
use luremo\linkmigrator\LinkMigrator;
use luremo\linkmigrator\models\AuditResult;
use luremo\linkmigrator\models\FieldAudit;
use luremo\linkmigrator\models\MappingDecision;

class AuditService extends Component
{
    public const PLUGIN_REASON = '%s is not installed and enabled, so its values cannot be hydrated for migration.';
    public const REPEATED_REASON = 'The field is used more than once in the same field layout (%s). Give each place its own field first.';
    public const NESTED_REASON = 'The field is used inside the links of a Hyper field or the blocks of a Vizy field. Link Migrator cannot read or copy the links stored there.';

    private const MISMATCH_PATTERNS = [
        [
            'pattern' => '.text',
            'replacement' => '.label. Check links without a text of their own: a native link then shows the title or address of its target',
            'reason' => 'Source link text can include fallback behavior that LinkData `.label` does not reproduce.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => '.linkText',
            'replacement' => '.label',
            'reason' => 'Hyper `linkText` should usually become Craft LinkData `.label`.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => '.newWindow',
            'replacement' => '.target, which is `_blank` or empty',
            'reason' => 'Craft LinkData has no `newWindow`.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'linkValue',
            'replacement' => 'value or url',
            'reason' => 'Hyper `linkValue` maps to `value` for the raw stored value or `url` for rendered href output.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'customText',
            'replacement' => 'label',
            'reason' => 'The source `customText` maps to Craft LinkData `label`.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'linkedUrl',
            'replacement' => 'url',
            'reason' => 'Typed Link `linkedUrl` maps to Craft LinkData `url`.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getLinkAttributes(',
            'replacement' => '.attributes (Craft 5.9+) or manual mapping; merge passed overrides explicitly',
            'reason' => 'Typed Link renders an attribute string and accepts overrides; LinkData exposes only an attribute array on newer Craft versions.',
            'aliases' => ['.linkAttributes'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getRawLinkAttributes(',
            'replacement' => '.attributes (Craft 5.9+) or manual mapping; merge passed overrides explicitly',
            'reason' => 'Typed Link accepts attribute overrides; LinkData exposes only its base attributes on newer Craft versions.',
            'aliases' => ['.rawLinkAttributes'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getLink(',
            'replacement' => '.link; rewrite calls that pass text or attributes',
            'reason' => 'Craft LinkData can render a link, but it does not accept the text/attribute arguments of the source plugin.',
            'argumentsOnly' => true,
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'link(',
            'replacement' => '.link; rewrite calls that pass attributes, for example with `tag(\'a\', {...})`',
            'reason' => 'Craft LinkData ignores the attributes that Linkit accepts here.',
            'argumentsOnly' => true,
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getLinkPreview(',
            'replacement' => '.link',
            'reason' => 'Craft LinkData does not provide Linkit’s link preview.',
            'aliases' => ['.linkPreview'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getBaseLinkAttributes(',
            'replacement' => '.attributes (Craft 5.9+), which also holds the `href`, or .target and .rel',
            'reason' => 'Craft LinkData does not provide Linkit’s base link attributes.',
            'aliases' => ['.baseLinkAttributes'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getTargetString(',
            'replacement' => '.target, which is empty instead of `_self` for links in the same tab',
            'reason' => 'Craft LinkData does not provide Linkit’s target string.',
            'aliases' => ['.targetString'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getTypeHandle(',
            'replacement' => '.type, which is `tel` for phone links and `url` for social links',
            'reason' => 'Craft LinkData exposes its short type handle through `.type`.',
            'aliases' => ['.typeHandle'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'isAvailable(',
            'replacement' => '.url, and check .element.status if links to disabled elements must stay hidden',
            'reason' => 'Craft LinkData does not provide Linkit’s availability check, and also renders links to disabled elements.',
            'aliases' => ['.available'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getEntry(',
            'replacement' => '.element',
            'reason' => 'Craft LinkData has one property for the linked element, whatever its type.',
            'aliases' => ['.entry', 'getAsset(', '.asset', 'getCategory(', '.category', 'getUser(', '.user', 'getProduct(', '.product'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getOwner(',
            'replacement' => 'use the owner element itself',
            'reason' => 'Craft LinkData does not expose the element that Linkit gives as the owner of the link.',
            'aliases' => ['.owner'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getHtml(',
            'replacement' => 'manual rendering',
            'reason' => 'Hyper embed/html helpers do not exist on Craft LinkData.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getData(',
            'replacement' => 'manual mapping or backup-only data',
            'reason' => 'Hyper embed/provider payload helpers do not exist on Craft LinkData.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getElement(',
            'replacement' => '.element; remove Typed Link ignoreStatus arguments',
            'reason' => 'Craft LinkData exposes `.element` and `getElement()`, but not Typed Link’s ignore-status argument.',
            'argumentsOnly' => true,
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'hasElement',
            'replacement' => 'if link.element',
            'reason' => 'Craft LinkData does not provide `hasElement()`; check `.element` directly.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getAllowCustomText(',
            'replacement' => 'remove the runtime setting check and use .label',
            'reason' => 'Craft LinkData does not expose the source field’s allow-custom-text setting.',
            'aliases' => ['.allowCustomText'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getAllowTarget(',
            'replacement' => 'remove the runtime setting check and use .target',
            'reason' => 'Craft LinkData does not expose the source field’s allow-target setting.',
            'aliases' => ['.allowTarget'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getAriaLabel(',
            'replacement' => '.ariaLabel',
            'reason' => 'Typed Link’s aria-label getter becomes the native LinkData property.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getCustomText(',
            'replacement' => 'explicit custom/default/fallback logic; .label is not equivalent',
            'reason' => 'Typed Link custom-text fallback order is not preserved by the native LinkData label.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getDefaultText(',
            'replacement' => 'preserve the field default explicitly; .label may be custom or intrinsic',
            'reason' => 'Typed Link exposes the field default independently, while LinkData resolves one effective label.',
            'aliases' => ['.defaultText'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getEnableAriaLabel(',
            'replacement' => 'remove the runtime setting check and use .ariaLabel',
            'reason' => 'Craft LinkData does not expose the source field’s enable-aria-label setting.',
            'aliases' => ['.enableAriaLabel'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getEnableTitle(',
            'replacement' => 'remove the runtime setting check and use .title',
            'reason' => 'Craft LinkData does not expose the source field’s enable-title setting.',
            'aliases' => ['.enableTitle'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getIntrinsicText(',
            'replacement' => 'type-specific intrinsic label, such as .element.title',
            'reason' => 'LinkData `.label` can contain a migrated custom/default label, so it is not always intrinsic text.',
            'aliases' => ['.intrinsicText'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getIntrinsicUrl(',
            'replacement' => '.url',
            'reason' => 'Craft LinkData exposes the resolved URL through `.url`.',
            'aliases' => ['.intrinsicUrl'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getLinkType(',
            'replacement' => '.type',
            'reason' => 'Craft LinkData exposes a short type handle rather than Typed Link’s link-type model.',
            'aliases' => ['.linkType'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getOwnerSite(',
            'replacement' => 'use the owner element site',
            'reason' => 'Craft LinkData does not expose Typed Link’s owner-site helper.',
            'aliases' => ['.ownerSite'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getTarget(',
            'replacement' => '.target',
            'reason' => 'Typed Link’s target getter becomes the native LinkData property.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getText(',
            'replacement' => '.label. Check links without a text of their own: a native link then shows the title or address of its target, not the fallback you pass here',
            'reason' => 'Typed Link checks custom, intrinsic, default, then fallback text; LinkData exposes one effective label.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getTitle(',
            'replacement' => '.title',
            'reason' => 'Typed Link’s title getter becomes the native LinkData property.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getUrl(',
            'replacement' => '.url; rewrite Typed Link URL option arrays explicitly',
            'reason' => 'A no-argument URL read remains portable, but Craft LinkData does not accept Typed Link’s URL modification options.',
            'argumentsOnly' => true,
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getSiteId(',
            'replacement' => '.element.siteId',
            'reason' => 'LinkData has no site property; the linked element knows its site.',
            'aliases' => ['.siteId'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'isCrossSiteLink(',
            'replacement' => 'compare link.element.siteId with the owner site',
            'reason' => 'Craft native Link cannot preserve the separate target site used by Typed Link’s cross-site helper.',
            'aliases' => ['.crossSiteLink'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'isEmpty(',
            'replacement' => 'if not link.url',
            'reason' => 'Craft LinkData does not expose Typed Link’s `isEmpty()` helper.',
            'aliases' => ['.empty'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'isEditorEmpty(',
            'replacement' => 'validate the native value directly',
            'reason' => 'Craft LinkData does not expose Typed Link’s editor-empty helper.',
            'aliases' => ['.editorEmpty'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'getSite(',
            'replacement' => 'resolve the site explicitly',
            'reason' => 'Craft LinkData does not expose Typed Link’s site-link helper.',
            'aliases' => ['.site'],
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'customQuery',
            'replacement' => 'urlSuffix',
            'reason' => 'Typed Link custom queries migrate to the native LinkData URL suffix.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'linkedId',
            'replacement' => 'element.id or value',
            'reason' => 'Typed Link linked IDs are represented by the native LinkData element or raw value.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'linkedSiteId',
            'replacement' => '.element.siteId',
            'reason' => 'LinkData has no site property; the linked element knows its site.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'linkedTitle',
            'replacement' => 'label or element.title',
            'reason' => 'Typed Link cached titles are represented by the native label or resolved element.',
            'sourceScoped' => true,
        ],
        [
            'pattern' => 'verbb\\hyper\\links\\',
            'replacement' => 'entry, asset, category, product, email, tel, sms, url',
            'reason' => 'Hyper type checks often use class names; Craft LinkData `.type` uses short handles.',
        ],
        [
            'pattern' => 'verbb\\\\hyper\\\\links\\\\',
            'replacement' => 'entry, asset, category, product, email, tel, sms, url',
            'reason' => 'Escaped Hyper class-name checks in PHP strings must be rewritten to Craft LinkData short handles.',
        ],
        [
            'pattern' => 'lenz\\linkfield',
            'replacement' => 'craft\\fields\\data\\LinkData',
            'reason' => 'Typed Link class references must be rewritten for Craft LinkData.',
        ],
        [
            'pattern' => 'lenz\\\\linkfield',
            'replacement' => 'craft\\fields\\data\\LinkData',
            'reason' => 'Escaped Typed Link class references must be rewritten for Craft LinkData.',
        ],
        [
            'pattern' => 'typedlinkfield',
            'replacement' => 'Craft LinkData APIs',
            'reason' => 'Legacy Typed Link plugin references must be rewritten for Craft LinkData.',
        ],
        [
            'pattern' => 'presseddigital\\linkit',
            'replacement' => 'craft\\fields\\data\\LinkData, or its `.type` for type checks',
            'reason' => 'Linkit class references must be rewritten for Craft LinkData.',
            'aliases' => ['fruitstudios\\linkit'],
        ],
        [
            'pattern' => 'presseddigital\\\\linkit',
            'replacement' => 'craft\\fields\\data\\LinkData, or its `.type` for type checks',
            'reason' => 'Escaped Linkit class references must be rewritten for Craft LinkData.',
            'aliases' => ['fruitstudios\\\\linkit'],
        ],
    ];

    public function buildAudit(?string $fieldHandle = null): AuditResult
    {
        $result = new AuditResult();
        $allFields = Craft::$app->getFields()->getAllFields(false);
        $storedFields = (new Query())
            ->select(['id', 'type', 'settings'])
            ->from('{{%fields}}')
            ->indexBy('id')
            ->all();
        $fieldsByHandle = [];

        foreach ($allFields as $field) {
            if ($fieldHandle && $field->handle !== $fieldHandle) {
                continue;
            }

            $stored = $storedFields[$field->id] ?? [];
            $sourceKind = $this->sourceKind($field, (string)($stored['type'] ?? ''));
            if ($sourceKind === null) {
                continue;
            }

            $settings = $this->mergeFieldSettings(
                $this->decodeSettings($stored['settings'] ?? null),
                array_merge(
                    $field->getAttributes(),
                    method_exists($field, 'getSettings') ? $field->getSettings() : []
                ),
            );
            if ($sourceKind === 'hyper') {
                $settings = $this->resolveHyperLinkTypes($field, $settings);
            }
            $linkTypes = $this->extractLinkTypes($settings, $sourceKind);
            $fieldLayouts = $this->extractCustomFieldLayouts($settings);
            $multi = (bool)($settings['multipleLinks'] ?? $settings['allowMultiple'] ?? false);
            $sourcePluginAvailable = $sourceKind === 'typed-link'
                ? $this->typedLinkPluginAvailable($field)
                : !$field instanceof MissingField;

            $audit = new FieldAudit([
                'fieldId' => (int)$field->id,
                'uid' => (string)$field->uid,
                'handle' => (string)$field->handle,
                'name' => (string)$field->name,
                'sourceKind' => $sourceKind,
                'sourcePluginAvailable' => $sourcePluginAvailable,
                'multi' => $multi,
                'allowedHyperTypes' => $linkTypes,
                'customFieldLayouts' => $fieldLayouts,
                'containers' => $this->discoverContainers($field),
                'rawSettings' => $settings,
            ]);

            $audit->mapping = LinkMigrator::$plugin
                ->getMappingStrategy()
                ->decide(
                    $settings,
                    $linkTypes,
                    $multi,
                    $fieldLayouts,
                    $sourceKind,
                    $this->availableSources(),
                    $this->nativeLinkCapabilities(),
                    LinkMigrator::$plugin->getPlan()->nativeField($audit, LinkMigrator::$plugin->getState()->getFieldMapping($audit->uid)) !== null,
                );
            if (!$sourcePluginAvailable) {
                $audit->mapping->status = MappingDecision::STATUS_UNSUPPORTED;
                $audit->mapping->unsupportedReasons[] = sprintf(self::PLUGIN_REASON, FieldAudit::PLUGIN_NAMES[$sourceKind]);
            }
            foreach ($this->layoutHandles($audit->containers, $audit->uid) as $handles) {
                array_push($audit->layoutHandles, ...$handles);
                if (count($handles) > 1) {
                    // There is one native field for each source field, so the values of the second
                    // place would have nowhere to go.
                    $audit->mapping->status = MappingDecision::STATUS_UNSUPPORTED;
                    $audit->mapping->unsupportedReasons[] = sprintf(self::REPEATED_REASON, implode(', ', $handles));
                }
            }
            if ($this->isUsedInsideAnotherField($audit->containers)) {
                $audit->mapping->status = MappingDecision::STATUS_UNSUPPORTED;
                $audit->mapping->unsupportedReasons[] = self::NESTED_REASON;
            }
            $audit->warnings = $audit->mapping->warnings;

            $fieldsByHandle[$audit->handle] = $audit;
        }

        $result->fields = array_values($fieldsByHandle);

        $result->codeReferences = $this->findCodeReferences();
        $result->mismatchReferences = $this->findMismatchReferences(array_values(array_unique(array_merge(
            ...array_map(static fn(FieldAudit $field) => $field->templateHandles(), $result->fields),
        ))), $this->linkitHandles($result->fields));
        $result->notes = [
            'Source plugins must remain installed and enabled during content migration so existing field values can still be hydrated.',
            'Content migration should be rerun in each environment because content is environment-specific.',
            'Link settings such as the URL suffix, title, ARIA label, class, ID and rel need Craft 5.6 or later.',
        ];

        return $result;
    }

    /**
     * The handles that each layout has for a field. A layout can give a field its own handle.
     *
     * @return string[][]
     */
    private function layoutHandles(array $layouts, string $fieldUid): array
    {
        return array_map(static fn($layout) => array_values(array_map(
            static fn($element) => $element->attribute(),
            array_filter(
                $layout->getCustomFieldElements(),
                static fn($element) => $element->getFieldUid() === $fieldUid,
            ),
        )), $layouts);
    }

    /**
     * Hyper links and Vizy blocks have a field layout and are elements, but their content is in the value
     * of the field that holds them. An element query finds none, so the field would count as verified.
     */
    private function isUsedInsideAnotherField(array $layouts): bool
    {
        foreach ($layouts as $layout) {
            foreach (['verbb\\hyper\\base\\Link', 'verbb\\vizy\\elements\\Block'] as $class) {
                if (is_a((string)$layout->type, $class, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function sourceKind(object $field, string $storedType): ?string
    {
        if ($this->isTypedLinkType($storedType) || $this->isTypedLinkType($field::class)) {
            return 'typed-link';
        }

        if (array_intersect([$storedType, $field::class], [
            'presseddigital\\linkit\\fields\\LinkitField',
            'fruitstudios\\linkit\\fields\\LinkitField',
        ]) !== []) {
            return 'linkit';
        }

        return (
            is_a($field, 'verbb\\hyper\\fields\\HyperField', true)
            || is_a($field, 'verbb\\hyper\\fields\\Hyper', true)
            || str_contains($field::class, '\\hyper\\fields\\')
            // Craft loads the field as a missing field while Hyper is disabled or not installed.
            || str_starts_with($storedType, 'verbb\\hyper\\fields\\')
        ) ? 'hyper' : null;
    }

    private function isTypedLinkType(string $type): bool
    {
        return in_array($type, [
            'lenz\\linkfield\\fields\\LinkField',
            'typedlinkfield\\fields\\LinkField',
        ], true);
    }

    private function typedLinkPluginAvailable(object $field): bool
    {
        if (!is_a($field, 'lenz\\linkfield\\fields\\LinkField') && !is_a($field, 'typedlinkfield\\fields\\LinkField')) {
            return false;
        }

        foreach (Craft::$app->getPlugins()->getAllPlugins() as $plugin) {
            if (
                (str_starts_with($plugin::class, 'lenz\\linkfield\\') || str_starts_with($plugin::class, 'typedlinkfield\\')) &&
                Craft::$app->getPlugins()->isPluginEnabled($plugin->handle)
            ) {
                return true;
            }
        }

        return false;
    }

    private function extractLinkTypes(array $settings, string $sourceKind = 'hyper'): array
    {
        if ($sourceKind === 'typed-link') {
            $types = [];
            $enableAll = ($settings['enableAllLinkTypes'] ?? false) === true;
            foreach ((array)($settings['typeSettings'] ?? []) as $type => $typeSettings) {
                // With all types on, Typed Link ignores the switch of each type, which is off by default.
                if ($enableAll || (((array)$typeSettings)['enabled'] ?? false) === true) {
                    $types[] = MappingStrategyService::hyperType((string)$type);
                }
            }

            return array_values(array_unique(array_filter($types)));
        }

        if ($sourceKind === 'linkit') {
            // Linkit stores the switch of each type as `1` or an empty string.
            $enabled = array_filter((array)($settings['types'] ?? []), static fn($type) => !empty(((array)$type)['enabled']));

            return array_map(MappingStrategyService::linkitType(...), array_keys($enabled));
        }

        $types = $settings['linkTypes'] ?? $settings['types'] ?? [];
        $handles = [];

        foreach ((array)$types as $key => $type) {
            if (is_string($type)) {
                $handles[] = MappingStrategyService::hyperType($type);
            } elseif (is_array($type) && isset($type['type'])) {
                if (($type['enabled'] ?? true) === false) {
                    continue;
                }

                $handles[] = MappingStrategyService::hyperType((string)$type['type']);
                // Hyper has no SMS type of its own: it turns the SMS type of a Craft Link field into a URL type with this name.
                if (end($handles) === 'url' && in_array('sms', array_map('strtolower', [(string)($type['handle'] ?? ''), (string)($type['label'] ?? '')]), true)) {
                    $handles[] = 'sms';
                }
            } elseif (is_array($type)) {
                if (($type['enabled'] ?? true) === false) {
                    continue;
                }

                foreach (['class', 'handle'] as $typeKey) {
                    if (isset($type[$typeKey]) && is_string($type[$typeKey])) {
                        $handles[] = MappingStrategyService::hyperType($type[$typeKey]);
                        break;
                    }
                }
            } elseif ($type !== false && is_string($key)) {
                $handles[] = MappingStrategyService::hyperType($key);
            }
        }

        return array_values(array_unique(array_filter($handles)));
    }

    private function decodeSettings(mixed $settings): array
    {
        if (is_array($settings)) {
            return $settings;
        }

        if (!is_string($settings) || $settings === '') {
            return [];
        }

        $decoded = json_decode($settings, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function mergeFieldSettings(array $stored, array $hydrated): array
    {
        return array_merge($hydrated, $stored);
    }

    /**
     * Hyper 3 stores `linkTypes: []` on a field that uses a shared Link Type Config, and
     * renames stock handles while loading the types a field owns. Only the field itself
     * knows the link types, and the handles, that its values refer to. Hyper 2 has no
     * shared configs, so its stored settings stay the source.
     */
    private function resolveHyperLinkTypes(object $field, array $settings): array
    {
        if (property_exists($field, 'linkTypeConfig')) {
            $settings['linkTypes'] = array_map(
                static fn(object $linkType): array => $linkType->getSettingsConfigForDb(),
                $field->getLinkTypes(),
            );
        }

        return $settings;
    }

    private function nativeLinkCapabilities(): array
    {
        return [
            'showLabelField' => property_exists(Link::class, 'showLabelField'),
            'advancedFields' => property_exists(Link::class, 'advancedFields'),
            'targetField' => MappingStrategyService::supportsLegacyTargetField(),
            'allowRootRelativeUrls' => property_exists(Url::class, 'allowRootRelativeUrls'),
            'allowAnchors' => property_exists(Url::class, 'allowAnchors'),
            'allowCustomSchemes' => property_exists(Url::class, 'allowCustomSchemes'),
            'sms' => MappingStrategyService::supportsLinkType('sms'),
            'product' => MappingStrategyService::supportsLinkType('product'),
        ];
    }

    private function availableSources(): array
    {
        $types = [
            'asset' => \craft\elements\Asset::class,
            'category' => \craft\elements\Category::class,
            'entry' => \craft\elements\Entry::class,
            'product' => 'craft\\commerce\\elements\\Product',
        ];
        $available = [];

        foreach ($types as $type => $elementType) {
            try {
                $available[$type] = array_values(array_filter(array_map(
                    static fn(array $source) => $source['key'] ?? null,
                    Craft::$app->getElementSources()->getSources($elementType, ElementSources::CONTEXT_FIELD),
                )));
            } catch (\Throwable) {
                $available[$type] = [];
            }
        }

        return $available;
    }

    private function extractCustomFieldLayouts(array $settings): array
    {
        $layouts = $settings['fieldLayouts'] ?? $settings['fields'] ?? [];
        return is_array($layouts) ? $layouts : [];
    }

    private function discoverContainers(object $field): array
    {
        $containers = [];

        foreach (Craft::$app->getFields()->findFieldUsages($field) as $usage) {
            $containers[] = $usage;
        }

        return $containers;
    }

    private function findCodeReferences(): array
    {
        $patterns = [
            '.url',
            '.text',
            '.linkText',
            '.target',
            'getLink(',
            'getHtml(',
            'getData(',
            'linkValue',
            '.type',
            'getElement(',
            'hasElement(',
            'Hyper',
            'linkit',
        ];

        $references = [];

        foreach ($this->codeFiles() as $fileInfo) {
            $contents = @file($fileInfo->getPathname());
            if ($contents === false) {
                continue;
            }

            foreach ($contents as $lineNumber => $line) {
                foreach ($patterns as $pattern) {
                    if (str_contains($line, $pattern)) {
                        $references[] = [
                            'file' => $fileInfo->getPathname(),
                            'line' => $lineNumber + 1,
                            'pattern' => $pattern,
                            'snippet' => trim($line),
                        ];
                    }
                }
            }
        }

        return $references;
    }

    /**
     * Files whose code can use a link value. The project config is left out: it describes the
     * source fields themselves, so it would always match.
     *
     * @return \Generator<\SplFileInfo>
     */
    private function codeFiles(): \Generator
    {
        $projectConfig = realpath((string)Craft::getAlias('@root/config/project', false));
        $seen = [];

        foreach (['@root/templates', '@templates', '@root/modules', '@root/src', '@root/config'] as $alias) {
            $root = Craft::getAlias($alias, false);
            $realRoot = $root ? realpath($root) : false;
            if (!$realRoot || !is_dir($realRoot) || isset($seen[$realRoot])) {
                continue;
            }
            $seen[$realRoot] = true;

            $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static fn(\SplFileInfo $file): bool => $projectConfig === false || $file->getRealPath() !== $projectConfig,
            ));
            foreach ($files as $file) {
                if ($file->isFile()) {
                    yield $file;
                }
            }
        }
    }

    /**
     * Finds the lines that read one of these field handles, such as `entry.ctaLink`.
     *
     * @param string[] $handles
     * @return array<string, array{file: string, line: int, snippet: string}[]>
     */
    public function findHandleReferences(array $handles): array
    {
        $references = array_fill_keys($handles, []);

        foreach ($this->codeFiles() as $fileInfo) {
            $contents = @file($fileInfo->getPathname());
            if ($contents === false) {
                continue;
            }

            $lines = $this->withoutCommentLines($contents, strtolower($fileInfo->getExtension()) === 'php');
            foreach ($lines as $lineNumber => $line) {
                foreach ($handles as $handle) {
                    $pattern = '/(?:\.|->|[\[(]\s*[\'"])' . preg_quote($handle, '/') . '(?![A-Za-z0-9_])/';
                    if (preg_match($pattern, $line) === 1) {
                        $references[$handle][] = [
                            'file' => $fileInfo->getPathname(),
                            'line' => $lineNumber + 1,
                            'snippet' => trim($contents[$lineNumber]),
                        ];
                    }
                }
            }
        }

        return $references;
    }

    /**
     * @param FieldAudit[] $fields
     * @return string[] The handles that templates can reach the Linkit fields by
     */
    public function linkitHandles(array $fields): array
    {
        return array_values(array_unique(array_merge(...array_map(
            static fn(FieldAudit $field) => $field->sourceKind === 'linkit' ? $field->templateHandles() : [],
            $fields,
        ))));
    }

    /**
     * @param string[] $sourceFieldHandles
     * @param string[] $linkitHandles Those of them that belong to a Linkit field
     */
    public function findMismatchReferences(array $sourceFieldHandles = [], array $linkitHandles = []): array
    {
        $matches = [];

        foreach ($this->codeFiles() as $fileInfo) {
            $contents = @file($fileInfo->getPathname());
            if ($contents === false) {
                continue;
            }
            $scanContents = $this->withoutCommentLines(
                $contents,
                strtolower($fileInfo->getExtension()) === 'php',
            );
            $sourceReferences = $this->sourceReferencesByLine($scanContents, $sourceFieldHandles, $linkitHandles);

            foreach ($scanContents as $lineNumber => $line) {
                foreach (self::MISMATCH_PATTERNS as $mismatch) {
                    foreach ([$mismatch['pattern'], ...($mismatch['aliases'] ?? [])] as $pattern) {
                        $candidate = [...$mismatch, 'pattern' => $pattern];
                        if (!$this->lineMatchesMismatch($scanContents, $lineNumber, $candidate, $sourceReferences[$lineNumber])) {
                            continue;
                        }

                        $matches[] = [
                            'file' => $fileInfo->getPathname(),
                            'line' => $lineNumber + 1,
                            'pattern' => $pattern,
                            'replacement' => $mismatch['replacement'],
                            'reason' => $mismatch['reason'],
                            'snippet' => trim($contents[$lineNumber]),
                        ];
                    }
                }

                if ($linkitHandles === []) {
                    continue;
                }
                preg_match_all('/\{\{-?\s*([\w.]+)\s*(?:\|\s*raw\s*)?-?\}\}/', $line, $outputs, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                $state = $sourceReferences[$lineNumber];
                $aliases = $state['linkit'];
                $event = 0;
                foreach ($outputs as [[$output, $offset], [$expression]]) {
                    while (isset($state['events'][$event]) && $state['events'][$event]['offset'] <= $offset) {
                        $aliases = $state['events'][$event++]['linkit'];
                    }
                    if (!$this->isLinkitObject($expression, $linkitHandles, $aliases)) {
                        continue;
                    }
                    $matches[] = [
                        'file' => $fileInfo->getPathname(),
                        'line' => $lineNumber + 1,
                        'pattern' => $output,
                        'replacement' => "{{ {$expression}.link ?? '' }}",
                        'reason' => 'Linkit prints a whole `<a>` tag here. Craft LinkData prints only the URL.',
                        'snippet' => trim($contents[$lineNumber]),
                    ];
                }
            }
        }

        return $matches;
    }

    private function lineMatchesMismatch(array $lines, int $lineNumber, array $mismatch, array $sourceReferences): bool
    {
        $line = $lines[$lineNumber];
        $pattern = $mismatch['pattern'];
        $containsPattern = str_starts_with($pattern, '.')
            ? preg_match('/' . preg_quote($pattern, '/') . '(?![A-Za-z0-9_])/', $line) === 1
            : str_contains($line, $pattern);
        if (!$containsPattern) {
            return false;
        }

        $positions = [];
        if (!empty($mismatch['sourceScoped'])) {
            $positions = $this->sourcePatternPositions($this->sourceContext($lines, $lineNumber), $line, $pattern, $sourceReferences);
            if ($positions === []) {
                return false;
            }
        }

        if (!empty($mismatch['argumentsOnly'])) {
            if ($positions === []) {
                $offset = 0;
                while (($position = strpos($line, $pattern, $offset)) !== false) {
                    $positions[] = $position;
                    $offset = $position + strlen($pattern);
                }
            }

            foreach ($positions as $position) {
                $tail = substr($line, $position + strlen($pattern));
                $nextLine = $lineNumber + 1;
                while (true) {
                    $trimmed = ltrim($tail);
                    if ($trimmed !== '' || !isset($lines[$nextLine])) {
                        $tail = $trimmed;
                        break;
                    }
                    $tail .= $lines[$nextLine++];
                }

                if (preg_match('/^\s*\)/', $tail) !== 1) {
                    return true;
                }

            }

            return false;
        }

        return true;
    }

    private function sourcePatternPositions(string $context, string $line, string $pattern, array $sourceReferenceState): array
    {
        $positions = [];
        $lineOffset = strlen($context) - strlen($line);
        $member = ltrim($pattern, '.');
        $states = [['offset' => 0, 'references' => $sourceReferenceState['initial']]];
        array_push($states, ...$sourceReferenceState['events']);
        foreach ($states as $stateIndex => $state) {
            $stateEnd = $states[$stateIndex + 1]['offset'] ?? strlen($line);
            foreach ($state['references'] as $reference) {
                if (!is_string($reference) || $reference === '') {
                    continue;
                }

                $receiver = (str_starts_with($reference, '$') ? '(?<![A-Za-z0-9_])' : '(?<![A-Za-z0-9_$])')
                    . preg_quote($reference, '/') . '(?![A-Za-z0-9_])';
                $regex = '/' . $receiver . '(?:[\'\"]\s*[\]\)]\s*)?\s*(?:\?\.|\.|\?->|->)\s*\K' . preg_quote($member, '/') . '/s';
                preg_match_all($regex, $context, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [, $offset]) {
                    $linePosition = $offset - $lineOffset;
                    if ($linePosition >= $state['offset'] && $linePosition < $stateEnd) {
                        $positions[] = $linePosition;
                    }
                }
            }
        }

        return array_values(array_unique($positions));
    }

    // A field or a direct alias prints a whole anchor. A property of it (e.g. entry.cta.url) does not.
    private function isLinkitObject(string $expression, array $handles, array $aliases): bool
    {
        if (!preg_match('/^\w+(?:\.\w+)*$/D', $expression)) {
            return false;
        }
        $parts = explode('.', $expression);
        $name = array_pop($parts);
        foreach ($parts as $part) {
            if (isset($aliases[$part]) || in_array($part, $handles, true)) {
                return false;
            }
        }

        if ($parts === [] && array_key_exists($name, $aliases)) {
            return $aliases[$name];
        }

        return in_array($name, $handles, true);
    }

    private function sourceReferencesByLine(array $lines, array $sourceFieldHandles, array $linkitHandles): array
    {
        $contents = implode('', $lines);
        $assignments = [];
        foreach (['/\bset\s+([A-Za-z_][A-Za-z0-9_]*)\s*=(?!=|>)\s*(.*?)(?:%}|$)/s', '/(\$[A-Za-z_][A-Za-z0-9_]*)\s*=(?!=|>)\s*(.*?);/s'] as $pattern) {
            preg_match_all($pattern, $contents, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                $endOffset = $match[0][1] + strlen($match[0][0]);
                $assignmentLine = substr_count(substr($contents, 0, $endOffset), "\n");
                $lineStart = strrpos(substr($contents, 0, $endOffset), "\n");
                $assignments[] = [
                    'endOffset' => $endOffset,
                    'line' => $assignmentLine,
                    'lineOffset' => $endOffset - ($lineStart === false ? 0 : $lineStart + 1),
                    'alias' => $match[1][0],
                    'expression' => $match[2][0],
                ];
            }
        }
        usort($assignments, static fn(array $a, array $b): int => $a['endOffset'] <=> $b['endOffset']);

        $references = $sourceFieldHandles;
        $linkitAliases = [];
        $referencesByLine = [];
        $assignmentIndex = 0;
        foreach (array_keys($lines) as $lineNumber) {
            $lineState = ['initial' => $references, 'linkit' => $linkitAliases, 'events' => []];
            while (($assignment = $assignments[$assignmentIndex] ?? null) && $assignment['line'] === $lineNumber) {
                $alias = $assignment['alias'];
                if ($linkitHandles !== []) {
                    $expression = rtrim(trim($assignment['expression']), "- \t\r\n");
                    $direct = $this->isLinkitObject($expression, $linkitHandles, $linkitAliases);
                    if ($direct || in_array($alias, $linkitHandles, true)) {
                        $linkitAliases[$alias] = $direct;
                    } else {
                        unset($linkitAliases[$alias]);
                    }
                }
                $sourceExpression = $this->lineContainsSourceReference($assignment['expression'], $references);
                if (!in_array($alias, $sourceFieldHandles, true)) {
                    $references = array_values(array_diff($references, [$alias]));
                }
                if ($sourceExpression) {
                    $references[] = $alias;
                }
                $references = array_values(array_unique($references));
                $lineState['events'][] = [
                    'offset' => $assignment['lineOffset'],
                    'references' => $references,
                    'linkit' => $linkitAliases,
                ];
                $assignmentIndex++;
            }
            $referencesByLine[$lineNumber] = $lineState;
        }

        return $referencesByLine;
    }

    private function sourceContext(array $lines, int $lineNumber): string
    {
        $context = $lines[$lineNumber];
        for ($index = $lineNumber - 1, $minimum = max(0, $lineNumber - 20); $index >= $minimum; $index--) {
            $previous = $lines[$index];
            $boundary = false;
            $boundaryLength = 0;
            foreach ([';' => 1, '}}' => 2, '%}' => 2] as $delimiter => $length) {
                $position = strrpos($previous, $delimiter);
                if ($position !== false && ($boundary === false || $position > $boundary)) {
                    $boundary = $position;
                    $boundaryLength = $length;
                }
            }
            if ($boundary !== false) {
                $context = substr($previous, $boundary + $boundaryLength) . $context;
                break;
            }

            $context = $previous . $context;
            if (str_contains($previous, '{{') || str_contains($previous, '{%') || str_contains($previous, '<?php')) {
                break;
            }
        }

        return $context;
    }

    private function withoutCommentLines(array $lines, bool $php): array
    {
        $contents = implode('', $lines);
        if ($php) {
            $masked = '';
            foreach (token_get_all($contents) as $token) {
                $masked .= is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
                    ? $this->maskComment($token[1])
                    : (is_array($token) ? $token[1] : $token);
            }
        } else {
            $masked = $this->withoutTwigComments($contents);
        }

        return preg_split('/(?<=\n)/', $masked, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function withoutTwigComments(string $contents): string
    {
        $masked = $contents;
        $length = strlen($contents);
        $state = 'data';
        $quote = null;
        for ($index = 0; $index < $length; $index++) {
            if ($state === 'data') {
                if (substr($contents, $index, 2) === '{#') {
                    $end = strpos($contents, '#}', $index + 2);
                    $end = $end === false ? $length : $end + 2;
                    $comment = substr($contents, $index, $end - $index);
                    $masked = substr_replace($masked, $this->maskComment($comment), $index, strlen($comment));
                    $index = $end - 1;
                } elseif (in_array(substr($contents, $index, 2), ['{{', '{%'], true)) {
                    $state = $contents[$index + 1] === '{' ? 'variable' : 'block';
                    $index++;
                }
                continue;
            }

            $character = $contents[$index];
            if ($quote !== null) {
                if ($character === '\\') {
                    $index++;
                } elseif ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if (substr($contents, $index, 2) === '{#') {
                $end = strpos($contents, '#}', $index + 2);
                $end = $end === false ? $length : $end + 2;
                $comment = substr($contents, $index, $end - $index);
                $masked = substr_replace($masked, $this->maskComment($comment), $index, strlen($comment));
                $index = $end - 1;
            } elseif ($character === '\'' || $character === '"') {
                $quote = $character;
            } elseif ($character === '#') {
                $end = strpos($contents, "\n", $index);
                $end = $end === false ? $length : $end;
                $comment = substr($contents, $index, $end - $index);
                $masked = substr_replace($masked, $this->maskComment($comment), $index, strlen($comment));
                $index = $end - 1;
            } elseif (($state === 'variable' && substr($contents, $index, 2) === '}}')
                || ($state === 'block' && substr($contents, $index, 2) === '%}')) {
                $state = 'data';
                $index++;
            }
        }

        return $masked;
    }

    private function maskComment(string $comment): string
    {
        return preg_replace('/[^\r\n]/', ' ', $comment) ?? $comment;
    }

    private function lineContainsSourceReference(string $line, array $sourceReferences): bool
    {
        foreach ($sourceReferences as $reference) {
            $boundary = str_starts_with((string)$reference, '$') ? '(?<![A-Za-z0-9_])' : '(?<![A-Za-z0-9_$])';
            if (is_string($reference) && $reference !== '' && preg_match('/' . $boundary . preg_quote($reference, '/') . '(?![A-Za-z0-9_])/', $line)) {
                return true;
            }
        }

        return false;
    }
}
