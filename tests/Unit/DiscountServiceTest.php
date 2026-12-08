<?php

namespace App\Tests\Unit;

use App\Entity\PromoCode;
use App\Repository\GiftCardRepository;
use App\Repository\OrderRepository;
use App\Repository\PromoCodeRepository;
use App\Service\DiscountService;
use App\Service\StripeGateway;
use App\Service\ValidationFailedException;
use PHPUnit\Framework\TestCase;

// Codes promo au panier : refus clairs, et toujours au moins 0,50 € à payer quand Stripe est actif.
final class DiscountServiceTest extends TestCase
{
    private function service(?PromoCode $promo, bool $stripe = true, int $previousUses = 0): DiscountService
    {
        $promos = $this->createStub(PromoCodeRepository::class);
        $promos->method('findByCode')->willReturn($promo);
        $orders = $this->createStub(OrderRepository::class);
        $orders->method('countWithPromo')->willReturn($previousUses);
        $gifts = $this->createStub(GiftCardRepository::class);
        $gifts->method('findByCode')->willReturn(null);

        // Vraie passerelle : elle ne contacte Stripe qu'à la création d'un paiement, jamais ici
        $gateway = new StripeGateway($stripe ? 'sk_test_fake' : '', '', 'FR', '', 'http://localhost');

        return new DiscountService($promos, $gifts, $orders, $gateway);
    }

    private static function percent(int $value): PromoCode
    {
        return (new PromoCode())->setCode('PROMO')->setKind(PromoCode::PERCENT)->setValue($value);
    }

    public function testNoCodeNoDiscount(): void
    {
        $r = $this->service(null)->evaluate([], 2500);

        self::assertSame(0, $r['promoCents']);
        self::assertSame(0, $r['giftCents']);
    }

    public function testPercentCode(): void
    {
        $r = $this->service(self::percent(10))->evaluate(['promo'], 2500);

        self::assertSame(250, $r['promoCents']);
    }

    public function testAlwaysLeavesTheStripeMinimumToPay(): void
    {
        $r = $this->service(self::percent(100))->evaluate(['PROMO'], 2500);

        self::assertSame(2500 - StripeGateway::MIN_CENTS, $r['promoCents']);
    }

    public function testCanBeFreeWithoutOnlinePayment(): void
    {
        $r = $this->service(self::percent(100), stripe: false)->evaluate(['PROMO'], 2500);

        self::assertSame(2500, $r['promoCents']);
    }

    public function testUnknownCode(): void
    {
        $this->assertRefused($this->service(null), ['NIMPORTEQUOI'], 'Ce code n’existe pas.');
    }

    public function testOnlyOnePromoCode(): void
    {
        $this->assertRefused($this->service(self::percent(10)), ['A', 'B'], 'Un seul code promo peut être utilisé par commande.');
    }

    public function testOnePerCustomer(): void
    {
        $promo = self::percent(10)->setOnePerCustomer(true);

        $this->assertRefused($this->service($promo, previousUses: 1), ['PROMO'], 'Ce code a déjà été utilisé avec cette adresse e-mail.', 'marie@example.test');
        self::assertSame(250, $this->service($promo, previousUses: 0)->evaluate(['PROMO'], 2500, 'marie@example.test')['promoCents']);
    }

    public function testExpiredCodeIsRefusedWithItsReason(): void
    {
        $promo = self::percent(10)->setEndsAt(new \DateTimeImmutable('-1 day'));

        $this->assertRefused($this->service($promo), ['PROMO'], 'Ce code a expiré.');
    }

    private function assertRefused(DiscountService $service, array $codes, string $message, string $email = ''): void
    {
        try {
            $service->evaluate($codes, 2500, $email);
            self::fail('Le code aurait dû être refusé.');
        } catch (ValidationFailedException $e) {
            self::assertSame(['code' => $message], $e->violations);
        }
    }
}
