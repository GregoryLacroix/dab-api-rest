<?php

namespace App\Tests\Integration;

use App\Entity\QuoteRequest;
use App\Entity\QuoteStatus;
use App\Service\InvoiceService;
use App\Service\QuoteService;
use App\Service\StripeGateway;
use App\Tests\Support\FakeStripeGateway;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

// Fresque sur devis : acompte payé -> facture d'acompte ; fresque terminée -> solde payé en ligne -> facture de solde.
final class QuoteInvoiceTest extends KernelTestCase
{
    use DatabaseHelpers;

    private FakeStripeGateway $stripe;
    private QuoteRequest $quote;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
        $this->stripe = new FakeStripeGateway();
        static::getContainer()->set(StripeGateway::class, $this->stripe);

        // Devis de 1 200 € avec 30 % d'acompte (360 €), envoyé au client
        $this->quote = (new QuoteRequest())
            ->setRequest('Claire Martin', 'claire@example.test', null, 'fr', 'interieur', 300, 250, 'Lyon', 'Une forêt dans la chambre', null, null, [])
            ->setQuote(120000, 30, null)->markQuoteSent(str_repeat('ab', 24));
        $this->em->persist($this->quote);
        $this->em->flush();
    }

    public function testDepositThenBalanceWithTheirInvoices(): void
    {
        $service = $this->service();
        $service->createCheckout($this->quote);
        self::assertSame(['quote' => $this->quote->getReference(), 'cents' => 36000, 'part' => 'deposit'], $this->stripe->quoteCheckouts[0]);

        $service->handleSession($this->paidSession('cs_fake_deposit_'.$this->quote->getId(), 36000));
        $quote = $this->fresh();
        self::assertSame(QuoteStatus::DepositPaid, $quote->getStatus());
        self::assertSame('FA-'.$quote->getDepositPaidAt()->format('Y').'-0001', $quote->getDepositInvoiceNumber());
        self::assertSame(['name' => 'Claire Martin', 'line1' => '3 rue des Lilas', 'line2' => null, 'postalCode' => '69003', 'city' => 'Lyon', 'state' => null, 'country' => 'FR'], $quote->getBillingAddress());
        self::assertCount(1, self::getMailerMessage(0)?->getAttachments() ?? [], 'facture d’acompte jointe');

        // Travaux en plus : le prix passe à 1 300 €, l'acompte encaissé reste 360 €
        $quote->setQuote(130000, 30, null);
        $service->requestBalance($quote, 'Merci pour votre accueil !');
        self::assertSame(QuoteStatus::BalanceDue, $quote->getStatus());
        self::assertSame(94000, $quote->balanceCents());

        $service->createCheckout($quote);
        self::assertSame(['quote' => $quote->getReference(), 'cents' => 94000, 'part' => 'balance'], $this->stripe->quoteCheckouts[1]);
        $service->handleSession($this->paidSession('cs_fake_balance_'.$quote->getId(), 94000));
        $quote = $this->fresh();
        self::assertSame(QuoteStatus::Paid, $quote->getStatus());
        self::assertSame('FA-'.$quote->getBalancePaidAt()->format('Y').'-0002', $quote->getBalanceInvoiceNumber());

        // Webhook reçu une deuxième fois : rien ne change, pas de nouvelle facture
        $service->handleSession($this->paidSession('cs_fake_balance_'.$quote->getId(), 94000));
        self::assertSame('FA-'.$quote->getBalancePaidAt()->format('Y').'-0002', $this->fresh()->getBalanceInvoiceNumber());
        self::assertStringStartsWith('%PDF', static::getContainer()->get(InvoiceService::class)->renderQuote($quote, InvoiceService::QUOTE_BALANCE));
    }

    public function testBalanceNeedsThePaidDeposit(): void
    {
        $this->expectException(ConflictHttpException::class);
        $this->service()->requestBalance($this->quote, null);
    }

    public function testNoDepositQuoteCanAskForTheWholeAmount(): void
    {
        $this->quote->setQuote(50000, 0, null);
        $this->em->flush();

        $this->service()->requestBalance($this->quote, null);
        self::assertSame(50000, $this->quote->balanceCents());
    }

    private function paidSession(string $id, int $cents): array
    {
        return [
            'id' => $id, 'status' => 'complete', 'payment_status' => 'paid', 'amount_total' => $cents, 'payment_intent' => 'pi_'.$id,
            'customer_details' => ['name' => 'Claire Martin', 'address' => ['line1' => '3 rue des Lilas', 'line2' => null, 'postal_code' => '69003', 'city' => 'Lyon', 'state' => null, 'country' => 'FR']],
        ];
    }

    private function fresh(): QuoteRequest
    {
        $this->em->clear();

        return $this->em->find(QuoteRequest::class, $this->quote->getId());
    }

    private function service(): QuoteService
    {
        return static::getContainer()->get(QuoteService::class);
    }
}
