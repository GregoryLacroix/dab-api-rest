<?php

namespace App\Tests\Integration;

use App\Dto\OrderInput;
use App\Entity\GiftCard;
use App\Entity\OrderStatus;
use App\Entity\User;
use App\Service\OrderService;
use App\Service\ReferralService;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Parrainage : 10 % pour le filleul dès 30 € sur sa première commande, bon de 5 € pour le parrain une fois la commande payée.
final class ReferralTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
        static::getContainer()->get(SiteContent::class)->update(['features' => ['quotes' => true, 'agenda' => false, 'blog' => false, 'customerPhotos' => false, 'referral' => true]]);
    }

    public function testFriendGetsTheDiscountAndReferrerTheVoucher(): void
    {
        $referral = static::getContainer()->get(ReferralService::class);
        $orders = static::getContainer()->get(OrderService::class);
        $marie = (new User())->setEmail('marie@example.test')->setName('Marie Durand')->setVerified(true)->setPassword('hash');
        $this->em->persist($marie);
        $this->em->flush();
        $code = $referral->codeFor($marie)->getCode();
        self::assertMatchesRegularExpression('/^MARIE-[A-Z0-9]{4}$/', $code);

        $galet = $this->product('Galet', 4000, 5, 200);
        $input = static fn (string $email) => OrderInput::fromArray(['customer' => ['name' => 'Paul Martin', 'email' => $email], 'acceptTerms' => true,
            'items' => [['productId' => $galet->getId(), 'qty' => 1]], 'codes' => [$code]]);

        // Son propre code : refusé
        try {
            $orders->create($input('marie@example.test'), null);
            self::fail('Propre code accepté');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('code', $e->violations);
        }

        // Filleul : 10 % de 40 €
        $order = $orders->create($input('paul@example.test'), null)->order;
        self::assertSame(400, $order->getPromoCents());

        // Payée : bon de 5 € pour Marie, une seule fois
        $order->setPaidAt(new \DateTimeImmutable())->setStatus(OrderStatus::Paid);
        $this->em->flush();
        $referral->rewardFor($order);
        $referral->rewardFor($order);
        $cards = $this->em->getRepository(GiftCard::class)->findBy(['buyerEmail' => 'marie@example.test']);
        self::assertCount(1, $cards);
        self::assertSame(500, $cards[0]->getBalanceCents());
        self::assertSame(1, $referral->summary($marie)['referred']);

        // Deuxième commande de Paul : plus de remise de parrainage
        $this->expectException(ValidationFailedException::class);
        $orders->create($input('paul@example.test'), null);
    }
}
