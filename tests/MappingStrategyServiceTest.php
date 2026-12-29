<?php

declare(strict_types=1);

namespace luremo\linkmigrator\tests;

use craft\fields\linktypes\Entry;
use luremo\linkmigrator\models\MappingDecision;
use luremo\linkmigrator\services\MappingStrategyService;
use PHPUnit\Framework\TestCase;

final class LegacyLinkFieldFixture
{
    public bool $showTargetField = false;
}

final class MappingStrategyServiceTest extends TestCase
{
    public function testDetectsLegacyShowTargetFieldCapability(): void
    {
        self::assertTrue(MappingStrategyService::supportsLegacyTargetField(LegacyLinkFieldFixture::class));
        self::assertFalse(MappingStrategyService::supportsLegacyTargetField(\stdClass::class));
    }

    public function testMapsSupportedHyperTypesToNativeLinkTypes(): void
    {
        $decision = $this->service()->decide([], ['url', 'email', 'phone', 'entry'], false, []);

        self::assertSame(MappingDecision::STATUS_SUPPORTED, $decision->status);
        self::assertSame(['url', 'email', 'tel', 'entry'], $decision->craftLinkTypes);
        self::assertContains('label', $decision->advancedFields);
        self::assertContains('target', $decision->advancedFields);
        self::assertContains('title', $decision->advancedFields);
        self::assertContains('ariaLabel', $decision->advancedFields);
    }

    public function testHyperFieldsOnOlderCraftVersionsNameWhatGetsLost(): void
    {
        // Craft 5.5 has its own setting for the new tab, and no other attributes yet.
        $decision = $this->service()->decide([], ['url'], false, [], capabilities: ['advancedFields' => false, 'targetField' => true]);
        self::assertTrue($decision->showTargetField);
        self::assertStringContainsString('title', $decision->warnings[0]);
        self::assertStringNotContainsString('new tab', $decision->warnings[0]);

        $decision = $this->service()->decide([], ['url'], false, [], capabilities: ['advancedFields' => false, 'targetField' => false]);
        self::assertFalse($decision->showTargetField);
        self::assertStringContainsString('new tab', $decision->warnings[0]);

        $decision = $this->service()->decide([], ['url'], false, [], capabilities: ['advancedFields' => true, 'targetField' => false]);
        self::assertFalse($decision->showTargetField);
        self::assertSame([], $decision->warnings);
    }

    public function testMultipleHyperLinksAreUnsupported(): void
    {
        $decision = $this->service()->decide([], ['url'], true, []);

        self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decision->status);
        self::assertSame([], $decision->craftLinkTypes);
        self::assertNotEmpty($decision->unsupportedReasons);
    }

    public function testConfiguredFieldWithNoEnabledTypesIsUnsupported(): void
    {
        $decision = $this->service()->decide(['linkTypes' => []], [], false, []);

        self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decision->status);
        self::assertSame([], $decision->craftLinkTypes);
        self::assertStringContainsString('no enabled link types', $decision->unsupportedReasons[0]);
    }

    public function testTypedLinkFieldWithUnknownEnabledTypesIsUnsupported(): void
    {
        $decision = $this->service()->decide([], [], false, [], 'typed-link');

        self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decision->status);
        self::assertSame([], $decision->craftLinkTypes);
        self::assertStringContainsString('could not be determined', $decision->unsupportedReasons[0]);
    }

    public function testUnknownTypeBecomesPartialWhenSomeTypesAreSupported(): void
    {
        $decision = $this->service()->decide([], ['url', 'bespoke'], false, []);

        self::assertSame(MappingDecision::STATUS_PARTIAL, $decision->status);
        self::assertSame(['url'], $decision->craftLinkTypes);
        self::assertSame(['customTypeFallback'], $decision->lossyAttributes);
    }

    public function testMapsHyperSmsLinksWhenCraftHasTheType(): void
    {
        $decision = $this->service()->decide([], ['url', 'sms'], false, [], capabilities: ['sms' => true]);
        self::assertSame(MappingDecision::STATUS_SUPPORTED, $decision->status);
        self::assertSame(['url', 'sms'], $decision->craftLinkTypes);

        $decision = $this->service()->decide([], ['url', 'sms'], false, [], capabilities: ['sms' => false]);
        self::assertSame(MappingDecision::STATUS_PARTIAL, $decision->status);
        self::assertSame(['url'], $decision->craftLinkTypes);
        self::assertStringContainsString('"sms"', $decision->unsupportedReasons[0]);
    }

    public function testMapsProductLinksWhenCommerceHasTheType(): void
    {
        foreach (['hyper' => 'product', 'typed-link' => 'craftcommerce-product', 'linkit' => 'product'] as $sourceKind => $type) {
            $decision = $this->service()->decide([], ['url', $type], false, [], $sourceKind, [], ['product' => true]);
            self::assertSame(['url', 'product'], $decision->craftLinkTypes, $sourceKind);
            self::assertSame(MappingDecision::STATUS_SUPPORTED, $decision->status, $sourceKind);

            $decision = $this->service()->decide([], ['url', $type], false, [], $sourceKind, [], ['product' => false]);
            self::assertSame(['url'], $decision->craftLinkTypes, $sourceKind);
            self::assertSame(MappingDecision::STATUS_PARTIAL, $decision->status, $sourceKind);
            self::assertStringContainsString("\"$type\"", implode([...$decision->warnings, ...$decision->unsupportedReasons]), $sourceKind);
        }

        $variant = $this->service()->decide([], ['variant'], false, [], capabilities: ['product' => true]);
        self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $variant->status);
    }

    public function testKeepsTypedLinkProductSourceRestrictions(): void
    {
        $decide = fn(mixed $sources): MappingDecision => $this->service()->decide(
            ['typeSettings' => ['craftCommerce-product' => ['enabled' => true, 'sources' => $sources]]],
            ['craftcommerce-product'],
            false,
            [],
            'typed-link',
            ['product' => ['*', 'productType:mugs', 'productType:shirts']],
            ['product' => true],
        );

        self::assertSame(['sources' => ['productType:mugs']], $decide(['productType:mugs'])->typeSettings['product']);
        self::assertSame(['sources' => '*'], $decide('*')->typeSettings['product']);

        $narrowed = $decide(['productType:mugs', 'productType:removed']);
        self::assertSame(['sources' => ['productType:mugs']], $narrowed->typeSettings['product']);
        self::assertStringContainsString('narrowed', $narrowed->warnings[0]);

        $stale = $decide(['productType:removed']);
        self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $stale->status);
        self::assertStringContainsString('no longer exist', $stale->unsupportedReasons[0]);
    }

    public function testKeepsLinkitProductSourceRestrictions(): void
    {
        $decide = fn(mixed $sources): MappingDecision => $this->service()->decide(
            ['types' => ['presseddigital\\linkit\\models\\Product' => ['enabled' => '1', 'sources' => $sources]]],
            ['product'],
            false,
            [],
            'linkit',
            ['product' => ['*', 'productType:mugs']],
            ['product' => true],
        );

        self::assertSame(['sources' => ['productType:mugs']], $decide(['productType:mugs'])->typeSettings['product']);
        self::assertSame(['sources' => '*'], $decide('*')->typeSettings['product']);
        self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decide(['productType:removed'])->status);
    }

    public function testKeepsHyperSourceRestrictions(): void
    {
        $entry = ['type' => 'verbb\\hyper\\links\\Entry', 'enabled' => true];
        $sources = fn(array ...$linkTypes): mixed => $this->decideHyper($linkTypes)->typeSettings['entry']['sources'] ?? '*';

        self::assertSame(['section:news'], $sources(['sources' => ['section:news']] + $entry));
        // Several link types become one, which allows what any of them did.
        self::assertSame(['section:news', 'singles'], $sources(['sources' => ['section:news']] + $entry, ['sources' => ['singles']] + $entry));
        self::assertSame(['section:news'], $sources(['sources' => ['section:news']] + $entry, ['enabled' => false, 'sources' => '*'] + $entry));
        foreach (['*', ['*'], null] as $all) {
            self::assertSame('*', $sources(['sources' => ['section:news']] + $entry, ['sources' => $all] + $entry));
        }
        self::assertSame('*', $sources(['sources' => ['section:news']] + $entry, $entry));

        $decision = $this->decideHyper([
            ['sources' => ['volume:images']] + ['type' => 'verbb\\hyper\\links\\Asset'],
            ['sources' => ['group:topics']] + ['type' => 'verbb\\hyper\\links\\Category'],
            ['sources' => ['productType:mugs']] + ['type' => 'verbb\\hyper\\links\\Product'],
        ]);
        self::assertSame(MappingDecision::STATUS_SUPPORTED, $decision->status);
        self::assertSame([
            'asset' => ['sources' => ['volume:images']],
            'category' => ['sources' => ['group:topics']],
            'product' => ['sources' => ['productType:mugs']],
        ], $decision->typeSettings);
    }

    public function testHyperSourceRestrictionsDoNotShowMoreEntriesThanBefore(): void
    {
        $settings = $this->decideHyper([['type' => 'verbb\\hyper\\links\\Entry', 'sources' => ['section:news']]])->typeSettings['entry'];
        $entryLinks = new Entry($settings);

        self::assertSame(['section:news'], $entryLinks->sources);
        if (property_exists($entryLinks, 'showUnpermittedSections')) {
            self::assertFalse($entryLinks->showUnpermittedSections);
            self::assertFalse($entryLinks->showUnpermittedEntries);
        }
    }

    public function testNarrowsOrRefusesHyperSourcesThatNoLongerExist(): void
    {
        $decide = fn(mixed $sources, bool $isPrepared = false): MappingDecision => $this->decideHyper([
            ['type' => 'verbb\\hyper\\links\\Url'],
            ['type' => 'verbb\\hyper\\links\\Entry', 'sources' => $sources],
        ], $isPrepared);

        $decision = $decide(['section:news', 'section:removed']);
        self::assertSame(MappingDecision::STATUS_PARTIAL, $decision->status);
        self::assertSame(['section:news'], $decision->typeSettings['entry']['sources']);
        self::assertStringContainsString('narrowed', $decision->warnings[0]);

        foreach ([['section:removed'], ['-1'], [], ''] as $sources) {
            $decision = $decide($sources);
            self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decision->status);
            self::assertSame([sprintf(MappingStrategyService::SOURCES_REASON, 'Hyper', 'entry')], $decision->unsupportedReasons);
        }

        // The native field is already there, so refusing would only leave its links behind.
        $decision = $decide(['section:removed'], true);
        self::assertSame(MappingDecision::STATUS_PARTIAL, $decision->status);
        self::assertSame([sprintf(MappingStrategyService::PREPARED_SOURCES_WARNING, 'Hyper', 'entry')], $decision->warnings);
    }

    private function decideHyper(array $linkTypes, bool $isPrepared = false): MappingDecision
    {
        return $this->service()->decide(
            ['linkTypes' => $linkTypes],
            array_map(static fn(array $linkType) => strtolower(substr((string)strrchr($linkType['type'], '\\'), 1)), $linkTypes),
            false,
            [],
            availableSources: [
                'asset' => ['*', 'volume:images'],
                'category' => ['*', 'group:topics'],
                'entry' => ['*', 'singles', 'section:news'],
                'product' => ['*', 'productType:mugs'],
            ],
            capabilities: ['product' => true],
            isPrepared: $isPrepared,
        );
    }

    public function testReportsHyperSelectionConditions(): void
    {
        $decide = fn(array $linkType): array => $this->service()->decide(
            ['linkTypes' => [$linkType + ['type' => 'verbb\\hyper\\links\\Entry', 'enabled' => true, 'sources' => '*']]],
            ['entry'],
            false,
            [],
        )->warnings;
        $condition = ['selectionCondition' => ['conditionRules' => [['class' => 'craft\\elements\\conditions\\SlugConditionRule']]]];

        self::assertStringContainsString('has a condition', $decide($condition)[0]);
        self::assertSame([], $decide(['enabled' => false] + $condition));
        self::assertSame([], $decide(['selectionCondition' => ['conditionRules' => []]]));
        self::assertSame([], $decide([]));
    }

    public function testCustomFieldLayoutsRequireBackupAndPartialReview(): void
    {
        $decision = $this->service()->decide([], ['asset'], false, ['asset' => ['foo']]);

        self::assertSame(MappingDecision::STATUS_PARTIAL, $decision->status);
        self::assertSame(['customFields'], $decision->lossyAttributes);
        self::assertSame(['fields'], $decision->legacyBackupKeys);
    }

    public function testMapsTypedLinkSettingsAndNarrowedElementSources(): void
    {
        $decision = $this->service()->decide(
            [
                'allowCustomText' => true,
                'allowTarget' => true,
                'enableTitle' => true,
                'enableAriaLabel' => true,
                'typeSettings' => [
                    'entry' => ['enabled' => true, 'sources' => ['section:news', 'section:removed'], 'allowCustomQuery' => true],
                    'url' => ['enabled' => true],
                ],
            ],
            ['entry', 'url'],
            false,
            [],
            'typed-link',
            ['entry' => ['section:news'], 'url' => []],
            ['showLabelField' => true, 'advancedFields' => true],
        );

        self::assertSame(MappingDecision::STATUS_PARTIAL, $decision->status);
        self::assertSame(['entry', 'url'], $decision->craftLinkTypes);
        self::assertTrue($decision->showLabelField);
        self::assertSame(['section:news'], $decision->typeSettings['entry']['sources']);
        self::assertContains('target', $decision->advancedFields);
        self::assertContains('title', $decision->advancedFields);
        self::assertContains('ariaLabel', $decision->advancedFields);
        self::assertContains('urlSuffix', $decision->advancedFields);
        self::assertNotEmpty($decision->warnings);
    }

    public function testRefusesTypedLinkFieldWhenAllConfiguredSourcesAreStale(): void
    {
        $decision = $this->service()->decide(
            ['typeSettings' => ['entry' => ['enabled' => true, 'sources' => ['section:removed']]]],
            ['entry'],
            false,
            [],
            'typed-link',
            ['entry' => ['section:news']],
        );

        self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decision->status);
        self::assertStringContainsString('no longer exist', $decision->unsupportedReasons[0]);
    }

    public function testRejectsExplicitEmptySourceRestrictionsWithoutBroadeningAccess(): void
    {
        foreach ([null, '', '   ', []] as $sources) {
            $decision = $this->service()->decide(
                ['typeSettings' => ['entry' => ['enabled' => true, 'sources' => $sources]]],
                ['entry'],
                false,
                [],
                'typed-link',
                ['entry' => ['section:news']],
            );

            self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decision->status, var_export($sources, true));
        }

        $unrestricted = $this->service()->decide(
            ['typeSettings' => ['entry' => ['enabled' => true, 'sources' => '*']]],
            ['entry'],
            false,
            [],
            'typed-link',
            ['entry' => ['section:news']],
        );
        self::assertSame('*', $unrestricted->typeSettings['entry']['sources']);
    }

    public function testUsesLegacyNativeTargetSettingWhenAdvancedFieldsAreUnavailable(): void
    {
        $decision = $this->service()->decide(
            [
                'allowCustomText' => false,
                'allowTarget' => true,
                'enableTitle' => false,
                'enableAriaLabel' => false,
            ],
            ['url'],
            false,
            [],
            'typed-link',
            [],
            ['showLabelField' => false, 'advancedFields' => false, 'targetField' => true],
        );

        self::assertSame(MappingDecision::STATUS_SUPPORTED, $decision->status);
        self::assertTrue($decision->showTargetField);
        self::assertNotContains('target', $decision->advancedFields);
    }

    public function testMapsTypedLinkDefaultTextAndNoReferrerSettings(): void
    {
        $decision = $this->service()->decide(
            [
                'allowCustomText' => false,
                'defaultText' => 'Read more',
                'allowTarget' => true,
                'autoNoReferrer' => true,
            ],
            ['url'],
            false,
            [],
            'typed-link',
            [],
            ['showLabelField' => true, 'advancedFields' => true],
        );

        self::assertTrue($decision->showLabelField);
        self::assertContains('target', $decision->advancedFields);
        self::assertContains('rel', $decision->advancedFields);
    }

    public function testReportsTypedLinkCustomTextConstraintsAsLossy(): void
    {
        $decision = $this->service()->decide(
            ['customTextRequired' => true, 'customTextMaxLength' => 80],
            ['url'],
            false,
            [],
            'typed-link',
        );

        self::assertSame(MappingDecision::STATUS_PARTIAL, $decision->status);
        self::assertContains('customTextRequired', $decision->lossyAttributes);
        self::assertContains('customTextMaxLength', $decision->lossyAttributes);
    }

    public function testMapsTypedLinkCustomValuesToNativeUrlWithSupportedUrlForms(): void
    {
        $decision = $this->service()->decide(
            ['typeSettings' => ['custom' => ['enabled' => true, 'disableValidation' => true]]],
            ['custom'],
            false,
            [],
            'typed-link',
            [],
            [
                'showLabelField' => true,
                'advancedFields' => true,
                'allowRootRelativeUrls' => true,
                'allowAnchors' => true,
                'allowCustomSchemes' => true,
            ],
        );

        self::assertSame(MappingDecision::STATUS_SUPPORTED, $decision->status);
        self::assertSame(['url'], $decision->craftLinkTypes);
        self::assertSame([
            'allowRootRelativeUrls' => true,
            'allowAnchors' => true,
            'allowCustomSchemes' => true,
        ], $decision->typeSettings['url']);
    }

    public function testStaleDisabledCustomSettingsDoNotRelaxNativeUrls(): void
    {
        $decision = $this->service()->decide(
            ['typeSettings' => [
                'url' => ['enabled' => true],
                'custom' => ['enabled' => false, 'disableValidation' => true],
            ]],
            ['url'],
            false,
            [],
            'typed-link',
            [],
            [
                'allowRootRelativeUrls' => true,
                'allowAnchors' => true,
                'allowCustomSchemes' => true,
            ],
        );

        self::assertArrayNotHasKey('url', $decision->typeSettings);
    }

    public function testLeavesTypedLinkSiteAndUserTypesUnsupported(): void
    {
        $decision = $this->service()->decide(
            [],
            ['site', 'user'],
            false,
            [],
            'typed-link',
        );

        self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decision->status);
        self::assertSame([], $decision->craftLinkTypes);
        self::assertCount(2, $decision->unsupportedReasons);
    }

    public function testTypedLinkFieldWithSomeUnsupportedTypesIsPartial(): void
    {
        $decision = $this->service()->decide(
            ['enableAllLinkTypes' => true, 'typeSettings' => [
                'entry' => ['enabled' => false, 'sources' => '*'],
                'custom' => ['enabled' => false, 'disableValidation' => true],
            ]],
            ['url', 'custom', 'entry', 'user', 'site'],
            false,
            [],
            'typed-link',
            [],
            ['allowAnchors' => true],
        );

        self::assertSame(MappingDecision::STATUS_PARTIAL, $decision->status);
        self::assertSame(['url', 'entry'], $decision->craftLinkTypes);
        self::assertSame([], $decision->unsupportedReasons);
        self::assertStringContainsString('"user"', $decision->warnings[0]);
        self::assertStringContainsString('"site"', $decision->warnings[1]);
        self::assertSame(['allowAnchors' => true], $decision->typeSettings['url']);
    }

    public function testUnsupportedTypedLinkTypeDoesNotHideAnInvalidSourceRestriction(): void
    {
        $decision = $this->service()->decide(
            ['typeSettings' => ['entry' => ['enabled' => true, 'sources' => ['section:removed']]]],
            ['entry', 'user'],
            false,
            [],
            'typed-link',
            ['entry' => ['section:news']],
        );

        self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decision->status);
        self::assertStringContainsString('no longer exist', $decision->unsupportedReasons[0]);
    }

    public function testMapsALinkitFieldWithDefaultSettings(): void
    {
        $decision = $this->decideLinkit(['Email' => ['enabled' => ''], 'Url' => ['enabled' => '1', 'customLabel' => '', 'customPlaceholder' => '']]);

        self::assertSame(MappingDecision::STATUS_PARTIAL, $decision->status);
        self::assertSame(['url'], $decision->craftLinkTypes);
        self::assertFalse($decision->showLabelField);
        self::assertSame([], $decision->advancedFields);
        self::assertSame(
            ['allowRootRelativeUrls' => true, 'allowAnchors' => true, 'allowCustomSchemes' => true],
            $decision->typeSettings['url'],
        );
        self::assertCount(1, $decision->warnings);
        self::assertStringContainsString('`@web`', $decision->warnings[0]);
    }

    public function testRefusesALinkitFieldWithoutTypesThatCanMove(): void
    {
        // A new Linkit field has every type off until someone turns one on.
        $decision = $this->decideLinkit(['Url' => ['enabled' => ''], 'Entry' => ['enabled' => '', 'sources' => '*']]);
        self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decision->status);
        self::assertSame(['Linkit field has no enabled link types.'], $decision->unsupportedReasons);

        $decision = $this->decideLinkit(['User' => ['enabled' => '1'], 'Product' => ['enabled' => '1']]);
        self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decision->status);
        self::assertCount(2, $decision->unsupportedReasons);
    }

    public function testMapsAllLinkitTypesAndReportsTheOnesThatCannotMove(): void
    {
        $decision = $this->decideLinkit([
            'Email' => ['enabled' => '1'],
            'Phone' => ['enabled' => '1', 'customPlaceholder' => 'Number'],
            'Url' => ['enabled' => '1', 'allowAlias' => '', 'allowHash' => '', 'allowMailto' => '', 'allowPaths' => ''],
            'Twitter' => ['enabled' => '1'],
            'Facebook' => ['enabled' => '1'],
            'Instagram' => ['enabled' => '1'],
            'LinkedIn' => ['enabled' => '1'],
            'Entry' => ['enabled' => '1', 'customLabel' => 'Page'],
            'Category' => ['enabled' => '1', 'sources' => '*', 'customSelectionLabel' => 'Pick'],
            'Asset' => ['enabled' => '1', 'sources' => '*'],
            'User' => ['enabled' => '1', 'sources' => '*'],
        ], ['allowCustomText' => '1', 'allowTarget' => '1']);

        self::assertSame(MappingDecision::STATUS_PARTIAL, $decision->status);
        self::assertSame(['email', 'tel', 'url', 'entry', 'category', 'asset'], $decision->craftLinkTypes);
        self::assertSame([], $decision->unsupportedReasons);
        self::assertTrue($decision->showLabelField);
        self::assertSame(['target', 'rel'], $decision->advancedFields);
        self::assertArrayNotHasKey('url', $decision->typeSettings);
        self::assertSame([
            'Custom or unsupported Linkit link type "user" requires manual review.',
            'These Linkit link types become URL links, which accept any address: twitter, facebook, instagram, linkedin.',
            'Linkit customPlaceholder has no equivalent native Link field setting.',
            'Linkit customLabel has no equivalent native Link field setting.',
            'Linkit customSelectionLabel has no equivalent native Link field setting.',
        ], $decision->warnings);
    }

    public function testKeepsLinkitSourceRestrictions(): void
    {
        $available = ['entry' => ['section:news', 'section:pages']];

        $decision = $this->decideLinkit(['Entry' => ['enabled' => '1', 'sources' => ['section:news']]], [], $available);
        self::assertSame(['sources' => ['section:news']], $decision->typeSettings['entry']);
        self::assertSame(MappingDecision::STATUS_SUPPORTED, $decision->status);

        $decision = $this->decideLinkit(['Entry' => ['enabled' => '1', 'sources' => ['section:news', 'section:gone']]], [], $available);
        self::assertSame(['sources' => ['section:news']], $decision->typeSettings['entry']);
        self::assertStringContainsString('Linkit entry source restrictions were narrowed', $decision->warnings[0]);

        // Linkit shows all sources if it has no setting for them.
        $decision = $this->decideLinkit(['Entry' => ['enabled' => '1']], [], $available);
        self::assertSame(['sources' => '*'], $decision->typeSettings['entry']);

        foreach ([['section:gone'], ''] as $sources) {
            $decision = $this->decideLinkit(['Entry' => ['enabled' => '1', 'sources' => $sources], 'Url' => ['enabled' => '1']], [], $available);
            self::assertSame(MappingDecision::STATUS_UNSUPPORTED, $decision->status);
            self::assertStringContainsString('Linkit entry source restrictions no longer exist', $decision->unsupportedReasons[0]);
        }
    }

    public function testOffersALinkitDefaultTextWithoutCustomText(): void
    {
        self::assertTrue($this->decideLinkit(['Email' => ['enabled' => '1']], ['defaultText' => 'Read more'])->showLabelField);
    }

    public function testNamesWhatOlderCraftVersionsCannotStoreForLinkit(): void
    {
        $decision = $this->decideLinkit(['Url' => ['enabled' => '1', 'allowAlias' => '']], ['allowTarget' => '1'], [], [
            'advancedFields' => false,
            'targetField' => true,
            'allowRootRelativeUrls' => true,
            'allowAnchors' => true,
        ]);

        self::assertTrue($decision->showTargetField);
        self::assertSame([], $decision->advancedFields);
        self::assertSame(['allowRootRelativeUrls' => true, 'allowAnchors' => true], $decision->typeSettings['url']);
        self::assertCount(2, $decision->warnings);
        self::assertStringContainsString('Linkit automatic noreferrer', $decision->warnings[0]);
        self::assertStringContainsString('`mailto:`', $decision->warnings[1]);
    }

    public function testDoesNotMistakeATypeOfAnotherPluginForALinkitType(): void
    {
        self::assertSame('url', MappingStrategyService::linkitType('presseddigital\\linkit\\models\\Url'));
        self::assertSame('entry', MappingStrategyService::linkitType('fruitstudios\\linkit\\models\\Entry'));
        self::assertSame('acme\\models\\Url', MappingStrategyService::linkitType('acme\\models\\Url'));
    }

    private function decideLinkit(array $types, array $settings = [], array $sources = [], array $capabilities = [
        'allowRootRelativeUrls' => true,
        'allowAnchors' => true,
        'allowCustomSchemes' => true,
    ]): MappingDecision {
        $typeSettings = [];
        foreach ($types as $type => $config) {
            $typeSettings["presseddigital\\linkit\\models\\$type"] = $config;
        }
        $enabled = array_keys(array_filter($types, static fn(array $config) => !empty($config['enabled'])));

        return $this->service()->decide(
            ['types' => $typeSettings, ...$settings],
            array_map('strtolower', $enabled),
            false,
            [],
            'linkit',
            $sources,
            $capabilities,
        );
    }

    private function service(): MappingStrategyService
    {
        return new MappingStrategyService();
    }
}
