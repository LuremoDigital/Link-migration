<?php

declare(strict_types=1);

namespace luremo\linkmigrator\tests;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\events\ElementEvent;
use craft\events\RevisionEvent;
use craft\fields\Checkboxes;
use craft\fields\Date;
use craft\fields\Dropdown;
use craft\fields\Lightswitch;
use craft\fields\Link;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\fields\Range;
use craft\i18n\Locale;
use craft\services\Elements;
use craft\services\Revisions;
use luremo\linkmigrator\models\FieldAudit;
use luremo\linkmigrator\services\ContentMigrationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use yii\base\Event;
use yii\base\ModelEvent;
use yii\db\BaseActiveRecord;

final class LegacyTargetLinkFieldFixture extends Link
{
    public bool $showTargetField = true;
}

final class TypedLinkFieldFixture
{
    public bool $required = false;

    public function __construct(public string $handle)
    {
    }
}

final class TypedLinkFixture extends \yii\base\Model
{
    public ?int $linkedId = null;
    public ?int $linkedSiteId = null;
    public ?string $customText = null;
    private object $field;

    public function getSiteId(): int
    {
        return 2;
    }

    public function getField(): object
    {
        return $this->field;
    }

    public function setField(object $field): void
    {
        $this->field = $field;
    }

    public function getLinkType(): object
    {
        return (object)['name' => 'entry'];
    }
}

final class ProductLinkTypeFixture extends \craft\fields\linktypes\BaseElementLinkType
{
    public static function id(): string
    {
        return 'product';
    }

    protected static function elementType(): string
    {
        return \craft\elements\Entry::class;
    }
}

final class TypedSiteLinkFixture extends \yii\base\Model
{
    public ?int $linkedSiteId = null;
    public ?string $customText = null;

    public function isEmpty(): bool
    {
        return empty($this->linkedSiteId);
    }

    public function getLinkType(): object
    {
        return (object)['name' => 'site'];
    }
}

final class ContentMigrationServiceTest extends TestCase
{
    private mixed $previousApp;
    private ?array $previousLinkTypes = null;

    protected function setUp(): void
    {
        $this->previousApp = Craft::$app;
        // Craft asks for the plugin of each link type class when a Link field reads a value.
        Craft::$app = new class {
            public string $language = 'en';

            public function getPlugins(): self
            {
                return $this;
            }

            public function getI18n(): self
            {
                return $this;
            }

            public function translate(string $category, string $message): string
            {
                return $message;
            }

            public function getPluginHandleByClass(): ?string
            {
                return null;
            }
        };
    }

    protected function tearDown(): void
    {
        Craft::$app = $this->previousApp;
        if ($this->previousLinkTypes !== null) {
            (new \ReflectionProperty(Link::class, '_types'))->setValue(null, $this->previousLinkTypes);
        }
    }

    /**
     * @param array<string, class-string|null> $types Link types to add, or with `null` to remove
     */
    private function changeLinkTypes(array $types): void
    {
        (new Link())->getLinkTypes();
        // Commerce itself is not installed for the tests.
        class_exists('craft\\commerce\\linktypes\\Product') || class_alias(ProductLinkTypeFixture::class, 'craft\\commerce\\linktypes\\Product');
        $registered = new \ReflectionProperty(Link::class, '_types');
        $this->previousLinkTypes ??= $registered->getValue();
        $registered->setValue(null, array_filter([...$registered->getValue(), ...$types]));
    }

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

    public function testHyper3LinkWithoutAChoiceFollowsTheNewWindowDefaultOfItsField(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'convertSourceValue');
        $link = ['linkTypeHandle' => 'url', 'linkValue' => 'https://example.test'];
        $hyper3 = ['linkTypeConfig' => 'custom', 'newWindow' => true, 'defaultNewWindow' => true];

        foreach ([
            'default on' => ['_blank', $hyper3, $link],
            'default off' => [null, ['defaultNewWindow' => false] + $hyper3, $link],
            'field without the setting' => [null, ['newWindow' => false] + $hyper3, $link],
            'turned off in the link' => [null, $hyper3, $link + ['newWindow' => false]],
            'Hyper 2 ignores the default' => [null, array_diff_key($hyper3, ['linkTypeConfig' => true]), ['type' => 'url'] + $link],
        ] as $name => [$target, $settings, $value]) {
            $audit = new FieldAudit(['sourceKind' => 'hyper', 'rawSettings' => $settings]);
            $conversion = $method->invoke(new ContentMigrationService(), $audit, $value, 1);

            self::assertSame($target, $conversion['payload']['target'] ?? null, $name);
        }
    }

    public function testKeepsHyperTitleAndAriaLabel(): void
    {
        $this->requireAdvancedFields();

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
        $this->requireAdvancedFields();

        $conversion = $this->convertHyperUrlWithAttributes(new Link([
            'types' => ['url'],
            'advancedFields' => ['title'],
        ]));

        self::assertSame('Title text', $conversion['payload']['title']);
        self::assertArrayNotHasKey('ariaLabel', $conversion['payload']);
        self::assertCount(1, $conversion['warnings']);
        self::assertStringContainsString('ARIA Label', $conversion['warnings'][0]);
    }

    public function testWarnsWhenPreparedFieldDropsOrdinaryHyperSettings(): void
    {
        $this->requireAdvancedFields();

        $service = new ContentMigrationService();
        $conversion = (new \ReflectionMethod($service, 'convertHyperValue'))->invoke($service, [
            'type' => 'url',
            'linkValue' => 'https://example.test',
            'linkText' => 'Go',
            'newWindow' => true,
            'urlSuffix' => '?a=1',
            'classes' => 'md:flex',
        ], 1);
        $validate = new \ReflectionMethod($service, 'validateTargetPayload');

        $result = $validate->invoke($service, $conversion, $this->nativeField(['showLabelField' => false, 'advancedFields' => []]), 'hyper');
        $warnings = implode("\n", $result['warnings']);
        foreach (['Hyper text', 'Hyper Target', 'Hyper URL Suffix', 'class'] as $lost) {
            self::assertStringContainsString($lost, $warnings);
        }
        self::assertSame(['type' => 'url', 'value' => 'https://example.test'], $result['payload']);

        $result = $validate->invoke($service, ['payload' => array_diff_key($conversion['payload'], ['class' => true])] + $conversion, $this->nativeField(), 'hyper');
        self::assertSame([], $result['warnings']);
        self::assertSame('Go', $result['payload']['label']);
    }

    public function testReportsHyperCustomAttributesWithoutANativePlace(): void
    {
        $conversion = $this->convertHyperUrlWithCustomAttributes([
            ['attribute' => 'data-track', 'value' => 'cta'],
            ['attribute' => 'hreflang', 'value' => 'nl'],
        ]);

        self::assertSame('ok', $conversion['status']);
        self::assertSame(['type' => 'url', 'value' => 'https://example.test'], $conversion['payload']);
        self::assertCount(1, $conversion['warnings']);
        self::assertStringContainsString('data-track, hreflang', $conversion['warnings'][0]);
        // The guide reads this phrase as a problem that a field setting can solve.
        self::assertStringNotContainsString('native Link field', $conversion['warnings'][0]);
    }

    public function testEmptyHyperCustomAttributesDoNotWarn(): void
    {
        foreach ([null, '', [], [['attribute' => '', 'value' => '']], [['attribute' => ' ', 'value' => null]]] as $rows) {
            self::assertSame([], $this->convertHyperUrlWithCustomAttributes($rows)['warnings']);
        }
    }

    public function testMapsHyperCustomAttributesWithANativePlace(): void
    {
        $this->requireAdvancedFields();

        $conversion = $this->convertHyperUrlWithCustomAttributes([
            ['attribute' => 'ID', 'value' => 'cta'],
            ['attribute' => 'rel', 'value' => 'nofollow  sponsored'],
            ['attribute' => 'class', 'value' => 'button wide'],
            ['attribute' => 'title', 'value' => 'Custom title'],
            ['attribute' => 'aria-label', 'value' => 'Custom label'],
            ['attribute' => 'target', 'value' => '_blank'],
            ['attribute' => 'download', 'value' => 'prices.pdf'],
        ], ['classes' => 'button', 'linkTitle' => 'Hyper title']);

        // As in Hyper, a custom attribute replaces the link's own value, but adds to its classes.
        self::assertEquals([
            'type' => 'url',
            'value' => 'https://example.test',
            'title' => 'Custom title',
            'class' => 'button wide',
            'id' => 'cta',
            'rel' => 'nofollow sponsored',
            'ariaLabel' => 'Custom label',
            'target' => '_blank',
            'download' => true,
            'filename' => 'prices.pdf',
        ], $conversion['payload']);
        self::assertSame([], $conversion['warnings']);
    }

    public function testMapsAHyperDownloadAttributeWithoutAFilename(): void
    {
        $this->requireAdvancedFields();

        $conversion = $this->convertHyperUrlWithCustomAttributes([['attribute' => 'download', 'value' => '']]);

        self::assertTrue($conversion['payload']['download']);
        self::assertArrayNotHasKey('filename', $conversion['payload']);
        self::assertSame([], $conversion['warnings']);
    }

    public function testReportsHyperCustomAttributesThatCraftWouldChange(): void
    {
        $this->requireAdvancedFields();

        // Craft turns `md:flex` into `md-flex`, ignores an empty value, and its target is a switch for `_blank`.
        $conversion = $this->convertHyperUrlWithCustomAttributes([
            ['attribute' => 'class', 'value' => 'md:flex'],
            ['attribute' => 'title', 'value' => ''],
            ['attribute' => 'target', 'value' => 'preview'],
        ], ['classes' => 'button', 'linkTitle' => 'Hyper title']);

        self::assertSame([
            'type' => 'url',
            'value' => 'https://example.test',
            'title' => 'Hyper title',
            'class' => 'button',
        ], $conversion['payload']);
        self::assertCount(1, $conversion['warnings']);
        self::assertStringContainsString('class, title, target', $conversion['warnings'][0]);
    }

    public function testNamesTheAdvancedFieldThatAHyperCustomAttributeNeeds(): void
    {
        $this->requireAdvancedFields();

        $conversion = $this->convertHyperUrlWithCustomAttributes(
            [['attribute' => 'download', 'value' => 'prices.pdf'], ['attribute' => 'rel', 'value' => 'nofollow']],
            [],
            ['rel'],
        );

        self::assertSame(['type' => 'url', 'value' => 'https://example.test', 'rel' => 'nofollow'], $conversion['payload']);
        self::assertCount(1, $conversion['warnings']);
        self::assertStringContainsString('Enable Download under Advanced Fields of the native field', $conversion['warnings'][0]);
        self::assertStringContainsString('native Link field', $conversion['warnings'][0]);
    }

    public function testNativeValueWithoutTheHyperCustomAttributesIsNotCurrent(): void
    {
        $this->requireAdvancedFields();

        $method = new \ReflectionMethod(ContentMigrationService::class, 'migratedTargetIsCurrent');
        $conversion = $this->convertHyperUrlWithCustomAttributes(
            [['attribute' => 'class', 'value' => 'wide'], ['attribute' => 'id', 'value' => 'cta']],
            ['classes' => 'button'],
        );

        foreach ([
            [false, []],
            [false, ['class' => 'button', 'id' => 'cta']],
            [true, ['class' => 'button wide', 'id' => 'cta']],
        ] as [$isCurrent, $stored]) {
            $element = $this->createStub(ElementInterface::class);
            $element->method('getSerializedFieldValues')->willReturn([
                'ctaNative' => ['type' => 'url', 'value' => 'https://example.test', ...$stored],
            ]);

            self::assertSame($isCurrent, $method->invoke(
                new ContentMigrationService(),
                $element,
                $this->nativeField(),
                $conversion['payload'],
            ));
        }
    }

    public function testNativeValueIsOnlyCurrentWhenEveryAttributeMatches(): void
    {
        $this->requireAdvancedFields();

        $method = new \ReflectionMethod(ContentMigrationService::class, 'migratedTargetIsCurrent');
        $link = ['type' => 'url', 'value' => 'https://example.test'];
        $expected = $link + ['label' => 'New text', 'target' => '_blank', 'title' => 'Title text', 'urlSuffix' => 'a=1'];
        $stored = ['urlSuffix' => '?a=1'] + $expected;

        foreach ([
            'same' => [true, $stored],
            'other text' => [false, ['label' => 'Old text'] + $stored],
            'other title' => [false, ['title' => 'Old title'] + $stored],
            'no new tab yet' => [false, array_diff_key($stored, ['target' => true])],
            'attribute that the source no longer has' => [false, $stored + ['class' => 'button']],
        ] as $name => [$isCurrent, $value]) {
            self::assertSame($isCurrent, $method->invoke(
                new ContentMigrationService(),
                $this->elementWithNativeValue($value),
                $this->nativeField(),
                $expected,
            ), $name);
        }

        // The field does not store a title, so its absence is not a difference.
        self::assertTrue($method->invoke(
            new ContentMigrationService(),
            $this->elementWithNativeValue($link),
            $this->nativeField(['advancedFields' => []]),
            $link + ['title' => 'Title text'],
        ));
    }

    #[DataProvider('clearedLinks')]
    public function testFindsLinksThatWereClearedAfterTheCopy(bool $isCleared, ?array $native, ?array $copied, string $sourceKind = 'hyper', bool $isRevision = false, bool $isStored = true): void
    {
        $service = new class($copied, $isStored) extends ContentMigrationService {
            public function __construct(private readonly ?array $copied, private readonly bool $isStored)
            {
                parent::__construct();
            }

            protected function lastCopiedValue(ElementInterface $element, FieldAudit $fieldAudit): ?array
            {
                return $this->copied;
            }

            protected function hasStoredSourceValue(ElementInterface $element, FieldAudit $fieldAudit): bool
            {
                return $this->isStored;
            }
        };

        self::assertSame($isCleared, (new \ReflectionMethod(ContentMigrationService::class, 'isClearedAfterCopy'))->invoke(
            $service,
            $this->elementWithNativeValue($native, $isRevision),
            new FieldAudit(['sourceKind' => $sourceKind]),
            $this->nativeField(),
        ));
    }

    public static function clearedLinks(): array
    {
        $native = ['type' => 'url', 'value' => 'https://example.test', 'label' => 'Go'];
        $hyper = ['type' => 'url', 'linkValue' => 'https://example.test', 'linkText' => 'Go'];
        $typed = ['type' => 'url', 'linkedUrl' => 'https://example.test', 'payload' => ['customText' => 'Go']];

        return [
            'the copy is still there' => [true, $native, $hyper],
            'the native field is empty' => [false, null, $hyper],
            'never copied' => [false, $native, null],
            'the native link was changed by hand' => [false, ['label' => 'By hand'] + $native, $hyper],
            'in a revision' => [true, $native, $hyper, 'hyper', true],
            'an earlier version put a plus in it' => [true, ['value' => 'https://example.test/a+b'] + $native, ['linkValue' => 'https://example.test/a b'] + $hyper],
            'Linkit already escaped spaces, so the plus was entered by hand' => [
                false, ['type' => 'url', 'value' => 'https://example.test/a+b'],
                ['type' => 'presseddigital\\linkit\\models\\Url', 'value' => 'https://example.test/a b'], 'linkit',
            ],
            'copied with a space in it' => [true, ['value' => 'https://example.test/a%20b'] + $native, ['linkValue' => 'https://example.test/a b'] + $hyper],
            'Craft dropped the source value' => [false, $native, $hyper, 'hyper', false, false],
            'Typed Link' => [true, $native, $typed, 'typed-link', false, false],
            'Typed Link in a revision' => [false, $native, $typed, 'typed-link', true],
        ];
    }

    #[DataProvider('changeMarks')]
    public function testOnlyKeepsTheChangeMarkInDraftsThatChangedTheLink(int $marks, bool $isDerivative, array $modifiedFields): void
    {
        $db = new \craft\db\Connection(['dsn' => 'sqlite::memory:']);
        $db->createCommand('CREATE TABLE changedfields (elementId INTEGER, siteId INTEGER, fieldId INTEGER)')->execute();
        // Marks of another field, element and site.
        $db->createCommand('INSERT INTO changedfields VALUES (5, 1, 8), (6, 1, 7), (5, 2, 7)')->execute();
        Craft::$app = new class($db) extends \yii\base\Component {
            public function __construct(private readonly \craft\db\Connection $db)
            {
                parent::__construct();
            }

            public function getDb(): \craft\db\Connection
            {
                return $this->db;
            }

            public function getElements(): self
            {
                return $this;
            }

            public function getRevisions(): self
            {
                return $this;
            }

            public function saveElement(ElementInterface $element): bool
            {
                TestCase::assertFalse($element->resaving, 'Craft would save the source value again.');
                $this->db->createCommand('INSERT INTO changedfields VALUES (5, 1, 7)')->execute();

                return true;
            }
        };
        $element = $this->createMock(\craft\elements\Entry::class);
        $element->id = 5;
        $element->siteId = 1;
        $element->method('getIsDerivative')->willReturn($isDerivative);
        $element->method('getModifiedFields')->willReturn($modifiedFields);

        $method = new \ReflectionMethod(ContentMigrationService::class, 'saveNativeLink');
        self::assertTrue($method->invoke(new ContentMigrationService(), $element, 'cta', new Link(['id' => 7, 'handle' => 'ctaNative']), null));
        self::assertSame(3 + $marks, (int)$db->createCommand('SELECT COUNT(*) FROM changedfields')->queryScalar());
    }

    public static function changeMarks(): array
    {
        return [
            'draft with another change' => [0, true, ['title']],
            'draft with a changed source link' => [1, true, ['cta']],
            'draft with a changed native link' => [1, true, ['ctaNative']],
            'entry' => [1, false, []],
        ];
    }

    private function nativeField(array $config = []): Link
    {
        return $this->linkField($config + [
            'handle' => 'ctaNative',
            'types' => ['url', 'entry'],
            'showLabelField' => true,
            'advancedFields' => ['target', 'urlSuffix', 'title', 'class', 'id', 'rel', 'ariaLabel', 'download'],
        ]);
    }

    /**
     * Leaves the advanced fields out on Craft 5.5, for tests that do not depend on them.
     */
    private function linkField(array $config): Link
    {
        return new Link(property_exists(Link::class, 'advancedFields') ? $config : array_diff_key($config, ['advancedFields' => true]));
    }

    private function requireAdvancedFields(): void
    {
        if (!property_exists(Link::class, 'advancedFields')) {
            self::markTestSkipped('Craft links have a URL suffix, title, class, ID, rel and ARIA label since 5.6.');
        }
    }

    private function elementWithNativeValue(?array $value, bool $isRevision = false): ElementInterface
    {
        $element = $this->createStub(\craft\elements\Entry::class);
        $element->method('getSerializedFieldValues')->willReturn(['ctaNative' => $value]);
        $element->method('getIsRevision')->willReturn($isRevision);
        $element->siteId = 1;
        return $element;
    }

    public function testElementLinksKeepTheirSite(): void
    {
        $linked = $this->createStub(\craft\elements\Entry::class);
        // A link to a draft, which a native link cannot follow to the published element.
        $linked->id = 99;
        $linked->method('getCanonicalId')->willReturn(15);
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

    public function testLostAttributesOnlyPassInRevisions(): void
    {
        $service = new ContentMigrationService();
        $allow = new \ReflectionMethod($service, 'allowAttributeLossInRevision');
        $conversion = [
            'warnings' => ['Craft links cannot hold data-track.', 'Another problem.'],
            'lostAttributes' => ['data-track'],
            'lostAttributesWarning' => 'Craft links cannot hold data-track.',
        ];
        $element = function(bool $isRevision): ElementInterface {
            $element = $this->createStub(ElementInterface::class);
            $element->method('getIsRevision')->willReturn($isRevision);
            return $element;
        };
        $nestedIn = function(ElementInterface $owner): ElementInterface {
            $nested = $this->createStub(\craft\base\NestedElementInterface::class);
            $nested->method('getOwner')->willReturn($owner);
            return $nested;
        };

        foreach ([$element(false), $nestedIn($element(false))] as $current) {
            self::assertSame($conversion, $allow->invoke($service, $conversion, $current));
        }
        foreach ([$element(true), $nestedIn($element(true))] as $revision) {
            $allowed = $allow->invoke($service, $conversion, $revision);
            self::assertSame(['Another problem.'], $allowed['warnings']);
            self::assertSame(['data-track'], $allowed['lostInRevision']);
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

    public function testConvertsProductLinksWhenCommerceHasTheType(): void
    {
        $service = new class extends ContentMigrationService {
            protected function findLinkedElement(string $type, int $elementId, mixed $siteId): ?ElementInterface
            {
                return null;
            }

            protected function isDerivative(int $elementId): bool
            {
                return false;
            }
        };
        $convert = static fn(string $method, array $value): array => (new \ReflectionMethod(ContentMigrationService::class, $method))->invoke($service, $value, 1);
        $product = $this->createStub(\craft\elements\Entry::class);
        $product->method('getCanonicalId')->willReturn(15);
        $product->siteId = 2;

        foreach ([
            'convertHyperValue' => ['type' => 'verbb\\hyper\\links\\Product', 'linkValue' => [15], 'linkSiteId' => 2, 'linkText' => 'Buy'],
            'convertTypedLinkValue' => ['type' => 'craftCommerce-product', 'linkedId' => 15, 'linkedSiteId' => 2, 'customText' => 'Buy'],
        ] as $method => $link) {
            // Without the type, nothing is copied, or only the address with a warning.
            $this->changeLinkTypes(['product' => null]);
            self::assertSame('unsupported', $convert($method, $link)['status'], $method);

            $this->changeLinkTypes(['product' => ProductLinkTypeFixture::class]);
            foreach ([false, true] as $isDead) {
                $conversion = $convert($method, $link + ($isDead ? [] : ['element' => $product]));
                self::assertSame('ok', $conversion['status'], $method);
                self::assertSame($isDead, $conversion['isDead'], $method);
                self::assertSame([], $conversion['warnings'], $method);
                self::assertSame(['type' => 'product', 'value' => '{product:15@2:url}', 'label' => 'Buy'], $conversion['payload'], $method);
            }
        }

        // A Linkit link points to the site of its own entry.
        $linkit = (new \ReflectionMethod(ContentMigrationService::class, 'convertLinkitValue'))
            ->invoke($service, ['type' => 'presseddigital\\linkit\\models\\Product', 'value' => '15', 'customText' => 'Buy'], 2, false);
        self::assertSame($conversion['payload'], $linkit['payload']);

        $isCurrent = new \ReflectionMethod(ContentMigrationService::class, 'migratedTargetIsCurrent');
        $field = new Link(['handle' => 'ctaNative', 'types' => ['product'], 'showLabelField' => true]);
        foreach (['{product:15@2:url}' => true, '{product:15@1:url}' => false, '{product:16@2:url}' => false] as $stored => $expected) {
            $element = $this->elementWithNativeValue(['type' => 'product', 'value' => $stored, 'label' => 'Buy']);
            self::assertSame($expected, $isCurrent->invoke($service, $element, $field, $conversion['payload']), $stored);
        }
    }

    public function testThirdPartyProductIsNotACommerceProduct(): void
    {
        $this->changeLinkTypes(['product' => ProductLinkTypeFixture::class]);
        $product = $this->createStub(\craft\elements\Entry::class);
        $product->method('getCanonicalId')->willReturn(42);
        $product->siteId = 1;
        $method = new \ReflectionMethod(ContentMigrationService::class, 'convertHyperValue');
        $types = [['handle' => 'product', 'type' => 'acme\\links\\Product']];
        foreach ([['type' => 'acme\\links\\Product'], ['linkTypeHandle' => 'product']] as $link) {
            $result = $method->invoke(new ContentMigrationService(), $link + ['linkValue' => 42, 'element' => $product], 1, $types);
            self::assertSame('unsupported', $result['status']);
        }
    }

    public function testHyperProductLinkBecomesAUrlWithAWarningWithoutTheType(): void
    {
        $this->changeLinkTypes(['product' => null]);
        $product = $this->createStub(\craft\elements\Entry::class);
        $product->method('getUrl')->willReturn('https://example.test/products/mug');

        $conversion = (new \ReflectionMethod(ContentMigrationService::class, 'convertHyperValue'))
            ->invoke(new ContentMigrationService(), ['type' => 'product', 'linkValue' => 15, 'element' => $product], 1);

        self::assertSame(['type' => 'url', 'value' => 'https://example.test/products/mug'], $conversion['payload']);
        self::assertSame(['Hyper product links were migrated as native URL links.'], $conversion['warnings']);
    }

    public function testNativeLinkToTheElementInAnotherSiteIsNotCurrent(): void
    {
        $method = new \ReflectionMethod(ContentMigrationService::class, 'migratedTargetIsCurrent');

        foreach (['{entry:15@1:url}' => false, '{entry:15@2:url}' => true, '{entry:16@2:url}' => false] as $stored => $isCurrent) {
            $element = $this->createStub(ElementInterface::class);
            $element->method('getSerializedFieldValues')->willReturn(['ctaNative' => ['type' => 'entry', 'value' => $stored]]);

            self::assertSame($isCurrent, $method->invoke(new ContentMigrationService(), $element, $this->nativeField(), [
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

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function textsWithoutDestination(): array
    {
        return [
            'Hyper 3 passive link' => ['hyper', ['linkTypeHandle' => 'passive', 'uid' => 'link-uid', 'linkText' => 'Hello']],
            'Hyper 3 URL link' => ['hyper', ['linkTypeHandle' => 'url', 'newWindow' => false, 'linkText' => 'Hello']],
            'Hyper 2 URL link' => ['hyper', ['type' => 'verbb\\hyper\\links\\Url', 'handle' => 'default-url', 'linkText' => 'Hello']],
            'Hyper entry link' => ['hyper', ['linkTypeHandle' => 'entry', 'linkSiteId' => 1, 'linkValue' => [], 'linkText' => 'Hello']],
            'Hyper 2 cleared entry link' => ['hyper', ['type' => 'verbb\\hyper\\links\\Entry', 'linkValue' => [null], 'linkText' => 'Hello']],
            'Hyper link with a blank value' => ['hyper', ['linkTypeHandle' => 'url', 'linkValue' => ' ', 'linkText' => 'Hello']],
            'Typed Link URL' => ['typed-link', ['type' => 'url', 'linkedUrl' => '', 'linkedId' => null, 'payload' => '{"customText":"Hello"}']],
            'Typed Link entry' => ['typed-link', ['type' => 'entry', 'linkedUrl' => null, 'linkedId' => null, 'customText' => 'Hello']],
            'Linkit URL' => ['linkit', ['type' => 'presseddigital\\linkit\\models\\Url', 'value' => null, 'customText' => 'Hello', 'target' => true]],
            'Linkit value that Linkit loads as empty' => ['linkit', ['type' => 'presseddigital\\linkit\\models\\Entry', 'value' => '', 'customText' => 'Hello', 'target' => null]],
        ];
    }

    #[DataProvider('textsWithoutDestination')]
    public function testTextWithoutDestinationHoldsUpItsField(string $sourceKind, array $value): void
    {
        $service = new ContentMigrationService();
        self::assertFalse((new \ReflectionMethod($service, 'isEmptyHyperValue'))->invoke($service, $value));

        $conversion = (new \ReflectionMethod($service, 'convertSourceValue'))
            ->invoke($service, new FieldAudit(['sourceKind' => $sourceKind]), $value, 1);

        self::assertSame('unsupported', $conversion['status']);
        self::assertCount(1, $conversion['warnings']);
        self::assertStringContainsString('a text but no destination', $conversion['warnings'][0]);
        // The guide reads this phrase as a problem that a field setting can solve.
        self::assertStringNotContainsString('native Link field', $conversion['warnings'][0]);
        self::assertSame($value, $conversion['backup']);
    }

    #[DataProvider('textsWithoutDestination')]
    public function testTextWithoutDestinationOnlyPassesInRevisions(string $sourceKind, array $value): void
    {
        $service = new ContentMigrationService();
        $method = new \ReflectionMethod($service, 'contentLostInRevision');
        $fieldAudit = new FieldAudit(['sourceKind' => $sourceKind]);
        $element = function(bool $isRevision): ElementInterface {
            $element = $this->createStub(ElementInterface::class);
            $element->method('getIsRevision')->willReturn($isRevision);
            return $element;
        };
        $nested = $this->createStub(\craft\base\NestedElementInterface::class);
        $nested->method('getOwner')->willReturn($element(true));

        self::assertSame([], $method->invoke($service, $value, $element(false), $fieldAudit));
        self::assertSame(['text' => 'Hello'], $method->invoke($service, $value, $element(true), $fieldAudit));
        self::assertSame(['text' => 'Hello'], $method->invoke($service, $value, $nested, $fieldAudit));
    }

    public function testReadsATypedLinkThatWouldSerializeAsEmpty(): void
    {
        $link = new TypedLinkFixture(['linkedId' => 7, 'linkedSiteId' => 1, 'customText' => 'Go 🚀']);
        $element = $this->createStub(\craft\elements\Entry::class);
        $element->id = 5;
        $element->siteId = 1;
        $element->method('getFieldValue')->willReturn($link);
        $element->method('getSerializedFieldValues')->willReturn(['cta' => '{"type":"entry","linkedId":null,"payload":null}']);

        self::assertSame(
            ['type' => 'entry', 'linkedId' => 7, 'linkedSiteId' => 2, 'customText' => 'Go 🚀'],
            (new \ReflectionMethod(ContentMigrationService::class, 'getStoredFieldValue'))->invoke(
                new ContentMigrationService(),
                $element,
                new FieldAudit(['sourceKind' => 'typed-link']),
                ['runtimeHandle' => 'cta'],
            ),
        );
    }

    public function testTypedLinkToASiteIsReportedInsteadOfSkippedAsEmpty(): void
    {
        $service = new ContentMigrationService();
        $field = new FieldAudit(['sourceKind' => 'typed-link']);
        $isEmpty = new \ReflectionMethod($service, 'isEmptyHyperValue');
        $read = fn(array $config) => (new \ReflectionMethod($service, 'readTypedLink'))
            ->invoke($service, new TypedSiteLinkFixture($config));

        foreach ([['linkedSiteId' => 2], ['linkedSiteId' => 2, 'customText' => 'Hello']] as $config) {
            $value = $read($config);
            self::assertFalse($isEmpty->invoke($service, $value));

            $conversion = (new \ReflectionMethod($service, 'convertSourceValue'))->invoke($service, $field, $value, 1);
            self::assertSame('unsupported', $conversion['status']);
            self::assertSame(['Unsupported Typed Link type for content migration: site'], $conversion['warnings']);
        }

        self::assertTrue($isEmpty->invoke($service, $read([])));
    }

    public function testDisabledTypedLinkCannotBeSkippedOrCopiedAsTheDefaultType(): void
    {
        $service = new ContentMigrationService();
        $field = new FieldAudit(['sourceKind' => 'typed-link', 'uid' => 'cta-uid']);
        $element = $this->createStub(\craft\elements\Entry::class);
        $element->id = 5;
        $element->siteId = 1;
        $fallback = new TypedLinkFixture();
        $element->method('getFieldValue')->willReturn($fallback);
        $stored = new \ReflectionProperty($service, 'typedLinkRows');
        $read = fn() => (new \ReflectionMethod($service, 'getStoredFieldValue'))
            ->invoke($service, $element, $field, ['runtimeHandle' => 'cta']);

        $stored->setValue($service, ['5:1' => ['type' => 'site', 'linkedSiteId' => 2]]);
        foreach ([null, 42] as $id) {
            $fallback->linkedId = $id;
            $value = $read();
            self::assertFalse((new \ReflectionMethod($service, 'isEmptyHyperValue'))->invoke($service, $value));
            $result = (new \ReflectionMethod($service, 'convertSourceValue'))->invoke($service, $field, $value, 1);
            self::assertSame('unsupported', $result['status']);
            self::assertSame(2, $result['backup']['linkedSiteId']);
            self::assertStringContainsString('"site"', $result['warnings'][0]);
        }

        // The same element can have a different link on its other site.
        $element->siteId = 2;
        self::assertSame('entry', $read()['type']);

        $fallback->linkedId = null;
        $stored->setValue($service, ['5:2' => ['type' => 'entry', 'linkedSiteId' => 2]]);
        (new \ReflectionProperty($service, 'rawContentCache'))->setValue($service, ['5:2' => null]);
        self::assertNull($read());
    }

    public function testTypedPhoneAliasesUseTheSameNativeType(): void
    {
        $service = new ContentMigrationService();
        $link = new class extends \yii\base\Model {
            public string $name;
            public ?string $linkedUrl = null;

            public function getLinkType(): object
            {
                return (object)['name' => $this->name];
            }

        };
        $read = new \ReflectionMethod($service, 'readTypedLink');
        $empty = new \ReflectionMethod($service, 'isEmptyHyperValue');
        $convert = new \ReflectionMethod($service, 'convertTypedLinkValue');
        foreach (['phone', 'tel'] as $name) {
            $link->name = $name;
            $link->linkedUrl = null;
            self::assertTrue($empty->invoke($service, $read->invoke($service, $link)));
            $link->linkedUrl = '+31201234567';
            $result = $convert->invoke($service, $read->invoke($service, $link));
            self::assertSame('tel', $result['payload']['type']);
        }
    }

    public function testSavingKeepsTypedLinksAndMakesNoRevision(): void
    {
        class_exists('lenz\\linkfield\\fields\\LinkField') || class_alias(TypedLinkFieldFixture::class, 'lenz\\linkfield\\fields\\LinkField');
        $record = 'lenz\\linkfield\\records\\LinkRecord';
        class_exists($record) || class_alias(TypedLinkFixture::class, $record);
        $filled = new TypedLinkFieldFixture('filled');
        $empty = new TypedLinkFieldFixture('empty');
        $layout = $this->createStub(\craft\models\FieldLayout::class);
        $layout->method('getCustomFields')->willReturn([$filled, $empty, new Link(['handle' => 'native'])]);
        $element = $this->createStub(ElementInterface::class);
        $element->method('getFieldLayout')->willReturn($layout);
        $element->method('getFieldValue')->willReturnMap([
            ['filled', new TypedLinkFixture(['field' => $filled, 'linkedId' => 7])],
            ['empty', new TypedLinkFixture(['field' => $empty])],
        ]);

        $duringSave = null;
        $previousApp = \Craft::$app;
        \Craft::$app = new class(function(object $services) use (&$duringSave, $element, $filled, $empty, $record) {
            $services->trigger(Elements::EVENT_BEFORE_SAVE_ELEMENT, new ElementEvent(['element' => $element]));
            $services->trigger(Revisions::EVENT_BEFORE_CREATE_REVISION, $revision = new RevisionEvent());
            Event::trigger($record, BaseActiveRecord::EVENT_BEFORE_UPDATE, $update = new ModelEvent());
            Event::trigger($record, BaseActiveRecord::EVENT_BEFORE_INSERT, $insert = new ModelEvent());
            $duringSave = [$filled->required, $empty->required, $revision->handled, $update->isValid, $insert->isValid];
            throw new \RuntimeException('Save failed.');
        }) extends \yii\base\Component {
            public function __construct(private readonly \Closure $save)
            {
                parent::__construct();
            }

            public function getElements(): self
            {
                return $this;
            }

            public function getRevisions(): self
            {
                return $this;
            }

            public function saveElement(): bool
            {
                return ($this->save)($this);
            }
        };

        try {
            (new \ReflectionMethod(ContentMigrationService::class, 'saveNativeValue'))->invoke(new ContentMigrationService(), $element);
            self::fail('The error of the save should pass through.');
        } catch (\RuntimeException $e) {
            self::assertSame('Save failed.', $e->getMessage());
            self::assertFalse(\Craft::$app->hasEventHandlers(Elements::EVENT_BEFORE_SAVE_ELEMENT));
            self::assertFalse(\Craft::$app->hasEventHandlers(Revisions::EVENT_BEFORE_CREATE_REVISION));
            self::assertFalse(Event::hasHandlers($record, BaseActiveRecord::EVENT_BEFORE_UPDATE));
        } finally {
            \Craft::$app = $previousApp;
        }

        self::assertSame([true, false, true, false, true], $duringSave);
        self::assertFalse($filled->required);
    }

    public function testValuesWithoutTextOrDestinationStayEmpty(): void
    {
        $service = new ContentMigrationService();
        $isEmpty = new \ReflectionMethod($service, 'isEmptyHyperValue');

        foreach ([
            null,
            '',
            [],
            ['linkTypeHandle' => 'passive', 'uid' => 'link-uid'],
            ['linkTypeHandle' => 'passive', 'linkText' => ''],
            ['linkTypeHandle' => 'entry', 'linkValue' => []],
            ['type' => 'verbb\\hyper\\links\\Entry', 'linkValue' => [null], 'newWindow' => false, 'linkSiteId' => null],
            ['linkTypeHandle' => 'url', 'linkValue' => ' '],
            ['linkTypeHandle' => 'url', 'newWindow' => true, 'linkText' => ' '],
            ['type' => 'url', 'linkedUrl' => '', 'linkedId' => null, 'payload' => '{"target":"_blank"}'],
            ['type' => '', 'linkedUrl' => null, 'linkedId' => null, 'payload' => null],
        ] as $value) {
            self::assertTrue($isEmpty->invoke($service, $value), json_encode($value));
        }
    }

    /**
     * What Hyper 3.4 and 2.3 store for these fields.
     *
     * @return array<string, array{class-string<FieldInterface>, array<string, mixed>, mixed[], mixed[]}> The field, its settings, what a link has that nobody filled in, and what it has after that
     */
    public static function customFieldValues(): array
    {
        $options = [['label' => 'A', 'value' => 'a', 'default' => true], ['label' => 'B', 'value' => 'b', 'default' => false]];
        $number = static fn(string $value): array => ['value' => $value, 'locale' => 'en'];
        $date = static fn(string $value): array => ['date' => $value, 'locale' => 'en', 'timezone' => 'America/Los_Angeles'];

        return [
            'switch' => [Lightswitch::class, [], ['', false, 0, null], ['1', 1, true]],
            'switch that is on by default' => [Lightswitch::class, ['default' => true], ['1', 1, '', null], []],
            'number' => [Number::class, [], [$number(''), '', null], [$number('0'), $number('7'), 7]],
            'number with a default' => [Number::class, ['defaultValue' => 5], [$number('5'), ['value' => 5, 'locale' => 'en'], $number('')], [$number('7')]],
            'slider' => [Range::class, [], ['50', 50, ''], ['51', 0]],
            'slider with a default' => [Range::class, ['defaultValue' => 30], ['30', 30], ['50']],
            'dropdown' => [Dropdown::class, ['options' => $options], ['base64:YQ==', 'a', '', null], ['base64:Yg==', 'b']],
            'dropdown without a default' => [Dropdown::class, ['options' => [['label' => 'A', 'value' => 'a', 'default' => false]]], ['__blank__', ''], ['base64:YQ==']],
            'checkboxes' => [Checkboxes::class, ['options' => $options], [['base64:YQ=='], '', []], [['base64:YQ==', 'base64:Yg=='], ['base64:Yg==']]],
            'text' => [PlainText::class, [], ['', ' ', null], ['Note', '0']],
            'date' => [Date::class, [], [$date(''), '', null], [$date('12/29/2026')]],
            'field that is gone' => [
                PlainText::class, ['uid' => 'gone'], ['', false, 0, $number(''), $date('')],
                ['Note', '1', [7], $number('7'), $number('0'), ['value' => 0, 'locale' => 'en'], '0'],
            ],
        ];
    }

    #[DataProvider('customFieldValues')]
    public function testOnlyFilledInCustomFieldsMakeALinkWithoutADestinationMatter(string $class, array $settings, array $untouched, array $filledIn): void
    {
        // Craft reads localized numbers and dates with these.
        Craft::$app = new class {
            public string $language = 'en';

            public function __call(string $name, array $arguments): mixed
            {
                return match ($name) {
                    'getFormattingLocale', 'getLocale', 'getLocaleById' => new Locale('en'),
                    'getVendorPath' => dirname(__DIR__) . '/vendor',
                    'getTimeZone' => 'UTC',
                    default => $this,
                };
            }
        };
        $service = $this->serviceWithCustomField(new $class($settings));
        $fieldAudit = $this->auditWithCustomField();
        $isEmpty = new \ReflectionMethod(ContentMigrationService::class, 'isEmptyHyperValue');

        foreach (['place-uid', 'note'] as $key) {
            foreach ([['linkTypeHandle' => 'url', 'linkValue' => []], ['type' => 'verbb\\hyper\\links\\Url', 'handle' => 'url']] as $link) {
                foreach ($untouched as $value) {
                    self::assertTrue($isEmpty->invoke($service, [...$link, 'fields' => [$key => $value]], $fieldAudit), json_encode($value));
                }
                foreach ($filledIn as $value) {
                    self::assertFalse($isEmpty->invoke($service, [...$link, 'fields' => [$key => $value]], $fieldAudit), json_encode($value));
                }
            }
        }
    }

    public function testAnotherLinkTypeCannotSupplyTheDefaultForALegacyHandle(): void
    {
        $service = $this->serviceWithCustomField(new Lightswitch(['default' => true]));
        $audit = $this->auditWithCustomField();
        $link = ['type' => 'verbb\\hyper\\links\\Entry', 'handle' => 'entry', 'fields' => ['note' => '1']];

        self::assertFalse((new \ReflectionMethod($service, 'isEmptyHyperValue'))->invoke($service, $link, $audit));
    }

    public function testFilledInCustomFieldsWithoutADestinationHoldUpTheirFieldExceptInRevisions(): void
    {
        $service = $this->serviceWithCustomField(new PlainText(['handle' => 'original']));
        $fieldAudit = $this->auditWithCustomField();
        $link = ['linkTypeHandle' => 'url', 'fields' => ['place-uid' => 'Note', 'removed-uid' => '', 'gone' => 'x']];
        $convert = fn(array $value): array => (new \ReflectionMethod(ContentMigrationService::class, 'convertSourceValue'))->invoke($service, $fieldAudit, $value, 1);

        self::assertSame('unsupported', $convert($link)['status']);
        self::assertSame([ContentMigrationService::FIELDS_NO_DESTINATION_WARNING], $convert($link)['warnings']);
        self::assertSame(
            [ContentMigrationService::NO_DESTINATION_WARNING, ContentMigrationService::FIELDS_NO_DESTINATION_WARNING],
            $convert($link + ['linkText' => 'Hello'])['warnings'],
        );
        self::assertSame([ContentMigrationService::CUSTOM_FIELDS_WARNING], $convert($link + ['linkValue' => 'https://example.test'])['warnings']);

        $lost = fn(bool $isRevision): array => (new \ReflectionMethod(ContentMigrationService::class, 'contentLostInRevision'))
            ->invoke($service, $link, $this->elementWithNativeValue(null, $isRevision), $fieldAudit);
        self::assertSame([], $lost(false));
        self::assertSame(['customFields' => ['note', 'gone']], $lost(true));
    }

    private function serviceWithCustomField(FieldInterface $field): ContentMigrationService
    {
        return new class($field) extends ContentMigrationService {
            public function __construct(private readonly FieldInterface $field)
            {
                parent::__construct();
            }

            protected function findFieldByUid(string $uid): ?FieldInterface
            {
                return $this->field->uid === 'gone' ? null : $this->field;
            }
        };
    }

    private function auditWithCustomField(): FieldAudit
    {
        return new FieldAudit(['sourceKind' => 'hyper', 'rawSettings' => ['linkTypes' => [
            ['handle' => 'url', 'layoutConfig' => ['tabs' => [['elements' => [
                ['uid' => 'native-uid', 'type' => 'verbb\\hyper\\fieldlayoutelements\\LinkField'],
                ['uid' => 'place-uid', 'handle' => 'note', 'fieldUid' => 'field-uid'],
            ]]]]],
        ]]]);
    }

    public function testTextWithADestinationIsConverted(): void
    {
        $conversion = (new \ReflectionMethod(ContentMigrationService::class, 'convertSourceValue'))->invoke(
            new ContentMigrationService(),
            new FieldAudit(['sourceKind' => 'hyper']),
            ['type' => 'url', 'linkValue' => 'https://example.test', 'linkText' => 'Hello'],
            1,
        );

        self::assertSame('ok', $conversion['status']);
        self::assertSame('Hello', $conversion['payload']['label']);
    }

    public function testSmsLinksAreReportedWhenCraftHasNoSmsType(): void
    {
        $this->changeLinkTypes(['sms' => null]);

        $conversion = (new \ReflectionMethod(ContentMigrationService::class, 'convertHyperValue'))
            ->invoke(new ContentMigrationService(), ['type' => 'sms', 'linkValue' => '+31612345678']);
        self::assertSame('unsupported', $conversion['status']);
        self::assertSame(['SMS links need Craft 5.7 or later.'], $conversion['warnings']);

        $conversion = $this->convertHyperLink(['type' => 'url', 'linkValue' => 'sms:+31612345678'], new Link(['types' => ['url', 'sms']]));
        self::assertSame('unsupported', $conversion['status']);
        self::assertSame(['Prepared native Link field rejects the url value.'], $conversion['warnings']);
    }

    public function testConvertsSmsLinks(): void
    {
        if (!class_exists(\craft\fields\linktypes\Sms::class)) {
            self::markTestSkipped('Craft has an SMS link type since 5.7.');
        }

        $field = new Link(['handle' => 'ctaNative', 'types' => ['url', 'sms'], 'showLabelField' => true]);
        foreach ([
            // Hyper itself keeps SMS links in its URL type. Another plugin can add a type of its own.
            [['type' => 'verbb\\hyper\\links\\Url', 'linkValue' => 'sms:+31612345678'], 'sms:+31612345678'],
            [['type' => 'verbb\\hyper\\links\\Url', 'linkValue' => 'SMS:+31 6 12345678'], 'SMS:+31 6 12345678'],
            [['type' => 'acme\\links\\Sms', 'linkValue' => '+31612345678'], 'sms:+31612345678'],
            // Craft writes the message like this itself.
            [['type' => 'verbb\\hyper\\links\\Url', 'linkValue' => 'sms:+31612345678?body=Hi there'], 'sms:+31612345678&body=Hi%20there'],
        ] as [$link, $value]) {
            $conversion = $this->convertHyperLink($link + ['linkText' => 'Text us'], $field);
            self::assertSame('ok', $conversion['status'], $value);
            self::assertSame([], $conversion['warnings'], $value);
            self::assertSame(['type' => 'sms', 'value' => $value, 'label' => 'Text us'], $conversion['payload']);
            self::assertSame('sms', $conversion['summary']['type']);

            $isCurrent = fn(array $stored): bool => (new \ReflectionMethod(ContentMigrationService::class, 'migratedTargetIsCurrent'))
                ->invoke(new ContentMigrationService(), $this->elementWithNativeValue($stored), $field, $conversion['payload']);
            self::assertTrue($isCurrent($conversion['payload']), $value);
            self::assertFalse($isCurrent(['value' => 'sms:+31687654321'] + $conversion['payload']), $value);
        }
    }

    public function testAnSmsLinkIsOnlyConvertedToATypeThatTheNativeFieldAllows(): void
    {
        if (!class_exists(\craft\fields\linktypes\Sms::class)) {
            self::markTestSkipped('Craft has an SMS link type since 5.7.');
        }

        $link = ['type' => 'url', 'linkValue' => 'sms:+31612345678'];
        $conversion = $this->convertHyperLink($link, new Link(['types' => ['url']]));
        self::assertSame('unsupported', $conversion['status']);
        self::assertStringContainsString('does not allow the sms link type. Enable it', $conversion['warnings'][0]);

        // Earlier versions copied it like this, if someone turned custom schemes on.
        $field = new Link(['types' => ['url', 'sms'], 'typeSettings' => ['url' => ['allowCustomSchemes' => true]]]);
        self::assertSame(['type' => 'url', 'value' => 'sms:+31612345678'], $this->convertHyperLink($link, $field)['payload']);

        $conversion = $this->convertHyperLink(['type' => 'url', 'linkValue' => 'sms:nobody'], new Link(['types' => ['url', 'sms']]));
        self::assertSame(['Prepared native Link field rejects the sms value.'], $conversion['warnings']);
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

        // Craft has the setting for custom schemes since 5.7.
        $hasCustomSchemes = property_exists(\craft\fields\linktypes\Url::class, 'allowCustomSchemes');
        $relaxedField = new Link([
            'types' => ['url'],
            'typeSettings' => ['url' => [
                'allowRootRelativeUrls' => true,
                'allowAnchors' => true,
                ...($hasCustomSchemes ? ['allowCustomSchemes' => true] : []),
            ]],
        ]);
        foreach (['/pricing', '#pricing', ...($hasCustomSchemes ? ['webcal:pricing'] : [])] as $value) {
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
        $this->requireAdvancedFields();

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
        Craft::$app = null;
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

    public function testOnlyFilledCustomFieldsOfAHyperLinkHoldUpItsField(): void
    {
        $warnings = static fn(mixed $fields): array => (new \ReflectionMethod(ContentMigrationService::class, 'convertHyperValue'))
            ->invoke(new ContentMigrationService(), ['type' => 'url', 'linkValue' => 'https://example.test', 'fields' => $fields], 1)['warnings'];

        foreach ([null, '', [], ['a' => null, 'b' => ''], ['a' => [], 'b' => ['c' => ['', null, []]]]] as $empty) {
            self::assertSame([], $warnings($empty), json_encode($empty));
        }
        foreach ([false, 0, '0', ' ', 'text', 0.0, new \stdClass(), [7], ['c' => ['', '0']], ['c' => [['d' => false]]]] as $filled) {
            self::assertSame(
                ['Custom Hyper link fields were preserved in backup only.'],
                $warnings(['a' => '', 'b' => $filled]),
                json_encode($filled),
            );
        }
    }

    private function convertHyperLink(array $value, Link $targetField): array
    {
        $service = new ContentMigrationService();
        $conversion = (new \ReflectionMethod($service, 'convertHyperValue'))->invoke($service, $value, 1);

        return (new \ReflectionMethod($service, 'validateTargetPayload'))->invoke($service, $conversion, $targetField, 'hyper');
    }

    #[DataProvider('linkitLinks')]
    public function testCopiesLinkitLinks(string $type, string $value, string $nativeType, string $nativeValue): void
    {
        $conversion = $this->copyLinkitLink(['type' => $type, 'value' => $value, 'customText' => 'Go 🚀', 'target' => true], ['allowTarget' => '1', 'allowCustomText' => '1']);

        self::assertSame('ok', $conversion['status']);
        self::assertSame([], $conversion['warnings']);
        self::assertSame($nativeType, $conversion['payload']['type']);
        self::assertSame($nativeValue, $conversion['payload']['value']);
        self::assertSame('Go 🚀', $conversion['payload']['label']);
        self::assertSame('_blank', $conversion['payload']['target']);
        // Before Craft 5.6 a native link has no place for it, and the audit says so.
        self::assertSame(property_exists(Link::class, 'advancedFields') ? 'noopener noreferrer' : null, $conversion['payload']['rel'] ?? null);
        self::assertSame($type, $conversion['backup']['type']);
        self::assertTrue($this->linkitCopyIsCurrent($conversion['payload']));
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function linkitLinks(): array
    {
        $models = 'presseddigital\\linkit\\models\\';

        return [
            'url' => [$models . 'Url', 'https://example.test/a?b=c#d', 'url', 'https://example.test/a?b=c#d'],
            'url from before Linkit changed owner' => ['fruitstudios\\linkit\\models\\Url', 'https://example.test', 'url', 'https://example.test'],
            'url with a space' => [$models . 'Url', 'https://example.test/a b', 'url', 'https://example.test/a%20b'],
            'path' => [$models . 'Url', '/about', 'url', '/about'],
            'anchor' => [$models . 'Url', '#top', 'url', '#top'],
            'phone' => [$models . 'Phone', '0612345678', 'tel', 'tel:0612345678'],
            'twitter' => [$models . 'Twitter', 'https://twitter.com/craftcms', 'url', 'https://twitter.com/craftcms'],
            'facebook' => [$models . 'Facebook', 'https://facebook.com/craftcms', 'url', 'https://facebook.com/craftcms'],
            'instagram' => [$models . 'Instagram', 'https://instagram.com/craftcms', 'url', 'https://instagram.com/craftcms'],
            'linkedin' => [$models . 'LinkedIn', 'https://linkedin.com/in/craftcms', 'url', 'https://linkedin.com/in/craftcms'],
        ];
    }

    /**
     * @return array<string, array{string, string, string, string[]}>
     */
    public static function valuesWithSpaces(): array
    {
        return [
            'URL' => ['url', 'https://example.test/a b?c=d e', 'url', ['https://example.test/a%20b?c=d%20e']],
            'URL with a real plus' => ['url', 'https://example.test/a+b c%20d', 'url', ['https://example.test/a+b%20c%20d']],
            'spaces around it' => ['url', " https://example.test/a b \n", 'url', ['https://example.test/a%20b']],
            'path' => ['url', '/a b', 'url', ['/a%20b']],
            'mailto' => ['email', 'mailto:jo@example.test?subject=Hello there', 'email', ['mailto:jo@example.test?subject=Hello%20there']],
            'email' => ['email', ' jo+news@example.test ', 'email', ['mailto:jo+news@example.test']],
            // It depends on the Craft version which of the two it stores.
            'phone' => ['phone', '+31 6 1234', 'tel', ['tel:+31 6 1234', 'tel:+31-6-1234']],
        ];
    }

    #[DataProvider('valuesWithSpaces')]
    public function testCraftDoesNotPutAPlusInPlaceOfASpace(string $type, string $value, string $nativeType, array $expected): void
    {
        $service = new ContentMigrationService();
        $values = [
            'hyper' => ['type' => $type, 'linkValue' => $value],
            'typed-link' => ['type' => $type === 'phone' ? 'tel' : $type, 'linkedUrl' => $value],
            'linkit' => ['type' => 'presseddigital\\linkit\\models\\' . ucfirst($type), 'value' => $value],
        ];
        $target = $this->nativeField(['types' => ['url', 'email', 'tel'], 'typeSettings' => ['url' => ['allowRootRelativeUrls' => true]]]);

        foreach ($values as $sourceKind => $source) {
            $conversion = (new \ReflectionMethod($service, 'convertSourceValue'))->invoke($service, new FieldAudit(['sourceKind' => $sourceKind]), $source, 1);
            $conversion = (new \ReflectionMethod($service, 'validateTargetPayload'))->invoke($service, $conversion, $target, $sourceKind);

            self::assertSame('ok', $conversion['status'], $sourceKind);
            self::assertSame($nativeType, $conversion['payload']['type']);
            self::assertContains($conversion['payload']['value'], $expected, $sourceKind);
            self::assertSame($conversion['payload']['value'], $conversion['summary']['value']);

            // Reading the native field back does not change it again, and a copy with a `+` is copied once more.
            $isCurrent = fn(string $stored): bool => (new \ReflectionMethod($service, 'migratedTargetIsCurrent'))
                ->invoke($service, $this->elementWithNativeValue(['type' => $nativeType, 'value' => $stored]), $target, $conversion['payload']);
            self::assertTrue($isCurrent($target->normalizeValue($conversion['payload'], null)->serialize()['value']));
            if (str_contains($conversion['payload']['value'], '%20')) {
                self::assertFalse($isCurrent(str_replace('%20', '+', $conversion['payload']['value'])));
            }
        }
    }
    #[DataProvider('linkitElementTypes')]
    public function testLinkitElementLinksPointToTheSiteOfTheirEntry(string $type): void
    {
        $service = new class extends ContentMigrationService {
            protected function findLinkedElement(string $type, int $elementId, mixed $siteId): ?ElementInterface
            {
                return null;
            }

            protected function isDerivative(int $elementId): bool
            {
                return false;
            }
        };
        $conversion = $this->copyLinkitLink(
            ['type' => 'presseddigital\\linkit\\models\\' . ucfirst($type), 'value' => '12', 'customText' => 'Gone', 'target' => null],
            ['allowCustomText' => '1'],
            $service,
        );

        self::assertSame(['type' => $type, 'value' => "{{$type}:12@3:url}", 'label' => 'Gone'], $conversion['payload']);
        self::assertTrue($conversion['isDead']);
        self::assertSame([], $conversion['warnings']);
    }

    /**
     * @return array<string[]>
     */
    public static function linkitElementTypes(): array
    {
        return [['entry'], ['category'], ['asset']];
    }

    #[DataProvider('linkitLinksWithoutANativePlace')]
    public function testLinkitLinksWithoutANativePlaceHoldUpTheirField(string $type, string $value, string $warning): void
    {
        $stored = ['type' => $type, 'value' => $value, 'customText' => 'Go', 'target' => null];
        $conversion = $this->copyLinkitLink($stored, []);

        self::assertSame('unsupported', $conversion['status']);
        self::assertStringContainsString($warning, $conversion['warnings'][0]);
        self::assertSame($stored, $conversion['backup']);
    }

    /**
     * @return array<string, string[]>
     */
    public static function linkitLinksWithoutANativePlace(): array
    {
        return [
            'user' => ['presseddigital\\linkit\\models\\User', '1', 'Unsupported Linkit link type for content migration: user'],
            'product' => ['presseddigital\\linkit\\models\\Product', '1', 'Unsupported Linkit link type for content migration: product'],
            'type of another plugin' => ['acme\\models\\Url', 'https://example.test', 'acme\\models\\Url'],
            'alias' => ['presseddigital\\linkit\\models\\Url', '@web/about', 'starts with an alias'],
        ];
    }

    public function testLinkitTextFollowsTheFieldSettings(): void
    {
        Craft::$app = null;
        $link = ['type' => 'presseddigital\\linkit\\models\\Url', 'value' => 'https://example.test', 'customText' => 'Own', 'target' => true];

        // Linkit ignores a stored text and target that the field does not offer.
        $payload = $this->copyLinkitLink($link, ['allowCustomText' => false, 'allowTarget' => false, 'defaultText' => 'Default'])['payload'];
        self::assertSame(['type' => 'url', 'value' => 'https://example.test', 'label' => 'Default'], $payload);

        $payload = $this->copyLinkitLink($link, ['allowCustomText' => '1', 'defaultText' => 'Default'])['payload'];
        self::assertSame('Own', $payload['label']);

        $payload = $this->copyLinkitLink(['customText' => ''] + $link, ['allowCustomText' => '1', 'defaultText' => 'Default'])['payload'];
        self::assertSame('Default', $payload['label']);
    }

    public function testEmptyLinkitLinksAreEmpty(): void
    {
        $service = new ContentMigrationService();
        $method = new \ReflectionMethod($service, 'isEmptyHyperValue');

        foreach ([null, []] as $value) {
            self::assertTrue($method->invoke($service, $value));
        }
        foreach ([null, ''] as $value) {
            self::assertTrue($method->invoke($service, ['type' => 'presseddigital\\linkit\\models\\Url', 'value' => $value, 'customText' => null, 'target' => true]));
        }
    }

    public function testNamesTheLinkitSettingThatThePreparedFieldCannotStore(): void
    {
        $service = new ContentMigrationService();
        $conversion = (new \ReflectionMethod($service, 'validateTargetPayload'))->invoke($service, [
            'status' => 'ok',
            'payload' => ['type' => 'url', 'value' => 'https://example.test', 'label' => 'Go'],
            'warnings' => [],
            'backup' => [],
        ], new Link(['types' => ['url'], 'showLabelField' => false]), 'linkit');

        self::assertArrayNotHasKey('label', $conversion['payload']);
        self::assertStringContainsString('cannot store the Linkit text', $conversion['warnings'][0]);
    }

    public function testFindsLinkitLinksThatWereClearedAfterTheCopy(): void
    {
        $copied = ['type' => 'presseddigital\\linkit\\models\\Phone', 'value' => '0612345678', 'customText' => null, 'target' => null];
        $element = $this->elementWithNativeValue(['type' => 'tel', 'value' => 'tel:0612345678']);

        foreach ([true, false] as $isStored) {
            $service = new class($copied, $isStored) extends ContentMigrationService {
                public function __construct(private readonly array $copied, private readonly bool $isStored)
                {
                    parent::__construct();
                }

                protected function lastCopiedValue(ElementInterface $element, FieldAudit $fieldAudit): ?array
                {
                    return $this->copied;
                }

                protected function hasStoredSourceValue(ElementInterface $element, FieldAudit $fieldAudit): bool
                {
                    return $this->isStored;
                }
            };

            self::assertSame($isStored, (new \ReflectionMethod(ContentMigrationService::class, 'isClearedAfterCopy'))->invoke(
                $service,
                $element,
                new FieldAudit(['sourceKind' => 'linkit']),
                $this->linkitTarget(),
            ));
        }
    }

    private function linkitTarget(): Link
    {
        return new Link([
            'handle' => 'ctaNative',
            'types' => ['url', 'email', 'tel', 'entry', 'category', 'asset'],
            'showLabelField' => true,
            'typeSettings' => ['url' => ['allowRootRelativeUrls' => true, 'allowAnchors' => true]],
            ...(property_exists(Link::class, 'advancedFields') ? ['advancedFields' => ['target', 'rel']] : ['showTargetField' => true]),
        ]);
    }

    private function copyLinkitLink(array $value, array $rawSettings, ContentMigrationService $service = new ContentMigrationService()): array
    {
        $conversion = (new \ReflectionMethod(ContentMigrationService::class, 'convertSourceValue'))
            ->invoke($service, new FieldAudit(['sourceKind' => 'linkit', 'rawSettings' => $rawSettings]), $value, 3);

        return $conversion['status'] === 'ok'
            ? (new \ReflectionMethod(ContentMigrationService::class, 'validateTargetPayload'))->invoke($service, $conversion, $this->linkitTarget(), 'linkit')
            : $conversion;
    }

    private function linkitCopyIsCurrent(array $payload): bool
    {
        $field = $this->linkitTarget();
        $stored = $field->serializeValue($field->normalizeValue($payload, null), null);

        return (new \ReflectionMethod(ContentMigrationService::class, 'migratedTargetIsCurrent'))
            ->invoke(new ContentMigrationService(), $this->elementWithNativeValue($stored), $field, $payload);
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

    private function convertHyperUrlWithCustomAttributes(
        mixed $rows,
        array $value = [],
        array $advancedFields = ['target', 'title', 'class', 'id', 'rel', 'ariaLabel', 'download'],
    ): array {
        $service = new ContentMigrationService();
        $conversion = (new \ReflectionMethod($service, 'convertHyperValue'))->invoke($service, [
            'linkTypeHandle' => 'url',
            'type' => 'url',
            'linkValue' => 'https://example.test',
            'customAttributes' => $rows,
            ...$value,
        ]);

        return (new \ReflectionMethod($service, 'validateTargetPayload'))->invoke(
            $service,
            $conversion,
            $this->linkField(['types' => ['url'], 'advancedFields' => $advancedFields]),
            'hyper',
        );
    }
}
