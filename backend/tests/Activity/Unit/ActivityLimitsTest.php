<?php

declare(strict_types=1);

namespace App\Tests\Activity\Unit;

use App\Domain\Activity\ActivityLimits;
use PHPUnit\Framework\TestCase;

final class ActivityLimitsTest extends TestCase
{
    public function testTwentyActivitiesPerAccount(): void
    {
        self::assertTrue(ActivityLimits::canCreate(19));
        self::assertFalse(ActivityLimits::canCreate(20));
    }

    public function testTenCoHostsBesidesTheFirstHost(): void
    {
        self::assertTrue(ActivityLimits::canAddHost(10));
        self::assertFalse(ActivityLimits::canAddHost(11));
    }

    public function testTheLastHostStays(): void
    {
        self::assertTrue(ActivityLimits::canRemoveHost(2));
        self::assertFalse(ActivityLimits::canRemoveHost(1));
    }
}
