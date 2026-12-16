<?php

namespace App\Tests\Integration;

use App\Dto\OrderInput;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\PromoCode;
use App\Service\OrderService;
use App\Service\ValidationFailedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

// Création d'une commande (sans Stripe : STRIPE_SECRET_KEY est vide dans .env.test).
// Ce qui compte : les montants viennent de la base, et une commande refusée ne laisse aucune trace (stock, code promo).
final class OrderServiceTest extends KernelTestCase
{
    use DatabaseHelpers;

    private OrderService $orders;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
        $this->orders = static::getContainer()->get(OrderService::class);
    }

    private function input(array $items, array $codes = []): OrderInput
    {
        return OrderInput::fromArray([
            'customer' => ['name' => 'Marie Durand', 'email' => 'Marie@Example.test'],
            'items' => $items,
            'codes' => $codes,
            'acceptTerms' => true,
            'country' => 'FR',
        ]);
    }

    public function testPricesComeFromTheDatabaseNotFromTheBrowser(): void
    {
        $a = $this->product(name: 'Galet A', priceCents: 2500);
        $b = $this->product(name: 'Galet B', priceCents: 1850);

        // Un navigateur malveillant envoie un prix : il doit être ignoré
        $placed = $this->orders->create($this->input([
            ['productId' => $a->getId(), 'qty' => 1, 'price' => 0.01],
            ['productId' => $b->getId(), 'qty' => 1, 'price' => 0.01],
        ]), null);

        $order = $this->reload($placed->order);
        self::assertSame(4350, $order->getTotalCents());
        self::assertSame(OrderStatus::Pending, $order->getStatus());
        self::assertSame('marie@example.test', $order->getCustomerEmail());
        self::assertSame(0, $this->stockOf($a));
        self::assertSame(0, $this->stockOf($b));
        self::assertEmailCount(1); // confirmation de commande (sans Stripe, elle part tout de suite)
    }

    public function testPromoCodeIsAppliedAndCounted(): void
    {
        $galet = $this->product(priceCents: 3000);
        $promo = (new PromoCode())->setCode('BIENVENUE10')->setKind(PromoCode::PERCENT)->setValue(10)->setMaxUses(1);
        $this->em->persist($promo);
        $this->em->flush();

        $placed = $this->orders->create($this->input([['productId' => $galet->getId(), 'qty' => 1]], ['bienvenue10']), null);

        $order = $this->reload($placed->order);
        self::assertSame(2700, $order->getTotalCents());
        self::assertSame('BIENVENUE10', $order->getPromoCode());
        self::assertSame(300, $order->getPromoCents());
        self::assertSame(1, $this->em->find(PromoCode::class, $promo->getId())->getUsedCount());
    }

    public function testRefusedOrderLeavesNoTrace(): void
    {
        $available = $this->product(name: 'Galet disponible', priceCents: 2000, stock: 1);
        $sold = $this->product(name: 'Galet vendu', priceCents: 2000, stock: 0);
        $promo = (new PromoCode())->setCode('ATELIER')->setKind(PromoCode::FIXED)->setValue(500);
        $this->em->persist($promo);
        $this->em->flush();

        try {
            $this->orders->create($this->input([
                ['productId' => $available->getId(), 'qty' => 1],
                ['productId' => $sold->getId(), 'qty' => 1],
            ], ['ATELIER']), null);
            self::fail('La commande aurait dû être refusée (pièce vendue).');
        } catch (ConflictHttpException) {
        }

        // Tout ou rien : la pièce disponible n'est pas restée réservée, le code n'est pas consommé, aucune commande enregistrée
        self::assertSame(1, $this->stockOf($available));
        self::assertSame(0, $this->orderCount());
        $this->em->clear();
        self::assertSame(0, $this->em->find(PromoCode::class, $promo->getId())->getUsedCount());
        self::assertEmailCount(0);
    }

    public function testPromoCodeWithNoUsesLeftIsRefused(): void
    {
        $first = $this->product(name: 'Galet 1');
        $second = $this->product(name: 'Galet 2');
        $promo = (new PromoCode())->setCode('UNEFOIS')->setKind(PromoCode::PERCENT)->setValue(20)->setMaxUses(1);
        $this->em->persist($promo);
        $this->em->flush();

        $this->orders->create($this->input([['productId' => $first->getId(), 'qty' => 1]], ['UNEFOIS']), null);

        try {
            $this->orders->create($this->input([['productId' => $second->getId(), 'qty' => 1]], ['UNEFOIS']), null);
            self::fail('Le code ne devait servir qu’une fois.');
        } catch (ValidationFailedException $e) {
            self::assertSame(['code' => 'Ce code a atteint son nombre maximal d’utilisations.'], $e->violations);
        }
        self::assertSame(1, $this->stockOf($second), 'la seconde commande refusée ne doit pas garder la pièce');
        self::assertSame(1, $this->orderCount());
    }

    public function testUnpublishedProductCannotBeOrdered(): void
    {
        $draft = $this->product();
        $draft->setPublished(false);
        $this->em->flush();

        try {
            $this->orders->create($this->input([['productId' => $draft->getId(), 'qty' => 1]]), null);
            self::fail('Un brouillon ne doit pas pouvoir être commandé.');
        } catch (ValidationFailedException $e) {
            self::assertSame(['items.0.productId' => 'Ce produit n’est plus disponible.'], $e->violations);
        }
        self::assertSame(1, $this->stockOf($draft));
    }

    public function testRelayPointOrderUsesTheRelayPriceAndKeepsThePoint(): void
    {
        static::getContainer()->get(\App\Service\ShippingService::class)->update([
            'enabled' => true, 'zones' => \App\Service\ShippingService::DEFAULTS['zones'],
            'methods' => ['relay' => ['enabled' => true]],
        ]);
        $galet = $this->product('Galet', 2000, 1, 200);
        $base = ['customer' => ['name' => 'Marie Durand', 'email' => 'marie@example.test'], 'acceptTerms' => true, 'country' => 'FR',
            'items' => [['productId' => $galet->getId(), 'qty' => 1]], 'shippingMethod' => 'relay'];

        // Sans point relais : refusé
        try {
            $this->orders->create(OrderInput::fromArray($base), null);
            self::fail('Point relais manquant accepté');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('relayPoint', $e->violations);
        }

        $point = ['id' => '066974', 'name' => 'Tabac de la Gare', 'address' => '2 rue de la Gare', 'postalCode' => '69003', 'city' => 'Lyon', 'country' => 'FR'];
        $order = $this->reload($this->orders->create(OrderInput::fromArray($base + ['relayPoint' => $point]), null)->order);
        self::assertSame('relay', $order->getShippingMethod());
        self::assertSame(450, $order->getShippingCents()); // 200 g + 50 g d'emballage : tranche relais « jusqu'à 500 g »
        self::assertSame($point, $order->getRelayPoint());
        self::assertSame(2450, $order->getTotalCents());
    }
}
