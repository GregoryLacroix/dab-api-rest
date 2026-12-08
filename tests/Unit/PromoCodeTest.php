<?php

namespace App\Tests\Unit;

use App\Entity\PromoCode;
use PHPUnit\Framework\TestCase;

final class PromoCodeTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-07 12:00:00', new \DateTimeZone('UTC'));
    }

    public function testCodeIsNormalized(): void
    {
        self::assertSame('BIENVENUE10', (new PromoCode())->setCode(' bien venue10 ')->getCode());
    }

    public function testPercentDiscountIsRoundedDown(): void
    {
        $promo = (new PromoCode())->setKind(PromoCode::PERCENT)->setValue(15);

        self::assertSame(375, $promo->discountFor(2500)); // 15 % de 25 €
        self::assertSame(149, $promo->discountFor(999));  // 149,85 centimes : jamais arrondi en faveur du client au-delà du centime
    }

    public function testFixedDiscountNeverExceedsTheItems(): void
    {
        $promo = (new PromoCode())->setKind(PromoCode::FIXED)->setValue(1000);

        self::assertSame(1000, $promo->discountFor(3000));
        self::assertSame(800, $promo->discountFor(800));
    }

    public function testValidCodeHasNoProblem(): void
    {
        self::assertNull((new PromoCode())->problem(1000, $this->now));
    }

    public function testInactiveCode(): void
    {
        self::assertSame('Ce code n’est plus valable.', (new PromoCode())->setActive(false)->problem(1000, $this->now));
    }

    public function testValidityDates(): void
    {
        $notYet = (new PromoCode())->setStartsAt($this->now->modify('+1 day'));
        $expired = (new PromoCode())->setEndsAt($this->now->modify('-1 second'));

        self::assertSame('Ce code n’est pas encore valable.', $notYet->problem(1000, $this->now));
        self::assertSame('Ce code a expiré.', $expired->problem(1000, $this->now));
    }

    public function testMinimumOrder(): void
    {
        $promo = (new PromoCode())->setMinOrderCents(3000);

        self::assertStringContainsString('30,00 €', (string) $promo->problem(2999, $this->now));
        self::assertNull($promo->problem(3000, $this->now));
    }

    public function testMaxUsesReached(): void
    {
        $promo = (new PromoCode())->setMaxUses(0);

        self::assertSame('Ce code a atteint son nombre maximal d’utilisations.', $promo->problem(1000, $this->now));
    }
}
