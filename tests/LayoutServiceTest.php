<?php

declare(strict_types=1);

namespace luremo\linkmigrator\tests;

use luremo\linkmigrator\services\LayoutService;
use PHPUnit\Framework\TestCase;

final class LayoutServiceTest extends TestCase
{
    public function testFindsALayoutAnywhereInTheProjectConfig(): void
    {
        $config = [
            'dateModified' => 1,
            'users' => ['fieldLayouts' => ['user-layout' => ['tabs' => []]]],
            'entryTypes' => ['type-uid' => ['name' => 'Page', 'fieldLayouts' => ['page-layout' => ['tabs' => []]]]],
        ];

        self::assertSame('users.fieldLayouts.user-layout', LayoutService::findLayoutPath($config, 'user-layout'));
        self::assertSame(
            'entryTypes.type-uid.fieldLayouts.page-layout',
            LayoutService::findLayoutPath($config, 'page-layout'),
        );
        self::assertNull(LayoutService::findLayoutPath($config, 'database-only-layout'));
    }
}
