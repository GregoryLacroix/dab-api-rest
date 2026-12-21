<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\User;
use App\Repository\GiftCardRepository;
use App\Service\CollectionService;
use App\Service\SiteContent;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// « Ma collection » : badges enregistrés au paiement, bon d'achat seulement pour la commande qui franchit le palier
final class CollectionTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    private function paidOrder(User $user, int $qty, string $session): Order
    {
        $order = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setUser($user)->setTotalCents(2500 * $qty)
            ->setItems([['productId' => 1, 'name' => 'Galet renard', 'price' => 25, 'qty' => $qty]])
            ->setStripeSessionId($session)->setPaymentIntentId('pi_'.$session)->setPaidAt(new \DateTimeImmutable())->setStatus(OrderStatus::Paid);
        $this->em->persist($order);
        $this->em->flush();

        return $order;
    }

    public function testBadgesAndRewardAtThreshold(): void
    {
        $content = static::getContainer()->get(SiteContent::class);
        $content->update(['features' => ['collection' => true], 'collection' => ['rewards' => ['collector' => 5, 'bigCollector' => 0], 'disabled' => []]]);
        $service = static::getContainer()->get(CollectionService::class);
        $cards = static::getContainer()->get(GiftCardRepository::class);
        $marie = (new User())->setEmail('marie@example.test')->setName('Marie Durand')->setVerified(true)->setPassword('hash');
        $this->em->persist($marie);
        $this->em->flush();

        $service->onOrderPaid($this->paidOrder($marie, 4, 'cs_col1'));
        self::assertCount(0, $cards->findAll(), '4 galets : pas encore de bon');

        $view = $service->view($marie);
        self::assertSame(4, $view['pebbles']);
        $byId = array_column($view['badges'], null, 'id');
        self::assertTrue($byId['first']['earned']);
        self::assertTrue($byId['first']['new'], 'premier affichage : « Nouveau ! »');
        self::assertFalse($byId['collector']['earned']);
        self::assertSame(['promised' => 5.0], $byId['collector']['reward'], 'bon annoncé');
        self::assertArrayNotHasKey('mystery', $byId, 'option galet mystère éteinte : badge caché');
        self::assertFalse(array_column($service->view($marie)['badges'], null, 'id')['first']['new'], 'déjà vu');

        $service->onOrderPaid($this->paidOrder($marie, 1, 'cs_col2'));
        self::assertCount(1, $cards->findAll(), '5e galet : bon d’achat offert');
        self::assertSame(500, $cards->findAll()[0]->getInitialCents());

        $service->onOrderPaid($this->paidOrder($marie, 1, 'cs_col3'));
        self::assertCount(1, $cards->findAll(), 'un seul bon par palier');
        $collector = array_column($service->view($marie)['badges'], null, 'id')['collector'];
        self::assertTrue($collector['earned']);
        self::assertSame(5.0, $collector['reward']['amount']);
    }

    public function testNoRewardForBadgesAlreadyMeritedBeforeActivation(): void
    {
        $content = static::getContainer()->get(SiteContent::class);
        $marie = (new User())->setEmail('marie@example.test')->setName('Marie Durand')->setVerified(true)->setPassword('hash');
        $this->em->persist($marie);
        $this->em->flush();
        $this->paidOrder($marie, 6, 'cs_old'); // avant l'activation

        $content->update(['features' => ['collection' => true], 'collection' => ['rewards' => ['collector' => 5, 'bigCollector' => 0], 'disabled' => []]]);
        $service = static::getContainer()->get(CollectionService::class);
        $service->onOrderPaid($this->paidOrder($marie, 1, 'cs_new'));
        self::assertCount(0, static::getContainer()->get(GiftCardRepository::class)->findAll(), 'palier franchi avant : pas de bon');
        self::assertTrue(array_column($service->view($marie)['badges'], null, 'id')['collector']['earned']);
    }
}
