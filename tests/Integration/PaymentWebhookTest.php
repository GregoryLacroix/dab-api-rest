<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\Product;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

// Webhook Stripe : signature vérifiée, commande payée une seule fois (Stripe renvoie parfois le même événement),
// paiement expiré = pièce remise en vente, remboursement = avoir + pièce remise en vente.
// Aucun appel aux serveurs de Stripe : les événements sont fabriqués et signés ici avec un faux secret.
final class PaymentWebhookTest extends WebTestCase
{
    use DatabaseHelpers;

    private const WEBHOOK_SECRET = 'whsec_test_secret';
    private const SESSION = 'cs_test_a1b2c3';

    private KernelBrowser $client;
    private array $savedEnv = [];
    private Product $galet;
    private Order $order;

    protected function setUp(): void
    {
        // Active Stripe pour ce test seulement (fausses clés : le webhook ne contacte jamais Stripe)
        $this->setEnv('STRIPE_SECRET_KEY', 'sk_test_fake');
        $this->setEnv('STRIPE_WEBHOOK_SECRET', self::WEBHOOK_SECRET);

        $this->client = static::createClient();
        $this->resetDatabase();

        // Commande « en attente » telle que OrderService la laisse avant le paiement : pièce réservée (stock 0)
        $this->galet = $this->product(stock: 0);
        $this->order = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setTotalCents(2500)
            ->setItems([['productId' => $this->galet->getId(), 'name' => $this->galet->getName(), 'price' => 25, 'qty' => 1]])
            ->setStripeSessionId(self::SESSION);
        $this->em->persist($this->order);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        parent::tearDown();
    }

    public function testCompletedPaymentMarksTheOrderPaidOnce(): void
    {
        $event = $this->sessionEvent('checkout.session.completed', ['status' => 'complete', 'payment_status' => 'paid']);

        $this->sendWebhook($event);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(2); // client (avec la facture) + atelier

        $order = $this->reload($this->order);
        self::assertSame(OrderStatus::Paid, $order->getStatus());
        self::assertNotNull($order->getPaidAt());
        self::assertSame('pi_test_123', $order->getPaymentIntentId());
        self::assertMatchesRegularExpression('/^FA-\d{4}-0001$/', (string) $order->getInvoiceNumber());
        self::assertSame('Lyon', $order->getShippingAddress()['city'] ?? null);

        // Stripe renvoie le même événement : rien ne doit se passer une deuxième fois
        $this->sendWebhook($event);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(0);
        self::assertSame(OrderStatus::Paid, $this->reload($this->order)->getStatus());
    }

    public function testExpiredPaymentPutsThePieceBackOnSale(): void
    {
        $this->sendWebhook($this->sessionEvent('checkout.session.expired', ['status' => 'expired', 'payment_status' => 'unpaid']));

        self::assertResponseIsSuccessful();
        self::assertSame(OrderStatus::Cancelled, $this->reload($this->order)->getStatus());
        self::assertSame(1, $this->stockOf($this->galet));
        self::assertEmailCount(0);
    }

    public function testFullRefundFromStripeCancelsAndIssuesACreditNote(): void
    {
        $this->sendWebhook($this->sessionEvent('checkout.session.completed', ['status' => 'complete', 'payment_status' => 'paid']));

        $this->sendWebhook(['id' => 'evt_refund', 'object' => 'event', 'type' => 'charge.refunded', 'data' => ['object' => [
            'id' => 'ch_test_1', 'object' => 'charge', 'payment_intent' => 'pi_test_123', 'refunded' => true, 'amount_refunded' => 2500,
        ]]]);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(1); // e-mail de remboursement avec l'avoir

        $order = $this->reload($this->order);
        self::assertSame(OrderStatus::Cancelled, $order->getStatus());
        self::assertNotNull($order->getRefundedAt());
        self::assertMatchesRegularExpression('/^AV-\d{4}-0001$/', (string) $order->getCreditNoteNumber());
        self::assertSame(1, $this->stockOf($this->galet), 'colis pas encore parti : la pièce est remise en vente');
    }

    public function testPartialRefundKeepsTheOrderPaid(): void
    {
        $this->sendWebhook($this->sessionEvent('checkout.session.completed', ['status' => 'complete', 'payment_status' => 'paid']));

        $this->sendWebhook(['id' => 'evt_partial', 'object' => 'event', 'type' => 'charge.refunded', 'data' => ['object' => [
            'id' => 'ch_test_1', 'object' => 'charge', 'payment_intent' => 'pi_test_123', 'refunded' => false, 'amount_refunded' => 500,
        ]]]);

        self::assertResponseIsSuccessful();
        $order = $this->reload($this->order);
        self::assertSame(OrderStatus::Paid, $order->getStatus());
        self::assertSame(0, $this->stockOf($this->galet));
        // Remboursement partiel fait depuis le tableau de bord Stripe : enregistré, avec son avoir et l'e-mail au client
        self::assertCount(1, $order->getRefunds());
        self::assertSame(500, $order->getRefunds()[0]['amountCents']);
        self::assertSame('stripe', $order->getRefunds()[0]['source']);
        self::assertMatchesRegularExpression('/^AV-\d{4}-0001$/', (string) $order->getRefunds()[0]['creditNoteNumber']);
        self::assertSame(2000, $order->getRefundableCents());
        self::assertEmailCount(1);

        // Le même événement renvoyé par Stripe ne crée pas un 2e remboursement
        $this->sendWebhook(['id' => 'evt_partial', 'object' => 'event', 'type' => 'charge.refunded', 'data' => ['object' => [
            'id' => 'ch_test_1', 'object' => 'charge', 'payment_intent' => 'pi_test_123', 'refunded' => false, 'amount_refunded' => 500,
        ]]]);
        self::assertCount(1, $this->reload($this->order)->getRefunds());
        self::assertEmailCount(0);

        // Puis le solde est remboursé : commande annulée, avoir du solde (20 €), pièce remise en vente
        $this->sendWebhook(['id' => 'evt_rest', 'object' => 'event', 'type' => 'charge.refunded', 'data' => ['object' => [
            'id' => 'ch_test_1', 'object' => 'charge', 'payment_intent' => 'pi_test_123', 'refunded' => true, 'amount_refunded' => 2500,
        ]]]);
        $order = $this->reload($this->order);
        self::assertSame(OrderStatus::Cancelled, $order->getStatus());
        self::assertSame(2000, $order->getFinalRefundCents());
        self::assertMatchesRegularExpression('/^AV-\d{4}-0002$/', (string) $order->getCreditNoteNumber());
        self::assertSame(1, $this->stockOf($this->galet));
        self::assertStringContainsString('20,00 €', (string) self::getMailerMessage(0)?->getTextBody());
    }

    public function testForgedSignatureIsRejected(): void
    {
        $payload = json_encode($this->sessionEvent('checkout.session.completed', ['status' => 'complete', 'payment_status' => 'paid']));
        $this->client->request('POST', '/api/payments/webhook', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $this->signature($payload, 'whsec_pas_le_bon'),
        ], content: $payload);

        self::assertResponseStatusCodeSame(400);
        self::assertSame(OrderStatus::Pending, $this->reload($this->order)->getStatus());
    }

    // -----------------------------------------------------------------------------------------------------------------

    private function sessionEvent(string $type, array $session): array
    {
        return ['id' => 'evt_'.md5($type), 'object' => 'event', 'type' => $type, 'data' => ['object' => $session + [
            'id' => self::SESSION,
            'object' => 'checkout.session',
            'payment_intent' => 'pi_test_123',
            'amount_total' => 2500,
            'collected_information' => ['shipping_details' => [
                'name' => 'Marie Durand',
                'address' => ['line1' => '12 rue des Galets', 'line2' => null, 'postal_code' => '69001', 'city' => 'Lyon', 'state' => null, 'country' => 'FR'],
            ]],
        ]]];
    }

    private function sendWebhook(array $event): void
    {
        $payload = json_encode($event, \JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/api/payments/webhook', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $this->signature($payload, self::WEBHOOK_SECRET),
        ], content: $payload);
    }

    /** En-tête Stripe-Signature, calculé comme le fait Stripe (HMAC SHA-256 de « horodatage.corps »). */
    private function signature(string $payload, string $secret): string
    {
        $t = time();

        return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, $secret);
    }

    private function setEnv(string $name, string $value): void
    {
        $this->savedEnv[$name] = $_ENV[$name] ?? '';
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
}
