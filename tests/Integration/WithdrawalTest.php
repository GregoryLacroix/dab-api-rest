<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Service\ValidationFailedException;
use App\Service\WithdrawalService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// « Renoncer au contrat ici » : déclaration enregistrée (même sans commande retrouvée), accusé de réception au client + alerte à la boutique
final class WithdrawalTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    public function testDeclarationIsLinkedToTheOrderAndAcknowledged(): void
    {
        $order = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setTotalCents(2500)
            ->setItems([['productId' => 1, 'name' => 'Galet renard', 'price' => 25, 'qty' => 1]])
            ->setStripeSessionId('cs_w')->setPaymentIntentId('pi_w')->setPaidAt(new \DateTimeImmutable())->setStatus(OrderStatus::Paid);
        $this->em->persist($order);
        $this->em->flush();

        $decl = static::getContainer()->get(WithdrawalService::class)->declare([
            'firstName' => 'Marie', 'lastName' => 'Durand', 'email' => 'MARIE@example.test', 'orderRef' => strtolower($order->getReference()),
        ], 'fr');

        self::assertSame($order->getId(), $decl->getOrder()?->getId(), 'numéro et e-mail concordants : commande reliée');
        self::assertMatchesRegularExpression('/^RET-\d{8}-[A-Z0-9]{5}$/', $decl->getReference());
        self::assertTrue($decl->toArray()['ackSent']);
        self::assertEmailCount(2); // accusé de réception + alerte boutique
    }

    public function testUnknownOrderIsStillRecorded(): void
    {
        $decl = static::getContainer()->get(WithdrawalService::class)->declare([
            'firstName' => 'Paul', 'lastName' => 'Martin', 'email' => 'paul@example.test', 'orderRef' => 'CMD-99999', 'items' => 'Le galet hibou',
        ], 'fr');
        self::assertNull($decl->getOrder());
        self::assertFalse($decl->toArray()['orderFound']);
    }

    public function testRequiredFields(): void
    {
        try {
            static::getContainer()->get(WithdrawalService::class)->declare(['email' => 'pas-un-email'], 'fr');
            self::fail('champs obligatoires manquants');
        } catch (ValidationFailedException $e) {
            self::assertEqualsCanonicalizing(['firstName', 'lastName', 'email', 'orderRef'], array_keys($e->violations));
        }
    }
}
