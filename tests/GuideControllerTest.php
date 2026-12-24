<?php

declare(strict_types=1);

namespace luremo\linkmigrator\tests;

use Craft;
use craft\elements\Entry;
use luremo\linkmigrator\console\controllers\GuideController;
use luremo\linkmigrator\LinkMigrator;
use luremo\linkmigrator\models\ContentMigrationResult;
use luremo\linkmigrator\services\ContentMigrationService;
use PHPUnit\Framework\TestCase;

final class GuideControllerTest extends TestCase
{
    public function testPruneAdviceRemovesEveryRevision(): void
    {
        $revision = $this->createStub(Entry::class);
        $revision->method('getIsRevision')->willReturn(true);
        $revision->method('getUiLabel')->willReturn('Our launch');

        $plugin = $this->createStub(LinkMigrator::class);
        $plugin->method('getContentMigration')->willReturn(new ContentMigrationService());
        LinkMigrator::$plugin = $plugin;

        $previousApp = Craft::$app;
        Craft::$app = new class($revision) {
            public function __construct(private readonly Entry $revision)
            {
            }

            public function getElements(): self
            {
                return $this;
            }

            public function getElementById(): Entry
            {
                return $this->revision;
            }

            public function getIsMultiSite(): bool
            {
                return false;
            }
        };

        try {
            $result = new ContentMigrationResult();
            $result->addWarning(['field' => 'cta', 'elementId' => 7, 'siteId' => 1, 'warnings' => ['Some problem.']]);
            $output = $this->capture('showProblems', $result);
        } finally {
            Craft::$app = $previousApp;
        }

        self::assertStringContainsString('“Our launch”, an old revision', $output);
        self::assertStringContainsString('`php craft utils/prune-revisions --max-revisions=0`', $output);
    }

    public function testNamesTheTextsThatOldRevisionsLose(): void
    {
        $result = new ContentMigrationResult();
        self::assertSame('', $this->capture('showRevisionTexts', $result));

        foreach (['Hello', 'Hello', 'Soon'] as $text) {
            $result->addRevisionText(['field' => 'cta', 'elementId' => 7, 'siteId' => 1, 'text' => $text]);
        }
        $output = $this->capture('showRevisionTexts', $result);

        self::assertStringContainsString('3 links in old revisions have a text but no destination', $output);
        self::assertSame(1, substr_count($output, 'cta: “Hello”'));
        self::assertStringContainsString('cta: “Soon”', $output);
        self::assertStringNotContainsString('and more', $output);
    }

    private function capture(string $method, ContentMigrationResult $result): string
    {
        $controller = new class extends GuideController {
            public string $output = '';

            public function __construct()
            {
            }

            public function stdout($string)
            {
                $this->output .= $string;
                return strlen($string);
            }
        };
        (new \ReflectionMethod(GuideController::class, $method))->invoke($controller, $result);

        return $controller->output;
    }
}
