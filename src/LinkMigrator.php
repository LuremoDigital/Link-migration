<?php

namespace luremo\linkmigrator;

use Craft;
use craft\base\Plugin;
use craft\console\Application as ConsoleApplication;
use luremo\linkmigrator\services\AgentPromptService;
use luremo\linkmigrator\services\AuditService;
use luremo\linkmigrator\services\ContentMigrationService;
use luremo\linkmigrator\services\CutoverService;
use luremo\linkmigrator\services\FieldMigrationService;
use luremo\linkmigrator\services\LayoutService;
use luremo\linkmigrator\services\MappingStrategyService;
use luremo\linkmigrator\services\PlanService;
use luremo\linkmigrator\services\ReportService;
use luremo\linkmigrator\services\StateService;

class LinkMigrator extends Plugin
{
    public const HANDLE = 'link-migrator';

    public bool $hasCpSection = false;
    public string $schemaVersion = '1.2.0';

    public static self $plugin;

    public function init(): void
    {
        parent::init();
        self::$plugin = $this;

        $this->setComponents([
            'agentPrompt' => AgentPromptService::class,
            'audit' => AuditService::class,
            'mappingStrategy' => MappingStrategyService::class,
            'fieldMigration' => FieldMigrationService::class,
            'contentMigration' => ContentMigrationService::class,
            'cutover' => CutoverService::class,
            'layouts' => LayoutService::class,
            'plan' => PlanService::class,
            'report' => ReportService::class,
            'state' => StateService::class,
        ]);

        if (Craft::$app instanceof ConsoleApplication) {
            $this->controllerNamespace = 'luremo\\linkmigrator\\console\\controllers';
            $this->defaultRoute = 'guide';
        }
    }

    public function getAgentPrompt(): AgentPromptService
    {
        /** @var AgentPromptService */
        return $this->get('agentPrompt');
    }

    public function getAudit(): AuditService
    {
        /** @var AuditService */
        return $this->get('audit');
    }

    public function getMappingStrategy(): MappingStrategyService
    {
        /** @var MappingStrategyService */
        return $this->get('mappingStrategy');
    }

    public function getFieldMigration(): FieldMigrationService
    {
        /** @var FieldMigrationService */
        return $this->get('fieldMigration');
    }

    public function getContentMigration(): ContentMigrationService
    {
        /** @var ContentMigrationService */
        return $this->get('contentMigration');
    }

    public function getCutover(): CutoverService
    {
        /** @var CutoverService */
        return $this->get('cutover');
    }

    public function getLayouts(): LayoutService
    {
        /** @var LayoutService */
        return $this->get('layouts');
    }

    public function getPlan(): PlanService
    {
        /** @var PlanService */
        return $this->get('plan');
    }

    public function getReport(): ReportService
    {
        /** @var ReportService */
        return $this->get('report');
    }

    public function getState(): StateService
    {
        /** @var StateService */
        return $this->get('state');
    }
}
