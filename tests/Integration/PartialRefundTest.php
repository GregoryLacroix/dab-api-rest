<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\Product;
use App\Service\PaymentService;
use App\Service\StripeGateway;
use App\Service\ValidationFailedException;
use App\Tests\Support\FakeStripeGateway;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Remboursements depuis le back-office : partiels (articles et/ou autre montant) puis solde. Stripe est simulé.
final class PartialRefundTest extends KernelTestCase
{
    use DatabaseHelpers;

    private FakeStripeGateway $stripe;
    private Product $a;
    private Product $b;
    private Order $order;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
        $this->stripe = new FakeStripeGateway();
        static::getContainer()->set(StripeGateway::class, $this->stripe);

        // Commande payée : 1 × A (25 €) + 2 × B (18 €) + 4,95 € de port = 65,95 € ; pièces réservées (stock 0)
        $this->a = $this->product(name: 'Galet A', priceCents: 2500, stock: 0);
        $this->b = $this->product(name: 'Galet B', priceCents: 1800, stock: 0);
        $this->order = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setTotalCents(6595)
            ->setItems([
                ['productId' => $this->a->getId(), 'name' => 'Galet A', 'price' => 25, 'qty' => 1],
                ['productId' => $this->b->getId(), 'name' => 'Galet B', 'price' => 18, 'qty' => 2],
            ])
            ->setShippingCost(495, 'FR')->setStripeSessionId('cs_test_1')->setPaymentIntentId('pi_test_1')
            ->setStatus(OrderStatus::Paid)->setPaidAt(new \DateTimeImmutable());
        $this->em->persist($this->order);
        $this->em->flush();
    }

    public function testRefundOneItemAndPutItBackOnSale(): void
    {
        $this->payments()->refund($this->order, ['items' => [['index' => 1, 'qty' => 1]], 'restock' => true]);

        self::assertSame([['order' => $this->order->getReference(), 'amount' => 1800, 'refundId' => 1]], $this->stripe->refunds);
        $order = $this->reload($this->order);
        self::assertSame(OrderStatus::Paid, $order->getStatus(), 'un remboursement partiel ne change pas le statut');
        $refund = $order->getRefunds()[0];
        self::assertSame('done', $refund['status']);
        self::assertSame('re_test_1', $refund['stripeRefundId']);
        self::assertMatchesRegularExpression('/^AV-\d{4}-0001$/', (string) $refund['creditNoteNumber']);
        self::assertSame(4795, $order->getRefundableCents());
        self::assertSame(1, $this->stockOf($this->b));
        self::assertSame(0, $this->stockOf($this->a));
        self::assertEmailCount(1);
        self::assertSame('Remboursement partiel de votre commande '.$order->getReference(), self::getMailerMessage(0)?->getSubject());
    }

    public function testRefundShippingOnly(): void
    {
        $this->payments()->refund($this->order, ['other' => 4.95, 'reason' => 'Frais de port offerts', 'restock' => true]);

        self::assertSame(495, $this->stripe->refunds[0]['amount']);
        $refund = $this->reload($this->order)->getRefunds()[0];
        self::assertSame(495, $refund['otherCents']);
        self::assertSame('Frais de port offerts', $refund['reason']);
        self::assertFalse($refund['restocked'], 'aucun article : rien à remettre en stock');
    }

    public function testCannotRefundMoreThanWhatIsLeft(): void
    {
        $this->expectRefused(['other' => 100], 'other');
    }

    public function testCannotRefundMoreItemsThanOrdered(): void
    {
        $this->expectRefused(['items' => [['index' => 1, 'qty' => 3]]], 'items.0');
    }

    public function testNothingChosen(): void
    {
        $this->expectRefused(['items' => [], 'other' => 0], 'other');
    }

    public function testStripeFailureLeavesNoTrace(): void
    {
        $this->stripe->fail = true;

        try {
            $this->payments()->refund($this->order, ['items' => [['index' => 0, 'qty' => 1]]]);
            self::fail('Le refus de Stripe doit être signalé.');
        } catch (HttpException $e) {
            self::assertSame(502, $e->getStatusCode());
        }
        self::assertSame([], $this->reload($this->order)->getRefunds());
        self::assertEmailCount(0);
    }

    public function testRefundTheRestAfterAPartialRefund(): void
    {
        $this->payments()->refund($this->order, ['items' => [['index' => 1, 'qty' => 1]], 'restock' => true]);
        $this->payments()->refund($this->reload($this->order)); // « tout ce qui reste »

        self::assertSame(4795, $this->stripe->refunds[1]['amount'], 'seul le solde est remboursé');
        $order = $this->reload($this->order);
        self::assertSame(OrderStatus::Cancelled, $order->getStatus());
        self::assertSame(0, $order->getRefundableCents());
        // La pièce B déjà remise en stock ne l'est pas une 2e fois
        self::assertSame(1, $this->stockOf($this->a));
        self::assertSame(2, $this->stockOf($this->b));
    }

    public function testPartialRefundOfEverythingLeftIsAFullRefund(): void
    {
        $this->payments()->refund($this->order, ['items' => [['index' => 0, 'qty' => 1], ['index' => 1, 'qty' => 2]], 'other' => 4.95]);

        self::assertNull($this->stripe->refunds[0]['amount'], 'remboursement total classique');
        self::assertSame(OrderStatus::Cancelled, $this->reload($this->order)->getStatus());
    }

    // -----------------------------------------------------------------------------------------------------------------

    private function payments(): PaymentService
    {
        return static::getContainer()->get(PaymentService::class);
    }

    private function expectRefused(array $request, string $field): void
    {
        try {
            $this->payments()->refund($this->order, $request);
            self::fail('La demande aurait dû être refusée.');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey($field, $e->violations);
        }
        self::assertSame([], $this->stripe->refunds, 'Stripe ne doit pas être appelé');
        self::assertSame([], $this->reload($this->order)->getRefunds());
    }
}
