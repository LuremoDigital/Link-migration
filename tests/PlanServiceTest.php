<?php

declare(strict_types=1);

namespace luremo\linkmigrator\tests;

use luremo\linkmigrator\models\FieldMapping;
use luremo\linkmigrator\models\FieldPlan;
use luremo\linkmigrator\services\PlanService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlanServiceTest extends TestCase
{
    #[DataProvider('situations')]
    public function testNextStep(string $expected, array $situation): void
    {
        self::assertSame($expected, PlanService::nextStep(...$situation + [
            'isInUse' => true,
            'isSupported' => true,
            'isMapped' => false,
            'isPlaced' => false,
            'isContentVerified' => false,
            'canChangeFields' => true,
        ]));
    }

    public static function situations(): array
    {
        $prepared = ['isMapped' => true, 'isPlaced' => true, 'phase' => FieldMapping::PHASE_PREPARED];

        return [
            'new field' => [FieldPlan::STEP_PREPARE, []],
            'new field where fields are locked' => [FieldPlan::STEP_WAIT, ['canChangeFields' => false]],
            'native field was deployed' => [FieldPlan::STEP_ADOPT, ['isPlaced' => true, 'canChangeFields' => false]],
            'native field left a layout' => [FieldPlan::STEP_PREPARE, ['isPlaced' => false] + $prepared],
            'native field is in place' => [FieldPlan::STEP_CONTENT, $prepared],
            'copied with problems' => [FieldPlan::STEP_CONTENT, ['phase' => FieldMapping::PHASE_CONTENT_MIGRATED] + $prepared],
            'copied and verified' => [FieldPlan::STEP_FINALIZE, ['phase' => FieldMapping::PHASE_READY_TO_FINALIZE] + $prepared],
            'source field is back after the switch' => [FieldPlan::STEP_CONTENT, ['phase' => FieldMapping::PHASE_FINALIZED] + $prepared],
            'unsupported' => [FieldPlan::STEP_UNSUPPORTED, ['isSupported' => false]],
            'switched over' => [FieldPlan::STEP_DONE, ['isInUse' => false, 'isContentVerified' => true] + $prepared],
            'switched over, but the native field left the layouts' => [FieldPlan::STEP_MISSING, ['isInUse' => false, 'isContentVerified' => true, 'isPlaced' => false] + $prepared],
            'switched over, but another field took the handle' => [FieldPlan::STEP_MISSING, ['isInUse' => false, 'isContentVerified' => true, 'isMapped' => false] + $prepared],
            'final layout was deployed before the copy' => [FieldPlan::STEP_TOO_EARLY, ['isInUse' => false, 'isPlaced' => true]],
            'final layout was deployed with problems left' => [FieldPlan::STEP_TOO_EARLY, ['isInUse' => false, 'phase' => FieldMapping::PHASE_CONTENT_MIGRATED] + $prepared],
            'never used' => [FieldPlan::STEP_UNUSED, ['isInUse' => false]],
            'unsupported but never used' => [FieldPlan::STEP_UNUSED, ['isInUse' => false, 'isSupported' => false]],
        ];
    }
}
