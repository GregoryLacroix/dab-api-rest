<?php

namespace App\Tests\Unit;

use App\Entity\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Les montants sont stockés en centimes et exposés en euros au React : la conversion ne doit jamais perdre un centime.
final class MoneyTest extends TestCase
{
    public static function amounts(): iterable
    {
        yield 'euros ronds' => [2800, 28];
        yield 'avec centimes' => [2450, 24.5];
        yield 'un centime' => [1, 0.01];
        yield 'zéro' => [0, 0];
    }

    #[DataProvider('amounts')]
    public function testFromCentsGivesTheReactShape(int $cents, int|float $euros): void
    {
        self::assertSame($euros, Money::fromCents($cents));
    }

    #[DataProvider('amounts')]
    public function testRoundTrip(int $cents): void
    {
        self::assertSame($cents, Money::toCents(Money::fromCents($cents)));
    }

    public function testToCentsAvoidsFloatingPointTraps(): void
    {
        // 0,1 + 0,2 = 0,30000000000000004 en virgule flottante : on doit quand même obtenir 30 centimes
        self::assertSame(30, Money::toCents(0.1 + 0.2));
        self::assertSame(1999, Money::toCents('19.99'));
        self::assertSame(1999, Money::toCents(19.99));
        self::assertSame(495, Money::toCents(4.95));
    }
}
