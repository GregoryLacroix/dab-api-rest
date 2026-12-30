<?php

namespace App\Tests\Unit;

use App\Service\OrderService;
use PHPUnit\Framework\TestCase;

// « Mon prénom en galets » : le serveur nettoie et compte les galets comme le site (services/nameStones.js)
final class NameStonesTextTest extends TestCase
{
    public function testTextIsCleanedLikeTheSite(): void
    {
        self::assertSame('LÉA', OrderService::lettersText('  léa '));
        self::assertSame('TOM ♥ INÈS', OrderService::lettersText('tom <3   inès'));
        self::assertSame("MARIE-LOU D'ARC", OrderService::lettersText('Marie-Lou d’Arc!?'));
        self::assertSame('', OrderService::lettersText('<<>>'));
    }

    public function testOnePebblePerLetterDigitHeartOrAmpersand(): void
    {
        self::assertSame(3, OrderService::lettersCount('LÉA'));
        self::assertSame(8, OrderService::lettersCount('TOM ♥ INÈS'));
        self::assertSame(8, OrderService::lettersCount("MARIE-LOU"));
        self::assertSame(5, OrderService::lettersCount('A & B 12'));
        self::assertSame(0, OrderService::lettersCount("- '"));
    }
}
