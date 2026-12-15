<?php

namespace App\Tests\Support;

use App\Entity\Order;
use App\Entity\QuoteRequest;
use App\Service\StripeGateway;

// Passerelle Stripe de test : note les remboursements demandés au lieu d'appeler Stripe.
final class FakeStripeGateway extends StripeGateway
{
    /** @var list<array{order: string, amount: ?int, refundId: ?int}> */
    public array $refunds = [];
    public bool $fail = false;

    public function __construct()
    {
        parent::__construct('sk_test_fake', 'whsec_test', 'FR', '', 'http://localhost');
    }

    /** @var list<string> pages de paiement « créées » (références de commande) */
    public array $checkouts = [];

    public function createCheckoutSession(Order $order, string $lang = 'fr'): array
    {
        $this->checkouts[] = $order->getReference();

        return ['id' => 'cs_fake_'.$order->getId(), 'url' => 'https://checkout.stripe.test/'.$order->getReference()];
    }

    /** @var list<array{quote: string, cents: int, part: string}> pages de paiement de devis « créées » */
    public array $quoteCheckouts = [];

    public function createQuoteDeposit(QuoteRequest $quote, int $cents, string $part = 'deposit'): array
    {
        $this->quoteCheckouts[] = ['quote' => $quote->getReference(), 'cents' => $cents, 'part' => $part];

        return ['id' => 'cs_fake_'.$part.'_'.$quote->getId(), 'url' => 'https://checkout.stripe.test/'.$quote->getReference()];
    }

    public function refund(Order $order, ?int $amountCents = null, ?int $refundId = null): string
    {
        if ($this->fail) {
            throw new \RuntimeException('Carte expirée (simulation)');
        }
        $this->refunds[] = ['order' => $order->getReference(), 'amount' => $amountCents, 'refundId' => $refundId];

        return 're_test_'.\count($this->refunds);
    }
}
