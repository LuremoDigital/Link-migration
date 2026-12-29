<?php

namespace luremo\linkmigrator\services;

use craft\base\Component;
use craft\fields\Link;
use craft\fields\linktypes\Sms;
use luremo\linkmigrator\models\FieldAudit;
use luremo\linkmigrator\models\MappingDecision;

class MappingStrategyService extends Component
{
    public const MULTIPLE_REASON = '%s field allows multiple links; Craft native Link is single-value.';
    public const TYPE_REASON = 'Custom or unsupported %s link type "%s" requires manual review.';
    public const SOURCES_REASON = '%s %s source restrictions no longer exist in this Craft installation; refusing to broaden access.';
    public const NO_TYPES_REASON = '%s field has no enabled link types.';

    private const TYPE_MAP = [
        'asset' => 'asset',
        'category' => 'category',
        'email' => 'email',
        'entry' => 'entry',
        'phone' => 'tel',
        'tel' => 'tel',
        'url' => 'url',
    ];
    public const TYPED_LINK_TYPE_MAP = self::TYPE_MAP + ['custom' => 'url'];

    /** Linkit types that hold a full URL. */
    public const LINKIT_SOCIAL_TYPES = ['twitter', 'facebook', 'instagram', 'linkedin'];

    /** Native types that not every installation has, with the class that has to provide them. */
    private const OPTIONAL_TYPE_CLASSES = [
        'product' => 'craft\\commerce\\linktypes\\Product',
        'sms' => Sms::class,
    ];

    /** The source types that need them. */
    private const OPTIONAL_TYPE_MAP = [
        'hyper' => ['product' => 'product', 'sms' => 'sms'],
        'typed-link' => ['craftcommerce-product' => 'product'],
        'linkit' => ['product' => 'product'],
    ];

    public static function hyperType(string $type): string
    {
        $class = strtolower(ltrim($type, '\\'));
        $name = preg_replace('/^.*\\\\/', '', $class);
        // Only Hyper's own Product uses Commerce IDs. Older links can store the short name.
        if ($name === 'product' && !in_array($class, ['product', 'verbb\\hyper\\links\\product'], true)) {
            return $type;
        }

        return $name;
    }

    public static function supportsLegacyTargetField(string $linkClass = Link::class): bool
    {
        return property_exists($linkClass, 'showTargetField');
    }

    public static function supportsLinkType(string $type): bool
    {
        $class = self::OPTIONAL_TYPE_CLASSES[$type];

        return ((new Link(['types' => [$type]]))->getLinkTypes()[$type] ?? null) instanceof $class;
    }

    /**
     * The short name of a link type that comes with Linkit, or the whole class name of any other type:
     * a type of another plugin can have the same short name.
     */
    public static function linkitType(string $class): string
    {
        return preg_match('/^(?:presseddigital|fruitstudios)\\\\linkit\\\\models\\\\(\w+)$/i', $class, $matches) === 1
            ? strtolower($matches[1])
            : $class;
    }

    public function decide(
        array $settings,
        array $linkTypes,
        bool $multi,
        array $fieldLayouts,
        string $sourceKind = 'hyper',
        array $availableSources = [],
        array $capabilities = []
    ): MappingDecision
    {
        $decision = new MappingDecision();

        $sourceLabel = FieldAudit::SOURCE_LABELS[$sourceKind];

        if ($multi) {
            $decision->status = MappingDecision::STATUS_UNSUPPORTED;
            $decision->unsupportedReasons[] = sprintf(self::MULTIPLE_REASON, $sourceLabel);
            return $decision;
        }

        if ($linkTypes === []) {
            if ($sourceKind === 'typed-link') {
                $decision->status = MappingDecision::STATUS_UNSUPPORTED;
                $decision->unsupportedReasons[] = 'Typed Link enabled link types could not be determined; refusing to prepare a broader native field.';
                return $decision;
            }

            $typesConfigured = array_key_exists('linkTypes', $settings) || array_key_exists('types', $settings);
            if ($sourceKind === 'linkit' || ($typesConfigured && empty($settings['enableAllLinkTypes']))) {
                $decision->status = MappingDecision::STATUS_UNSUPPORTED;
                $decision->unsupportedReasons[] = sprintf(self::NO_TYPES_REASON, $sourceLabel);
                return $decision;
            }

            $linkTypes = array_keys(self::TYPE_MAP);
            $decision->warnings[] = "$sourceLabel field does not list enabled link types; using Craft Link defaults.";
        }

        $typeMap = $sourceKind === 'typed-link' ? self::TYPED_LINK_TYPE_MAP : self::TYPE_MAP;
        foreach ($linkTypes as $type) {
            $normalized = strtolower((string)$type);

            if ($sourceKind === 'linkit' && in_array($normalized, self::LINKIT_SOCIAL_TYPES, true)) {
                $decision->craftLinkTypes[] = 'url';
                continue;
            }

            if (isset($typeMap[$normalized])) {
                $decision->craftLinkTypes[] = $typeMap[$normalized];
                continue;
            }

            $optionalType = self::OPTIONAL_TYPE_MAP[$sourceKind][$normalized] ?? null;
            if ($optionalType !== null && ($capabilities[$optionalType] ?? false)) {
                $decision->craftLinkTypes[] = $optionalType;
                continue;
            }

            $decision->unsupportedReasons[] = sprintf(
                self::TYPE_REASON,
                $sourceLabel,
                $type
            );
            $decision->lossyAttributes[] = 'customTypeFallback';
        }

        $decision->craftLinkTypes = array_values(array_unique($decision->craftLinkTypes));

        // The content migration holds up the field if it finds a link of such a type.
        if ($sourceKind !== 'hyper' && $decision->craftLinkTypes !== []) {
            array_push($decision->warnings, ...$decision->unsupportedReasons);
            $decision->unsupportedReasons = [];
        }

        if (!empty($fieldLayouts)) {
            $decision->warnings[] = 'Custom field layouts on Hyper link types are not migrated to native Link.';
            $decision->lossyAttributes[] = 'customFields';
            $decision->legacyBackupKeys[] = 'fields';
        }

        if (($settings['enableAllLinkTypes'] ?? false) === true) {
            $decision->warnings[] = "$sourceLabel field uses broad link-type allowances; verify the generated Link field settings.";
        }

        if ($sourceKind === 'typed-link') {
            $this->mapTypedLinkSettings($decision, $settings, $availableSources, $capabilities);
        } elseif ($sourceKind === 'linkit') {
            $this->mapLinkitSettings($decision, $settings, $availableSources, $capabilities);
        } else {
            foreach ((array)($settings['linkTypes'] ?? []) as $linkType) {
                if (
                    in_array('product', $decision->craftLinkTypes, true) &&
                    is_array($linkType) &&
                    ($linkType['type'] ?? null) === 'verbb\\hyper\\links\\Product' &&
                    ($linkType['enabled'] ?? true) &&
                    !in_array($linkType['sources'] ?? '*', ['*', ['*']], true)
                ) {
                    $decision->warnings[] = 'A Hyper product link type limits which products can be chosen. The native field does not take that over: set it again under Product Sources in its settings.';
                    break;
                }
            }
            $decision->showLabelField = true;
            $decision->advancedFields = ['label', 'target', 'urlSuffix', 'title', 'class', 'id', 'rel', 'ariaLabel'];
            if (!($capabilities['advancedFields'] ?? true)) {
                $decision->showTargetField = $capabilities['targetField'] ?? false;
                $lost = ['title', 'ARIA label', 'classes', 'URL suffix', ...($decision->showTargetField ? [] : ['new tab setting'])];
                $decision->warnings[] = sprintf(
                    'This Craft version cannot store these settings of Hyper links, so they are not copied: %s. Update to Craft 5.6 or later first if you use them.',
                    implode(', ', $lost),
                );
                array_push($decision->lossyAttributes, 'title', 'ariaLabel', 'class', 'urlSuffix', ...($decision->showTargetField ? [] : ['target']));
            }
        }

        if ($decision->unsupportedReasons !== []) {
            $decision->status = $sourceKind !== 'hyper' || $decision->craftLinkTypes === []
                ? MappingDecision::STATUS_UNSUPPORTED
                : MappingDecision::STATUS_PARTIAL;
        } elseif ($decision->warnings !== []) {
            $decision->status = MappingDecision::STATUS_PARTIAL;
        } else {
            $decision->status = MappingDecision::STATUS_SUPPORTED;
        }

        return $decision;
    }

    private function mapLinkitSettings(
        MappingDecision $decision,
        array $settings,
        array $availableSources,
        array $capabilities
    ): void {
        $typeSettings = [];
        $unmapped = [];
        foreach ((array)($settings['types'] ?? []) as $class => $type) {
            $type = (array)$type;
            // Linkit stores the switch as `1` or an empty string.
            if (empty($type['enabled'])) {
                continue;
            }

            // Like Linkit, allow all sources if the setting is missing.
            $typeSettings[self::linkitType((string)$class)] = [...$type, 'sources' => $type['sources'] ?? '*'];
            foreach (['customLabel', 'customPlaceholder', 'customSelectionLabel'] as $setting) {
                if (trim((string)($type[$setting] ?? '')) !== '') {
                    $unmapped[] = $setting;
                }
            }
        }

        if (isset($typeSettings['product'])) {
            // The name that Typed Link has for this type.
            $typeSettings['craftCommerce-product'] = $typeSettings['product'];
        }

        $this->mapTypedLinkSettings($decision, [
            'allowCustomText' => !empty($settings['allowCustomText']),
            'defaultText' => $settings['defaultText'] ?? '',
            'allowTarget' => !empty($settings['allowTarget']),
            // Linkit always adds this to links that open in a new tab.
            'autoNoReferrer' => true,
            'enableTitle' => false,
            'enableAriaLabel' => false,
            'typeSettings' => $typeSettings,
        ], $availableSources, $capabilities, 'Linkit');

        $socialTypes = array_intersect(self::LINKIT_SOCIAL_TYPES, array_keys($typeSettings));
        if ($socialTypes !== []) {
            $decision->warnings[] = sprintf('These Linkit link types become URL links, which accept any address: %s.', implode(', ', $socialTypes));
        }

        foreach (array_unique($unmapped) as $setting) {
            $decision->warnings[] = sprintf('Linkit %s has no equivalent native Link field setting.', $setting);
            $decision->lossyAttributes[] = $setting;
        }

        if (!isset($typeSettings['url'])) {
            return;
        }

        foreach ([
            'allowPaths' => 'allowRootRelativeUrls',
            'allowHash' => 'allowAnchors',
            'allowMailto' => 'allowCustomSchemes',
        ] as $setting => $nativeSetting) {
            if (($typeSettings['url'][$setting] ?? true) && ($capabilities[$nativeSetting] ?? false)) {
                $decision->typeSettings['url'][$nativeSetting] = true;
            }
        }
        if ($typeSettings['url']['allowAlias'] ?? true) {
            $decision->warnings[] = 'Linkit URL links can start with an alias, such as `@web`. Craft links cannot, so a link with an alias holds up the field.';
        }
        if (($typeSettings['url']['allowMailto'] ?? true) && !($capabilities['allowCustomSchemes'] ?? false)) {
            $decision->warnings[] = 'Linkit URL links can hold a `mailto:` address. This Craft version cannot store that in a URL link, so such a link holds up the field. Update to Craft 5.7 or later first if you use them.';
        }
    }

    private function mapTypedLinkSettings(
        MappingDecision $decision,
        array $settings,
        array $availableSources,
        array $capabilities,
        string $sourceLabel = 'Typed Link'
    ): void {
        $showLabelField = ($settings['allowCustomText'] ?? true) || trim((string)($settings['defaultText'] ?? '')) !== '';
        if ($showLabelField && ($capabilities['showLabelField'] ?? true)) {
            $decision->showLabelField = true;
        } elseif ($showLabelField) {
            $decision->warnings[] = "$sourceLabel custom text is preserved in optional backups; this Craft version cannot show native Link labels.";
            $decision->lossyAttributes[] = 'customText';
        }

        $advancedSupported = $capabilities['advancedFields'] ?? true;
        $allTypeSettings = (array)($settings['typeSettings'] ?? []);
        $customSettings = (array)($allTypeSettings['custom'] ?? []);
        $customEnabled = ($settings['enableAllLinkTypes'] ?? false) === true
            || ($customSettings['enabled'] ?? false) === true;
        if (
            $customEnabled &&
            !empty($customSettings['disableValidation']) &&
            in_array('url', $decision->craftLinkTypes, true)
        ) {
            $urlSettings = [];
            foreach (['allowRootRelativeUrls', 'allowAnchors', 'allowCustomSchemes'] as $setting) {
                if ($capabilities[$setting] ?? false) {
                    $urlSettings[$setting] = true;
                }
            }
            if ($urlSettings !== []) {
                $decision->typeSettings['url'] = $urlSettings;
            }
        }

        if ($settings['allowTarget'] ?? false) {
            if ($advancedSupported) {
                $decision->advancedFields[] = 'target';
            } elseif ($capabilities['targetField'] ?? false) {
                $decision->showTargetField = true;
            } else {
                $decision->warnings[] = "$sourceLabel target values are preserved in optional backups; this Craft version cannot store them.";
                $decision->lossyAttributes[] = 'target';
            }
        }

        if (($settings['allowTarget'] ?? false) && !empty($settings['autoNoReferrer'])) {
            if ($advancedSupported) {
                $decision->advancedFields[] = 'rel';
            } else {
                $decision->warnings[] = "$sourceLabel automatic noreferrer values are preserved in optional backups; this Craft version cannot store them.";
                $decision->lossyAttributes[] = 'autoNoReferrer';
            }
        }

        foreach (['customTextRequired', 'customTextMaxLength'] as $setting) {
            if (empty($settings[$setting])) {
                continue;
            }

            $decision->warnings[] = sprintf('Typed Link %s has no equivalent native Link field setting.', $setting);
            $decision->lossyAttributes[] = $setting;
        }

        foreach ([
            'enableTitle' => 'title',
            'enableAriaLabel' => 'ariaLabel',
        ] as $setting => $nativeField) {
            if (!($settings[$setting] ?? true)) {
                continue;
            }

            if ($advancedSupported) {
                $decision->advancedFields[] = $nativeField;
            } else {
                $decision->warnings[] = sprintf('Typed Link %s is preserved in optional backups; this Craft version cannot store it.', $nativeField);
                $decision->lossyAttributes[] = $nativeField;
            }
        }

        foreach ($decision->craftLinkTypes as $type) {
            $typedType = $type === 'product' ? 'craftCommerce-product' : $type;
            $typeSettings = (array)($allTypeSettings[$typedType] ?? []);
            if (!empty($typeSettings['allowCustomQuery'])) {
                if ($advancedSupported) {
                    $decision->advancedFields[] = 'urlSuffix';
                } else {
                    $decision->warnings[] = 'Typed Link custom query suffixes are preserved in optional backups; this Craft version cannot store them.';
                    $decision->lossyAttributes[] = 'customQuery';
                }
            }

            if (!in_array($type, ['asset', 'category', 'entry', 'product'], true) || !array_key_exists('sources', $typeSettings)) {
                continue;
            }

            $sources = $this->normalizeSources($typeSettings['sources']);
            if ($sources === '*') {
                $decision->typeSettings[$type] = ['sources' => '*'];
                continue;
            }

            $validSources = array_values(array_intersect($sources, $availableSources[$type] ?? []));
            if ($validSources === []) {
                $decision->unsupportedReasons[] = sprintf(
                    self::SOURCES_REASON,
                    $sourceLabel,
                    $type
                );
                continue;
            }

            if (count($validSources) !== count($sources)) {
                $decision->warnings[] = sprintf(
                    '%s %s source restrictions were narrowed to sources that still exist in this Craft installation.',
                    $sourceLabel,
                    $type
                );
            }

            $decision->typeSettings[$type] = ['sources' => $validSources];
        }

        $decision->advancedFields = array_values(array_unique($decision->advancedFields));
        $decision->lossyAttributes = array_values(array_unique($decision->lossyAttributes));

        if ($decision->unsupportedReasons !== []) {
            $decision->status = MappingDecision::STATUS_UNSUPPORTED;
        }
    }

    private function normalizeSources(mixed $sources): array|string
    {
        if ($sources === '*') {
            return '*';
        }

        if (!is_array($sources)) {
            $source = trim((string)$sources);
            return $source === '' ? [] : [$source];
        }

        $sources = array_values(array_unique(array_map(
            'trim',
            array_filter($sources, static fn($source) => is_string($source)),
        )));
        $sources = array_values(array_filter($sources, static fn(string $source) => $source !== ''));
        return in_array('*', $sources, true) ? '*' : $sources;
    }
}
