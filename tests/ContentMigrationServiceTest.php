<?php

declare(strict_types=1);

namespace luremo\linkmigrator\tests;

use craft\base\ElementInterface;
use craft\fields\Link;
use luremo\linkmigrator\models\FieldAudit;
use luremo\linkmigrator\services\ContentMigrationService;
use PHPUnit\Framework\TestCase;

final class LegacyTargetLinkFieldFixture extends Link
{
    public bool $showTargetField = true;
}

final class ContentMigrationServiceTest extends TestCase
{
    public function testHyperUrlArrayIsNotEmpty(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'isEmptyHyperValue');

        self::assertFalse($method->invoke(new ContentMigrationService(), [
            'type' => 'url',
            'linkValue' => 'https://example.test',
        ]));
    }

    public function testEmptyTypedLinkArrayIsEmpty(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'isEmptyHyperValue');

        self::assertTrue($method->invoke(new ContentMigrationService(), [
            'type' => 'url',
            'linkedUrl' => '',
            'linkedId' => null,
        ]));
    }

    public function testConvertsHyperUrlArray(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'convertHyperValue');

        $conversion = $method->invoke(new ContentMigrationService(), [
            'type' => 'url',
            'linkValue' => 'https://example.test',
        ]);

        self::assertSame('ok', $conversion['status']);
        self::assertSame([
            'type' => 'url',
            'value' => 'https://example.test',
        ], $conversion['payload']);
    }

    public function testConvertsHyper3ValuesByLinkTypeHandle(): void
    {
        $audit = new FieldAudit([
            'sourceKind' => 'hyper',
            'rawSettings' => ['linkTypes' => [
                ['type' => 'verbb\\hyper\\links\\Url', 'handle' => 'url'],
                ['type' => 'verbb\\hyper\\links\\Phone', 'handle' => 'phone'],
                ['type' => 'verbb\\hyper\\links\\Email', 'handle' => 'support-address'],
            ]],
        ]);
        $method = new \ReflectionMethod(ContentMigrationService::class, 'convertSourceValue');

        foreach ([
            'url' => ['url', 'https://example.test'],
            'phone' => ['tel', '+31612345678'],
            'support-address' => ['email', 'support@example.test'],
        ] as $handle => [$nativeType, $linkValue]) {
            $value = ['linkTypeHandle' => $handle, 'uid' => 'link-uid', 'linkValue' => $linkValue];
            $conversion = $method->invoke(new ContentMigrationService(), $audit, $value, 1);

            self::assertSame('ok', $conversion['status'], $handle);
            self::assertSame(['type' => $nativeType, 'value' => $linkValue], $conversion['payload'], $handle);
            self::assertSame([], $conversion['warnings'], $handle);
            self::assertSame($value, $conversion['backup'], $handle);
        }
    }

    public function testKeepsHyperTitleAndAriaLabel(): void
    {
        $conversion = $this->convertHyperUrlWithAttributes(new Link([
            'types' => ['url'],
            'advancedFields' => ['title', 'ariaLabel'],
        ]));

        self::assertSame([
            'type' => 'url',
            'value' => 'https://example.test',
            'title' => 'Title text',
            'ariaLabel' => 'Aria label',
        ], $conversion['payload']);
        self::assertSame([], $conversion['warnings']);
    }

    public function testWarnsWhenPreparedFieldDropsHyperAttributes(): void
    {
        $conversion = $this->convertHyperUrlWithAttributes(new Link([
            'types' => ['url'],
            'advancedFields' => ['title'],
        ]));

        self::assertSame('Title text', $conversion['payload']['title']);
        self::assertArrayNotHasKey('ariaLabel', $conversion['payload']);
        self::assertCount(1, $conversion['warnings']);
        self::assertStringContainsString('ARIA Label', $conversion['warnings'][0]);
    }

    public function testNativeValueWithoutTheHyperTitleIsNotCurrent(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'migratedTargetIsCurrent');
        $expected = ['type' => 'url', 'value' => 'https://example.test', 'title' => 'Title text'];

        foreach ([[], ['title' => 'Title text'], ['title' => 'Changed by an editor']] as $attributes) {
            $element = $this->createStub(ElementInterface::class);
            $element->method('getSerializedFieldValues')->willReturn([
                'ctaNative' => ['type' => 'url', 'value' => 'https://example.test', ...$attributes],
            ]);

            self::assertSame(
                $attributes !== [],
                $method->invoke(new ContentMigrationService(), $element, 'ctaNative', $expected),
            );
        }
    }

    public function testElementLinksKeepTheirSite(): void
    {
        $linked = $this->createStub(\craft\elements\Entry::class);
        $linked->id = 15;
        $linked->siteId = 2;

        foreach ([
            'convertHyperValue' => ['type' => 'entry', 'linkValue' => 15, 'linkSiteId' => 2, 'element' => $linked],
            'convertTypedLinkValue' => ['type' => 'entry', 'linkedId' => 15, 'linkedSiteId' => 2, 'element' => $linked],
        ] as $name => $value) {
            $conversion = (new \ReflectionMethod(ContentMigrationService::class, $name))
                ->invoke(new ContentMigrationService(), $value, 1);

            self::assertSame('{entry:15@2:url}', $conversion['payload']['value'], $name);
            self::assertSame([], $conversion['warnings'], $name);
        }
    }

    public function testDeadLinksAreCopiedWithTheirText(): void
    {
        $convert = static fn(string $method, array $value, bool $isDerivative = false) => (new \ReflectionMethod(ContentMigrationService::class, $method))
            ->invoke(new class($isDerivative) extends ContentMigrationService {
                public function __construct(private bool $derivative)
                {
                    parent::__construct();
                }

                protected function findLinkedElement(string $type, int $elementId, mixed $siteId): ?\craft\base\ElementInterface
                {
                    return null;
                }

                protected function isDerivative(int $elementId): bool
                {
                    return $this->derivative;
                }
            }, $value, 1);

        $hyper = $convert('convertHyperValue', ['type' => 'entry', 'linkValue' => 15, 'linkSiteId' => 2, 'linkText' => 'Read']);
        self::assertSame('ok', $hyper['status']);
        self::assertTrue($hyper['isDead']);
        self::assertSame([], $hyper['warnings']);
        self::assertSame(['type' => 'entry', 'value' => '{entry:15@2:url}', 'label' => 'Read'], $hyper['payload']);

        $typed = $convert('convertTypedLinkValue', ['type' => 'asset', 'linkedId' => 15, 'payload' => ['customText' => 'Read']]);
        self::assertTrue($typed['isDead']);
        self::assertSame(['type' => 'asset', 'value' => '{asset:15@1:url}', 'label' => 'Read'], $typed['payload']);

        // These can still work in Hyper, or do not say what they point to.
        self::assertSame('unsupported', $convert('convertHyperValue', ['type' => 'entry', 'linkValue' => 15], true)['status']);
        self::assertSame('unsupported', $convert('convertHyperValue', ['type' => 'entry', 'linkValue' => 'x'])['status']);
    }

    public function testNativeLinkToTheElementInAnotherSiteIsNotCurrent(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'migratedTargetIsCurrent');

        foreach (['{entry:15@1:url}' => false, '{entry:15@2:url}' => true, '{entry:16@2:url}' => false] as $stored => $isCurrent) {
            $element = $this->createStub(ElementInterface::class);
            $element->method('getSerializedFieldValues')->willReturn(['ctaNative' => ['type' => 'entry', 'value' => $stored]]);

            self::assertSame($isCurrent, $method->invoke(new ContentMigrationService(), $element, 'ctaNative', [
                'type' => 'entry',
                'value' => '{entry:15@2:url}',
            ]), $stored);
        }
    }

    public function testNamesTheHyper3HandleTheFieldNoLongerKnows(): void
    {
        $conversion = (new \ReflectionMethod(ContentMigrationService::class, 'convertHyperValue'))->invoke(
            new ContentMigrationService(),
            ['linkTypeHandle' => 'removed-type', 'linkValue' => 'plain text'],
        );

        self::assertSame('unsupported', $conversion['status']);
        self::assertSame(['Unsupported Hyper link type for content migration: removed-type'], $conversion['warnings']);
    }

    public function testHyper3LinkWithoutValueIsEmpty(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'isEmptyHyperValue');

        self::assertTrue($method->invoke(new ContentMigrationService(), [
            'linkTypeHandle' => 'url',
            'uid' => 'link-uid',
            'newWindow' => false,
        ]));
        self::assertFalse($method->invoke(new ContentMigrationService(), [
            'linkTypeHandle' => 'entry',
            'linkValue' => [3],
        ]));
    }

    public function testValidatesUrlValuesAgainstPreparedFieldSettings(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'validateTargetPayload');
        $service = new ContentMigrationService();
        $conversion = static fn(string $value): array => [
            'status' => 'ok',
            'payload' => ['type' => 'url', 'value' => $value],
            'warnings' => [],
            'backup' => ['linkedUrl' => $value],
        ];

        $strictField = new Link(['types' => ['url']]);
        foreach (['/pricing', '#pricing', 'webcal:pricing'] as $value) {
            self::assertSame(
                'unsupported',
                $method->invoke($service, $conversion($value), $strictField, 'typed-link')['status'],
                $value,
            );
        }

        $relaxedField = new Link([
            'types' => ['url'],
            'typeSettings' => ['url' => [
                'allowRootRelativeUrls' => true,
                'allowAnchors' => true,
                'allowCustomSchemes' => true,
            ]],
        ]);
        foreach (['/pricing', '#pricing', 'webcal:pricing'] as $value) {
            self::assertSame(
                'ok',
                $method->invoke($service, $conversion($value), $relaxedField, 'typed-link')['status'],
                $value,
            );
        }
    }

    public function testWarnsWhenPreparedFieldDropsTypedLinkAttributes(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'validateTargetPayload');
        $conversion = $method->invoke(new ContentMigrationService(), [
            'status' => 'ok',
            'payload' => [
                'type' => 'url',
                'value' => 'https://example.test',
                'label' => 'Example',
                'target' => '_blank',
                'urlSuffix' => '?from=typed',
                'title' => 'Example title',
                'ariaLabel' => 'Example aria label',
            ],
            'warnings' => [],
            'backup' => ['source' => 'complete'],
        ], new Link(['types' => ['url']]), 'typed-link');

        self::assertSame('ok', $conversion['status']);
        self::assertSame([
            'type' => 'url',
            'value' => 'https://example.test',
        ], $conversion['payload']);
        self::assertCount(5, $conversion['warnings']);
        self::assertSame(['source' => 'complete'], $conversion['backup']);
    }

    public function testNormalizesTypedLinkQuerySuffixWithoutDiscardingLink(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'validateTargetPayload');
        $conversion = $method->invoke(new ContentMigrationService(), [
            'status' => 'ok',
            'payload' => [
                'type' => 'url',
                'value' => 'https://example.test',
                'urlSuffix' => 'from=typed',
            ],
            'warnings' => [],
            'backup' => ['customQuery' => 'from=typed'],
        ], new Link([
            'types' => ['url'],
            'advancedFields' => ['urlSuffix'],
        ]), 'typed-link');

        self::assertSame('ok', $conversion['status']);
        self::assertSame('?from=typed', $conversion['payload']['urlSuffix']);
        self::assertSame([], $conversion['warnings']);
    }

    public function testNormalizesCraftLinkStorageToHyperValues(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'normalizeNativePayload');
        $service = new ContentMigrationService();

        self::assertSame(['type' => 'email', 'value' => 'hello@example.test'], $method->invoke($service, [
            'type' => 'email',
            'value' => ' mailto:hello@example.test ',
        ]));
        self::assertSame(['type' => 'tel', 'value' => '+31 20 123 4567'], $method->invoke($service, [
            'type' => 'tel',
            'value' => ' tel:+31 20 123 4567 ',
        ]));
        self::assertSame(['type' => 'entry', 'value' => 15], $method->invoke($service, [
            'type' => 'entry',
            'value' => '{entry:15@1:url}',
        ]));
    }

    public function testConvertsTypedLinkScalarAndRelationalPayloads(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'convertTypedLinkValue');
        $service = new ContentMigrationService();

        $url = $method->invoke($service, [
            'type' => 'url',
            'linkedUrl' => 'https://example.test/pricing',
            'payload' => json_encode([
                'customText' => 'Pricing',
                'target' => '_blank',
                'ariaLabel' => 'Open pricing',
                'customQuery' => '?ref=nav',
            ], JSON_THROW_ON_ERROR),
        ], 1);
        self::assertSame('ok', $url['status']);
        self::assertSame([
            'type' => 'url',
            'value' => 'https://example.test/pricing',
            'label' => 'Pricing',
            'target' => '_blank',
            'urlSuffix' => '?ref=nav',
            'ariaLabel' => 'Open pricing',
        ], $url['payload']);

        $entry = $method->invoke($service, [
            'type' => 'entry',
            'linkedId' => 0,
            'linkedSiteId' => 2,
            'payload' => ['customText' => 'Read more'],
        ], 1);
        self::assertSame('unsupported', $entry['status']);
        self::assertStringContainsString('Linked element is missing', $entry['warnings'][0]);
    }

    public function testConvertsTypedLinkCustomUrlValuesWhenNativeUrlCanRepresentThem(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'convertTypedLinkValue');

        $conversion = $method->invoke(new ContentMigrationService(), [
            'type' => 'custom',
            'linkedUrl' => 'https://example.test/custom',
        ]);

        self::assertSame('ok', $conversion['status']);
        self::assertSame(['type' => 'url', 'value' => 'https://example.test/custom'], $conversion['payload']);
        self::assertSame([
            'type' => 'custom',
            'linkedUrl' => 'https://example.test/custom',
        ], $conversion['backup']);
    }

    public function testNormalizesTypedLinkCustomUrlsUsingPreparedFieldRules(): void
    {
        $service = new ContentMigrationService();
        $convert = new \ReflectionMethod(ContentMigrationService::class, 'convertTypedLinkValue');
        $validate = new \ReflectionMethod(ContentMigrationService::class, 'validateTargetPayload');

        $conversion = $convert->invoke($service, [
            'type' => 'custom',
            'linkedUrl' => 'example.com',
        ]);
        self::assertSame('ok', $conversion['status']);

        $conversion = $validate->invoke($service, $conversion, new Link(['types' => ['url']]), 'typed-link');
        self::assertSame('ok', $conversion['status']);
        self::assertSame('https://example.com', $conversion['payload']['value']);
        self::assertSame('https://example.com', $conversion['summary']['value']);
    }

    public function testAppliesTypedLinkDefaultTextInsteadOfDisabledCustomText(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'convertSourceValue');
        $field = new FieldAudit([
            'sourceKind' => 'typed-link',
            'rawSettings' => [
                'allowCustomText' => false,
                'defaultText' => 'Read more',
            ],
        ]);

        $conversion = $method->invoke(new ContentMigrationService(), $field, [
            'type' => 'url',
            'linkedUrl' => 'https://example.test',
            'payload' => ['customText' => 'Stale custom text'],
        ], 1);

        self::assertSame('Read more', $conversion['payload']['label']);
        self::assertSame('Read more', $conversion['summary']['label']);
    }

    public function testKeepsTargetOnLegacyCraftLinkFields(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'validateTargetPayload');
        $conversion = $method->invoke(new ContentMigrationService(), [
            'status' => 'ok',
            'payload' => [
                'type' => 'url',
                'value' => 'https://example.test',
                'target' => '_blank',
            ],
            'warnings' => [],
            'backup' => [],
        ], new LegacyTargetLinkFieldFixture(['types' => ['url']]), 'typed-link');

        self::assertSame('_blank', $conversion['payload']['target']);
        self::assertSame([], $conversion['warnings']);
    }

    public function testAddsNoReferrerRelForBlankTypedLinks(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'convertSourceValue');
        $field = new FieldAudit([
            'sourceKind' => 'typed-link',
            'rawSettings' => ['autoNoReferrer' => true],
        ]);

        $conversion = $method->invoke(new ContentMigrationService(), $field, [
            'type' => 'url',
            'linkedUrl' => 'https://example.test',
            'payload' => ['target' => '_blank'],
        ], 1);

        self::assertSame('noopener noreferrer', $conversion['payload']['rel']);
    }

    public function testTreatsHydratedTypedLinkEmptyValueAsEmpty(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'isEmptyHyperValue');
        $empty = new class {
            public function isEditorEmpty(): bool
            {
                return true;
            }
        };

        self::assertTrue($method->invoke(new ContentMigrationService(), $empty));
    }

    private function convertHyperUrlWithAttributes(Link $targetField): array
    {
        $service = new ContentMigrationService();
        $conversion = (new \ReflectionMethod($service, 'convertHyperValue'))->invoke($service, [
            'type' => 'verbb\\hyper\\links\\Url',
            'linkValue' => 'https://example.test',
            'linkTitle' => 'Title text',
            'ariaLabel' => 'Aria label',
        ]);

        return (new \ReflectionMethod($service, 'validateTargetPayload'))->invoke($service, $conversion, $targetField, 'hyper');
    }
}
