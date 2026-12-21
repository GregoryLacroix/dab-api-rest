<?php

namespace App\Tests\Unit;

use App\Service\CollectionService;
use PHPUnit\Framework\TestCase;

// « Ma collection » : calcul des badges à partir des faits du client (sans base de données)
final class CollectionBadgesTest extends TestCase
{
    public function testNewCustomerHasNothingYet(): void
    {
        $b = CollectionService::evaluate([]);
        self::assertSame(array_keys(CollectionService::BADGES), array_keys($b));
        self::assertSame([], array_keys(array_filter($b, static fn (array $x) => $x['earned'])));
        self::assertSame(['earned' => false, 'current' => 0, 'target' => 5], $b['collector']);
    }

    public function testPebbleTiers(): void
    {
        $b = CollectionService::evaluate(['pebbles' => 7]);
        self::assertTrue($b['first']['earned']);
        self::assertTrue($b['collector']['earned']);
        self::assertFalse($b['bigCollector']['earned']);
        self::assertSame(7, $b['bigCollector']['current'], 'progression : 7 / 10');
        self::assertSame(5, $b['collector']['current'], 'plafonnée à l’objectif');
    }

    public function testFlagsAndCounts(): void
    {
        $b = CollectionService::evaluate(['orders' => 3, 'gift' => true, 'review' => false, 'referred' => 2]);
        self::assertTrue($b['loyal']['earned']);
        self::assertTrue($b['generous']['earned']);
        self::assertFalse($b['critic']['earned']);
        self::assertTrue($b['sponsor']['earned']);
    }

    public function testOnlyRequestedBadges(): void
    {
        self::assertSame(['first', 'critic'], array_keys(CollectionService::evaluate(['pebbles' => 1], ['first', 'critic'])));
    }

    public function testRewardableBadgesExist(): void
    {
        foreach (CollectionService::REWARDABLE as $id) {
            self::assertArrayHasKey($id, CollectionService::BADGES);
        }
    }
}
