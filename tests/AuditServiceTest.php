<?php

declare(strict_types=1);

namespace luremo\linkmigrator\tests;

use Craft;
use craft\fields\Link;
use craft\fields\MissingField;
use luremo\linkmigrator\services\AuditService;
use PHPUnit\Framework\TestCase;
use yii\db\Connection;

final class AuditServiceTest extends TestCase
{
    public function testMismatchScannerIncludesTypedLinkApis(): void
    {
        $patterns = array_column(
            (new \ReflectionClass(AuditService::class))->getConstant('MISMATCH_PATTERNS'),
            'pattern',
        );

        foreach ([
            'customText',
            'getLinkAttributes(',
            'getLink(',
            'hasElement',
            'getElement(',
            'linkedUrl',
            'lenz\\linkfield',
            'lenz\\\\linkfield',
            'typedlinkfield',
        ] as $pattern) {
            self::assertContains($pattern, $patterns);
        }
    }

    public function testMismatchScannerFindsDocumentedTypedLinkValueApis(): void
    {
        $patterns = array_column($this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{{ entry.cta.getRawLinkAttributes() }}
{{ entry.cta.getAllowCustomText() }}
{{ entry.cta.getAllowTarget() }}
{{ entry.cta.getAriaLabel() }}
{{ entry.cta.getCustomText() }}
{{ entry.cta.getDefaultText() }}
{{ entry.cta.getEnableAriaLabel() }}
{{ entry.cta.getEnableTitle() }}
{{ entry.cta.getIntrinsicText() }}
{{ entry.cta.getIntrinsicUrl() }}
{{ entry.cta.getLinkType() }}
{{ entry.cta.getOwnerSite() }}
{{ entry.cta.getTarget() }}
{{ entry.cta.getText() }}
{{ entry.cta.getTitle() }}
{{ entry.cta.getUrl({ scheme: 'https' }) }}
{{ entry.cta.getSiteId() }}
{{ entry.cta.isCrossSiteLink() }}
{{ entry.cta.isEmpty() }}
{{ entry.cta.customQuery }}
{{ entry.cta.linkedId }}
{{ entry.cta.linkedSiteId }}
{{ entry.cta.linkedTitle }}
TWIG,
        ]), 'pattern');

        foreach ([
            'getRawLinkAttributes(',
            'getAllowCustomText(',
            'getAllowTarget(',
            'getAriaLabel(',
            'getCustomText(',
            'getDefaultText(',
            'getEnableAriaLabel(',
            'getEnableTitle(',
            'getIntrinsicText(',
            'getIntrinsicUrl(',
            'getLinkType(',
            'getOwnerSite(',
            'getTarget(',
            'getText(',
            'getTitle(',
            'getUrl(',
            'getSiteId(',
            'isCrossSiteLink(',
            'isEmpty(',
            'customQuery',
            'linkedId',
            'linkedSiteId',
            'linkedTitle',
        ] as $pattern) {
            self::assertContains($pattern, $patterns);
        }
    }

    public function testMismatchScannerIgnoresPortableAndUnrelatedCalls(): void
    {
        self::assertSame([], $this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{{ entry.cta.getLink() }}
{{ entry.cta.getElement() }}
{{ entry.cta.getUrl() }}
TWIG,
            'src/Unrelated.php' => <<<'PHP'
<?php
$page->getText();
$page->getTitle();
$page->getUrl();
$collection->isEmpty();
PHP,
            'templates/same-line.twig' => <<<'TWIG'
{{ entry.cta.label }} {{ page.getText() }}
TWIG,
        ]));
    }

    public function testMismatchScannerFindsOnlySourceCallsWithSourceSpecificArguments(): void
    {
        $matches = $this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{{ entry.cta.getLink('Read more') }}
{{ entry.cta.getElement(true) }}
{{ entry.cta.getUrl({ scheme: 'https' }) }}
TWIG,
            'src/Unrelated.php' => "<?php\n\$page->getUrl(['scheme' => 'https']);\n",
        ]);

        self::assertSame(['getLink(', 'getElement(', 'getUrl('], array_column($matches, 'pattern'));
    }

    public function testMismatchScannerHandlesMultilineAndRepeatedArgumentCalls(): void
    {
        $matches = $this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{{ entry.cta.getLink(
    {# no arguments
       on multiple lines #}
) }}
{{ entry.cta.getElement(
    {# no arguments
       on multiple lines #}
) }}
{{ entry.cta.getUrl(
) ?? entry.cta.getUrl({ scheme: 'https' }) }}
{{ entry.cta.getUrl(
    { scheme: 'https' }
) }}
TWIG,
        ]);

        self::assertSame(['getUrl(', 'getUrl('], array_column($matches, 'pattern'));
    }

    public function testMismatchScannerFindsTypedLinkNamespacesWithoutFieldHandles(): void
    {
        $patterns = array_column($this->scan([
            'src/TypedLinks.php' => <<<'PHP'
<?php
use lenz\linkfield\models\Link;
$class = 'lenz\\linkfield\\models\\Link';
$legacy = 'typedlinkfield\\models\\Link';
PHP,
        ], []), 'pattern');

        self::assertSame(['lenz\\linkfield', 'lenz\\\\linkfield', 'typedlinkfield'], $patterns);
    }

    public function testMismatchScannerNamesTheNativeTypesForHyperClasses(): void
    {
        $replacements = array_column($this->scan([
            'src/HyperLinks.php' => <<<'PHP'
<?php
use verbb\hyper\links\Phone;
$class = 'verbb\\hyper\\links\\Phone';
PHP,
        ], []), 'replacement');

        self::assertSame(array_fill(0, 2, 'entry, asset, category, product, email, tel, sms, url'), $replacements);
    }

    public function testMismatchScannerPreservesTypedLinkTextHelperSemanticsInGuidance(): void
    {
        $matches = $this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{{ entry.cta.getCustomText('Fallback') }}
{{ entry.cta.getDefaultText() }}
{{ entry.cta.getText('Fallback') }}
{{ entry.cta.getIntrinsicText() }}
TWIG,
        ]);
        $replacements = array_column($matches, 'replacement', 'pattern');

        self::assertStringContainsString('fallback', $replacements['getCustomText(']);
        self::assertStringContainsString('field default', $replacements['getDefaultText(']);
        self::assertStringContainsString('fallback', $replacements['getText(']);
        self::assertStringContainsString('intrinsic', $replacements['getIntrinsicText(']);
    }

    public function testMismatchScannerFindsTypedLinkGetterProperties(): void
    {
        $patterns = array_column($this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{{ entry.cta.allowCustomText }}
{{ entry.cta.allowTarget }}
{{ entry.cta.defaultText }}
{{ entry.cta.enableAriaLabel }}
{{ entry.cta.enableTitle }}
{{ entry.cta.intrinsicText }}
{{ entry.cta.intrinsicUrl }}
{{ entry.cta.linkAttributes }}
{{ entry.cta.rawLinkAttributes }}
{{ entry.cta.linkType }}
{{ entry.cta.ownerSite }}
{{ entry.cta.siteId }}
{{ entry.cta.crossSiteLink }}
{{ entry.cta.empty }}
{{ entry.cta.editorEmpty }}
{{ entry.cta.site }}
TWIG,
        ]), 'pattern');

        foreach ([
            '.allowCustomText',
            '.allowTarget',
            '.defaultText',
            '.enableAriaLabel',
            '.enableTitle',
            '.intrinsicText',
            '.intrinsicUrl',
            '.linkAttributes',
            '.rawLinkAttributes',
            '.linkType',
            '.ownerSite',
            '.siteId',
            '.crossSiteLink',
            '.empty',
            '.editorEmpty',
            '.site',
        ] as $pattern) {
            self::assertContains($pattern, $patterns);
        }
        self::assertSame(1, array_count_values($patterns)['.site']);
    }

    public function testMismatchScannerReadsTheSiteFromTheLinkedElement(): void
    {
        $matches = $this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{{ entry.cta.getSiteId() }}
{{ entry.cta.linkedSiteId }}
TWIG,
        ]);

        self::assertCount(2, $matches);
        foreach ($matches as $match) {
            self::assertSame('.element.siteId', $match['replacement']);
        }
    }

    public function testMismatchScannerPreservesAttributeHelperOverridesInGuidance(): void
    {
        $matches = $this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{{ entry.cta.getLinkAttributes({ class: 'button' }) }}
{{ entry.cta.getRawLinkAttributes({ rel: 'external' }) }}
TWIG,
        ]);

        foreach ($matches as $match) {
            self::assertStringContainsString('merge passed overrides', $match['replacement']);
        }
    }

    public function testMismatchScannerFollowsSimpleSourceFieldAliases(): void
    {
        $patterns = array_column($this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{% set link = entry.cta %}
{{ link.getText() }}
TWIG,
            'src/Template.php' => <<<'PHP'
<?php
$link = $entry->cta;
$link->getTitle();
PHP,
        ]), 'pattern');

        self::assertSame(['getText(', 'getTitle('], $patterns);
    }

    public function testMismatchScannerFollowsMultilineReceiversAndChainedAliases(): void
    {
        $patterns = array_column($this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{{ entry.cta
    .getText() }}
{% set link =
    entry.cta
%}
{% set nested = link %}
{{ nested.getTitle() }}
{% set compact = entry.cta %}{{ compact
    .getDefaultText() }}
TWIG,
            'src/Template.php' => <<<'PHP'
<?php
$link =
    $entry->cta;
$nested = $link;
$nested
    ->getCustomText();
$compact = $entry->cta; $compact
    ->getIntrinsicText();
PHP,
        ]), 'pattern');

        self::assertSame([
            'getText(',
            'getTitle(',
            'getDefaultText(',
            'getCustomText(',
            'getIntrinsicText(',
        ], $patterns);
    }

    public function testMismatchScannerStopsFollowingReassignedAliases(): void
    {
        $patterns = array_column($this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{% set link = entry.cta %}
{{ link.getText() }}
{% set link = page %}
{{ link.getTitle() }}
TWIG,
            'src/Template.php' => <<<'PHP'
<?php
$link = $entry->cta;
$link->getCustomText();
$link = $page;
$link->getDefaultText();
PHP,
        ]), 'pattern');

        self::assertSame(['getText(', 'getCustomText('], $patterns);
    }

    public function testMismatchScannerHandlesNullsafeReceiversAndAssignmentEdges(): void
    {
        $patterns = array_column($this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{{ entry.cta?.getText() }}
{{ entry.cta?.defaultText }}
{% set cta = entry.cta %}
{{ cta.getTitle() }}
TWIG,
            'src/Template.php' => <<<'PHP'
<?php
$link = $entry->cta;
if ($link === null) {}
$link->getCustomText();
$link = $link->getDefaultText();
$other = $entry->cta; $other->getIntrinsicText(); $other = $page;
PHP,
        ]), 'pattern');

        self::assertSame([
            'getText(',
            '.defaultText',
            'getTitle(',
            'getCustomText(',
            'getDefaultText(',
            'getIntrinsicText(',
        ], $patterns);
    }

    public function testMismatchScannerAppliesSameLineAssignmentsInOrder(): void
    {
        $patterns = array_column($this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{% set link = entry.cta %}{% set link = page %}{{ link.getText() }}
{{ link.getTitle() }}{% set link = entry.cta %}
{% set link = entry.cta %}{{ link.getCustomText() }}
TWIG,
            'src/Template.php' => <<<'PHP'
<?php
$link = $entry->cta; $link = $page; $link->getDefaultText();
$link->getIntrinsicText(); $link = $entry->cta;
$link = $entry->cta; $link->getIntrinsicUrl();
PHP,
        ]), 'pattern');

        self::assertSame(['getCustomText(', 'getIntrinsicUrl('], $patterns);
    }

    public function testMismatchScannerIgnoresCommentsButScansExecutableSuffixes(): void
    {
        $patterns = array_column($this->scan([
            'templates/typed-link.twig' => <<<'TWIG'
{#
{{ entry.cta.getText() }}
#}
{# note #}{{ entry.cta.getCustomText() }}
# {{ entry.cta.getDefaultText() }}
// {{ entry.cta.getIntrinsicText() }}
{{ value }} {# {{ entry.cta.getTitle() }} #}
{{ '{# literal #}' }} {{ entry.cta.getAriaLabel() }}
{% set literal = '# not a comment' %}{{ entry.cta.getAllowTarget() }}
TWIG,
            'src/Template.php' => <<<'PHP'
<?php
/*
$entry->cta->getTitle();
*/ $entry->cta->getDefaultText();
/* note */ $entry->cta->getIntrinsicText();
// $entry->cta->getCustomText();
# $entry->cta->getDefaultText();
$value = 1; // $entry->cta->getText();
$literal = '/* not a comment */'; $entry->cta->getAriaLabel();
$literal = '// not a comment'; $entry->cta->getAllowTarget();
PHP,
        ]), 'pattern');

        self::assertSame([
            'getCustomText(',
            'getDefaultText(',
            'getIntrinsicText(',
            'getAriaLabel(',
            'getAllowTarget(',
            'getDefaultText(',
            'getIntrinsicText(',
            'getAriaLabel(',
            'getAllowTarget(',
        ], $patterns);
    }

    public function testTypedLinkTypeExtractionFollowsTheTypeSwitchesUnlessAllTypesAreOn(): void
    {
        $method = new \ReflectionMethod(AuditService::class, 'extractLinkTypes');
        $service = new AuditService();

        self::assertSame(['url'], $method->invoke($service, [
            'typeSettings' => [
                'url' => ['enabled' => true],
                'custom' => ['enabled' => false],
                'entry' => [],
            ],
        ], 'typed-link'));
        // The settings of a new Typed Link field: all types on, with the switch of each type off.
        self::assertSame(['url', 'custom', 'user', 'site'], $method->invoke($service, [
            'enableAllLinkTypes' => true,
            'typeSettings' => [
                'url' => ['enabled' => false],
                'custom' => ['enabled' => false],
                'user' => ['enabled' => false],
                'site' => ['enabled' => false],
            ],
        ], 'typed-link'));
    }

    public function testResolvesHyper3LinkTypesFromTheField(): void
    {
        $settings = $this->resolveHyperLinkTypes(new class() {
            public string $linkTypeConfig = '0ce3eacd-f0fa-4a32-94b2-022acc6c8fa8';

            public function getLinkTypes(): array
            {
                return array_map(static fn(array $config): object => new class($config) {
                    public function __construct(private readonly array $config)
                    {
                    }

                    public function getSettingsConfigForDb(): array
                    {
                        return $this->config;
                    }
                }, [
                    ['type' => 'verbb\\hyper\\links\\Url', 'handle' => 'url', 'enabled' => true],
                    ['type' => 'verbb\\hyper\\links\\Email', 'handle' => 'email', 'enabled' => false],
                    ['type' => 'verbb\\hyper\\links\\Entry', 'handle' => 'product-page', 'enabled' => true],
                ]);
            }
        }, ['linkTypes' => []]);

        self::assertSame(['url', 'email', 'product-page'], array_column($settings['linkTypes'], 'handle'));
        self::assertSame(['url', 'entry'], $this->extractLinkTypes($settings));
    }

    public function testKeepsStoredHyper2LinkTypes(): void
    {
        $settings = ['linkTypes' => [
            ['type' => 'verbb\\hyper\\links\\Url', 'handle' => 'default-verbb-hyper-links-url', 'enabled' => true],
            ['type' => 'verbb\\hyper\\links\\Email', 'handle' => 'default-verbb-hyper-links-email', 'enabled' => false],
        ]];

        $resolved = $this->resolveHyperLinkTypes(new class() {
            public function getLinkTypes(): array
            {
                throw new \LogicException('Hyper 2 fields own their stored link types.');
            }
        }, $settings);

        self::assertSame($settings, $resolved);
        self::assertSame(['url'], $this->extractLinkTypes($resolved));
    }

    public function testRecognizesTheUrlTypeThatHyperUsesForSmsLinks(): void
    {
        $url = ['type' => 'verbb\\hyper\\links\\Url', 'enabled' => true];

        self::assertSame(['url', 'sms'], $this->extractLinkTypes(['linkTypes' => [$url + ['handle' => 'url'], $url + ['handle' => 'sms']]]));
        self::assertSame(['url', 'sms'], $this->extractLinkTypes(['linkTypes' => [$url + ['handle' => 'custom-1', 'label' => 'SMS']]]));
        self::assertSame(['url'], $this->extractLinkTypes(['linkTypes' => [$url + ['handle' => 'url', 'label' => 'URL'], ['enabled' => false, 'handle' => 'sms'] + $url]]));
    }

    public function testRefusesFieldsWhoseContentIsStoredInAnotherField(): void
    {
        // Hyper gives its link types a field layout, and Vizy its blocks. Both are elements without a row of their own.
        $hyperLink = new class {
        };
        class_alias($hyperLink::class, 'verbb\\hyper\\base\\Link');
        $method = new \ReflectionMethod(AuditService::class, 'isUsedInsideAnotherField');
        $entry = (object)['type' => \craft\elements\Entry::class];

        self::assertFalse($method->invoke(new AuditService(), []));
        self::assertFalse($method->invoke(new AuditService(), [$entry]));
        self::assertTrue($method->invoke(new AuditService(), [$entry, (object)['type' => 'verbb\\hyper\\base\\Link']]));
    }

    public function testHyperProductTypeKeepsThirdPartyClassesDistinct(): void
    {
        $method = new \ReflectionMethod(AuditService::class, 'extractLinkTypes');
        self::assertSame(['product', 'acme\\links\\Product'], $method->invoke(new AuditService(), ['linkTypes' => [
            ['type' => 'verbb\\hyper\\links\\Product'],
            ['type' => 'acme\\links\\Product'],
        ]]));
    }

    public function testRecognizesAHyperFieldWhileHyperIsDisabled(): void
    {
        $method = new \ReflectionMethod(AuditService::class, 'sourceKind');

        self::assertSame('hyper', $method->invoke(new AuditService(), new MissingField(), 'verbb\\hyper\\fields\\HyperField'));
        self::assertNull($method->invoke(new AuditService(), new MissingField(), 'another\\plugin\\Field'));
    }

    public function testRecognizesALinkitFieldWhileLinkitIsDisabled(): void
    {
        $method = new \ReflectionMethod(AuditService::class, 'sourceKind');

        foreach (['presseddigital', 'fruitstudios'] as $vendor) {
            self::assertSame('linkit', $method->invoke(new AuditService(), new MissingField(), "$vendor\\linkit\\fields\\LinkitField"));
        }
    }

    public function testLinkitTypeExtractionFollowsTheTypeSwitches(): void
    {
        $method = new \ReflectionMethod(AuditService::class, 'extractLinkTypes');

        // The settings form stores `1` for a type that is on, and an empty string for one that is off.
        self::assertSame(['url', 'linkedin', 'entry', 'acme\\links\\Entry'], $method->invoke(new AuditService(), ['types' => [
            'presseddigital\\linkit\\models\\Email' => ['enabled' => '', 'customLabel' => ''],
            'presseddigital\\linkit\\models\\Url' => ['enabled' => '1', 'customLabel' => ''],
            'fruitstudios\\linkit\\models\\LinkedIn' => ['enabled' => 1],
            'presseddigital\\linkit\\models\\Entry' => ['enabled' => true],
            'acme\\links\\Entry' => ['enabled' => '1'],
            'presseddigital\\linkit\\models\\User' => [],
        ]], 'linkit'));
        self::assertSame([], $method->invoke(new AuditService(), ['types' => []], 'linkit'));
    }

    public function testMismatchScannerFindsLinkitApis(): void
    {
        $matches = $this->scan([
            'templates/linkit.twig' => <<<'TWIG'
{{ entry.cta.link({ class: 'button' }) }}
{{ entry.cta.typeHandle }}
{{ entry.cta.getTypeHandle() }}
{{ entry.cta.available }}
{{ entry.cta.isAvailable() }}
{{ entry.cta.targetString }}
{{ entry.cta.baseLinkAttributes }}
{{ entry.cta.linkPreview }}
{{ entry.cta.hasElement }}
{{ entry.cta.entry.title }}
{{ entry.cta.getAsset().title }}
{{ entry.cta.user.name }}
{{ entry.cta.owner.title }}
{{ entry.cta.customText }}
TWIG,
            'src/Types.php' => <<<'PHP'
<?php
use presseddigital\linkit\models\Entry;
$a = 'presseddigital\\linkit\\models\\Entry';
$b = \fruitstudios\linkit\models\Entry::class;
PHP,
            'templates/portable.twig' => <<<'TWIG'
{{ entry.cta.link }} {{ entry.cta.link() }} {{ entry.cta.url }} {{ entry.cta.label }} {{ page.entry.title }}
TWIG,
        ]);

        $found = array_map(static fn(array $match) => basename($match['file']) . ':' . $match['line'] . ' ' . $match['pattern'], $matches);
        sort($found, SORT_NATURAL);
        self::assertSame([
            'Types.php:2 presseddigital\\linkit',
            'Types.php:3 presseddigital\\\\linkit',
            'Types.php:4 fruitstudios\\linkit',
            'linkit.twig:1 link(',
            'linkit.twig:2 .typeHandle',
            'linkit.twig:3 getTypeHandle(',
            'linkit.twig:4 .available',
            'linkit.twig:5 isAvailable(',
            'linkit.twig:6 .targetString',
            'linkit.twig:7 .baseLinkAttributes',
            'linkit.twig:8 .linkPreview',
            'linkit.twig:9 hasElement',
            'linkit.twig:10 .entry',
            'linkit.twig:11 getAsset(',
            'linkit.twig:12 .user',
            'linkit.twig:13 .owner',
            'linkit.twig:14 customText',
        ], $found);
    }

    public function testMismatchScannerFindsTheNewWindowSettingOfHyper(): void
    {
        $matches = $this->withFiles([
            'templates/hyper.twig' => '{% if entry.cta.newWindow %} target="_blank"{% endif %} {{ popup.newWindow }}',
        ], static fn() => (new AuditService())->findMismatchReferences(['cta']));

        self::assertSame(['.newWindow'], array_column($matches, 'pattern'));
    }

    public function testMismatchScannerFindsWhereLinkitPrintsAWholeTag(): void
    {
        $matches = $this->withFiles([
            'templates/linkit.twig' => <<<'TWIG'
{{ entry.cta | raw }}
{%- set link = entry.cta -%}
{{- link -}}
{{ entry.hyper|raw }}
{{ entry.cta.url }} {{ entry.ctaOther }} {{ entry.cta.link }} {{ link.link }} {{ entry.cta.link ?? '' }} {{ entry.cta.cta }}
TWIG,
        ], static fn() => (new AuditService())->findMismatchReferences(['cta', 'hyper'], ['cta']));

        self::assertSame([1, 3], array_column($matches, 'line'));
        self::assertSame(["{{ entry.cta.link ?? '' }}", "{{ link.link ?? '' }}"], array_column($matches, 'replacement'));
    }

    public function testLinkitOutputTracksOnlyDirectAliasesInOrder(): void
    {
        $matches = $this->withFiles([
            'templates/linkit.twig' => <<<'TWIG'
{% set button = entry.cta %}{{ button }}{% set button = entry.cta.url %}{{ button }}
{{ button }}
{% set title = entry.cta.label %}
{{ title }}
{% set anchor = entry.cta.link %}
{{ anchor }}
{% set button = entry.cta %}{% set second = button %}{{ second|raw }} {{ entry.cta }}
{% set second = page %}{{ second }}
{% set cta = entry.cta.url %}{{ cta }} {{ entry.cta }}
TWIG,
        ], static fn() => (new AuditService())->findMismatchReferences(['cta'], ['cta']));

        self::assertSame([1, 7, 7, 9], array_column($matches, 'line'));
        self::assertSame(['{{ button }}', '{{ second|raw }}', '{{ entry.cta }}', '{{ entry.cta }}'], array_column($matches, 'pattern'));
    }

    public function testANativeFieldWithTheOldHandleIsNotASourceField(): void
    {
        $storage = sys_get_temp_dir() . '/link-migrator-' . bin2hex(random_bytes(4));
        mkdir($storage . '/runtime/link-migrator', 0775, true);
        $report = $storage . '/runtime/link-migrator/20260101-000000-abcd1234-prepare-fields.json';
        file_put_contents($report, json_encode(['migrated' => [['field' => 'ctaLink', 'status' => 'supported']]]));

        $db = new Connection(['dsn' => 'sqlite::memory:']);
        $db->createCommand('CREATE TABLE fields (id INTEGER, type TEXT, settings TEXT)')->execute();
        $previousApp = Craft::$app;
        $previousStorage = Craft::getAlias('@storage', false);
        Craft::setAlias('@storage', $storage);
        Craft::$app = new class($db) {
            public function __construct(private readonly Connection $db)
            {
            }

            public function getDb(): Connection
            {
                return $this->db;
            }

            public function getFields(): self
            {
                return $this;
            }

            public function getAllFields(): array
            {
                return [new Link(['id' => 7, 'uid' => 'native', 'handle' => 'ctaLink', 'name' => 'CTA'])];
            }

            public function findFieldUsages(): array
            {
                return [];
            }
        };

        try {
            self::assertSame([], (new AuditService())->buildAudit()->fields);
        } finally {
            Craft::$app = $previousApp;
            Craft::setAlias('@storage', $previousStorage ?: null);
            unlink($report);
            rmdir($storage . '/runtime/link-migrator');
            rmdir($storage . '/runtime');
            rmdir($storage);
        }
    }

    public function testRawTypedLinkSettingsPreserveExplicitEmptySources(): void
    {
        $method = new \ReflectionMethod(AuditService::class, 'mergeFieldSettings');
        $settings = $method->invoke(new AuditService(), [
            'enableAllLinkTypes' => false,
            'typeSettings' => ['entry' => ['enabled' => true, 'sources' => null]],
        ], [
            'enableAllLinkTypes' => false,
            'typeSettings' => ['entry' => ['enabled' => true, 'sources' => '*']],
        ]);

        self::assertNull($settings['typeSettings']['entry']['sources']);
    }

    private function resolveHyperLinkTypes(object $field, array $settings): array
    {
        return (new \ReflectionMethod(AuditService::class, 'resolveHyperLinkTypes'))
            ->invoke(new AuditService(), $field, $settings);
    }

    private function extractLinkTypes(array $settings): array
    {
        return (new \ReflectionMethod(AuditService::class, 'extractLinkTypes'))
            ->invoke(new AuditService(), $settings);
    }

    public function testProjectConfigIsNotTemplateCode(): void
    {
        $matches = $this->scan([
            'config/project/fields/cta.yaml' => "type: verbb\\hyper\\links\\Url\n",
            'config/app.php' => "<?php return ['x' => 'verbb\\hyper\\links\\Url'];\n",
        ]);

        self::assertCount(1, $matches);
        self::assertStringEndsWith('app.php', $matches[0]['file']);
    }

    public function testFindsTheLinesThatReadAFieldHandle(): void
    {
        $references = $this->withFiles([
            'templates/a.twig' => implode("\n", [
                '{{ entry.cta.url }}',
                '{{ entry.ctaNative.url }}',
                '<a class="cta">',
                "{{ entry['cta'].url }}",
                '{# entry.cta #}',
            ]),
            'src/A.php' => "<?php\n\$entry->getFieldValue('cta');\n// \$entry->cta\n\$entry->cta;\n",
        ], static fn() => (new AuditService())->findHandleReferences(['cta', 'other']));

        $places = array_map(static fn(array $item) => basename($item['file']) . ':' . $item['line'], $references['cta']);
        sort($places);
        self::assertSame(['A.php:2', 'A.php:4', 'a.twig:1', 'a.twig:4'], $places);
        self::assertSame([], $references['other']);
    }

    private function scan(array $files, array $sourceFieldHandles = ['cta']): array
    {
        return $this->withFiles($files, static fn() => (new AuditService())->findMismatchReferences($sourceFieldHandles));
    }

    private function withFiles(array $files, callable $callback): array
    {
        $root = sys_get_temp_dir() . '/link-migrator-' . bin2hex(random_bytes(4));
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname($root . '/' . $path))) {
                mkdir(dirname($root . '/' . $path), 0777, true);
            }
            file_put_contents($root . '/' . $path, $contents);
        }

        $previousRoot = Craft::getAlias('@root', false);
        Craft::setAlias('@root', $root);

        try {
            return $callback();
        } finally {
            Craft::setAlias('@root', $previousRoot === false ? null : $previousRoot);
            \yii\helpers\FileHelper::removeDirectory($root);
        }
    }
}
