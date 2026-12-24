<?php

declare(strict_types=1);

namespace luremo\linkmigrator\tests;

use Craft;
use craft\fields\Link;
use craft\fields\PlainText;
use craft\models\FieldLayout;
use luremo\linkmigrator\LinkMigrator;
use luremo\linkmigrator\models\AuditResult;
use luremo\linkmigrator\models\FieldAudit;
use luremo\linkmigrator\models\FieldMapping;
use luremo\linkmigrator\models\MappingDecision;
use luremo\linkmigrator\services\ContentMigrationService;
use luremo\linkmigrator\services\CutoverService;
use luremo\linkmigrator\services\StateService;
use PHPUnit\Framework\TestCase;

final class CutoverServiceTest extends TestCase
{
    public function testChecksAFinalizedFieldAgainWhenItsSourceIsBackInALayout(): void
    {
        $state = $this->createStub(StateService::class);
        $state->method('getFieldMapping')->willReturn(new FieldMapping([
            'targetHandle' => 'ctaNative',
            'phase' => FieldMapping::PHASE_FINALIZED,
        ]));
        $content = $this->createStub(ContentMigrationService::class);
        $content->method('reconcileField')->willReturn(['checked' => 3, 'unverified' => [['field' => 'cta', 'warnings' => ['Not copied.']]]]);
        $plugin = $this->createStub(LinkMigrator::class);
        $plugin->method('getState')->willReturn($state);
        $plugin->method('getContentMigration')->willReturn($content);
        LinkMigrator::$plugin = $plugin;

        $previousApp = Craft::$app;
        Craft::$app = new class {
            public function getFields(): self
            {
                return $this;
            }

            public function getAllFields(): array
            {
                return [new Link(['handle' => 'ctaNative'])];
            }

            public function getFieldById(): PlainText
            {
                return new PlainText(['handle' => 'cta']);
            }
        };

        try {
            $switchedOver = (new CutoverService())->finalize($this->audit([]), []);
            $isBack = (new CutoverService())->finalize($this->audit([new FieldLayout()]), []);
        } finally {
            Craft::$app = $previousApp;
        }

        self::assertSame('already-finalized', $switchedOver->finalized[0]['mode']);
        self::assertSame([], $isBack->finalized);
        self::assertSame('1 of 3 source value(s) are not verified.', $isBack->errors[0]['reason']);
    }

    private function audit(array $layouts): AuditResult
    {
        return new AuditResult(['fields' => [new FieldAudit([
            'fieldId' => 1,
            'uid' => 'cta-uid',
            'handle' => 'cta',
            'containers' => $layouts,
            'mapping' => new MappingDecision(['status' => MappingDecision::STATUS_SUPPORTED]),
        ])]]);
    }
}
