<?php

namespace App\Service;

use App\Entity\GiftCard;
use App\Entity\Money;
use App\Entity\Order;
use App\Entity\QuoteRequest;
use Stripe\Event;
use Stripe\StripeClient;
use Stripe\Webhook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Seul point de contact avec Stripe (le reste de l'application ne connaît pas le SDK).
// Paiement par Stripe Checkout (page de paiement hébergée par Stripe) : aucune donnée bancaire ne passe par ce site ni par l'API.
class StripeGateway
{
    // Montant minimum accepté par Stripe pour un paiement en euros
    public const MIN_CENTS = 50;

    // Adresses du site React après le paiement, par langue (miroir de src/i18n/routes.js côté React)
    private const RETURN_PATHS = [
        'fr' => ['success' => '/commande', 'cancel' => '/panier'],
        'en' => ['success' => '/en/order', 'cancel' => '/en/cart'],
    ];

    private ?StripeClient $client = null;

    public function __construct(
        #[Autowire('%env(STRIPE_SECRET_KEY)%')] private readonly string $secretKey,
        #[Autowire('%env(STRIPE_WEBHOOK_SECRET)%')] private readonly string $webhookSecret,
        #[Autowire('%env(STRIPE_SHIPPING_COUNTRIES)%')] private readonly string $shippingCountries,
        #[Autowire('%env(STRIPE_SHIPPING_RATE_ID)%')] private readonly string $shippingRateId,
        #[Autowire('%env(FRONTEND_URL)%')] private readonly string $frontendUrl,
    ) {
    }

    /** Sans clé secrète, le paiement en ligne est désactivé : les commandes sont enregistrées comme avant. */
    public function isEnabled(): bool
    {
        return trim($this->secretKey) !== '';
    }

    public function hasWebhookSecret(): bool
    {
        return trim($this->webhookSecret) !== '';
    }

    /**
     * Crée la page de paiement. Les montants viennent de la commande (donc de la base), jamais du navigateur.
     *
     * @return array{id: string, url: string}
     */
    public function createCheckoutSession(Order $order, string $locale): array
    {
        $lang = $locale === 'en' ? 'en' : 'fr';
        $base = rtrim($this->frontendUrl, '/');

        $lines = [];
        foreach ($order->getItems() as $item) {
            $productData = ['name' => (string) $item['name']];
            $summary = trim((string) ($item['custom']['summary'] ?? ''));
            if ($summary !== '') {
                $productData['description'] = mb_substr($summary, 0, 300); // options choisies (texte, couleur) visibles sur la page de paiement
            }
            $lines[] = [
                'quantity' => (int) $item['qty'],
                'price_data' => [
                    'currency' => 'eur',
                    'unit_amount' => Money::toCents($item['price']),
                    'product_data' => $productData,
                ],
            ];
        }
        if ($order->hasGiftWrap() && $order->getGiftWrapCents() > 0) {
            $lines[] = [
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'eur',
                    'unit_amount' => $order->getGiftWrapCents(),
                    'product_data' => ['name' => $lang === 'en' ? 'Gift wrapping' : 'Emballage cadeau'],
                ],
            ];
        }

        $countries = array_values(array_filter(array_map(
            static fn (string $c) => strtoupper(trim($c)),
            explode(',', $this->shippingCountries),
        )));

        $params = [
            'mode' => 'payment',
            'client_reference_id' => $order->getReference(),
            'customer_email' => $order->getCustomerEmail(),
            'locale' => $lang,
            'line_items' => $lines,
            // {CHECKOUT_SESSION_ID} est remplacé par Stripe (ne pas l'encoder)
            'success_url' => $base.self::RETURN_PATHS[$lang]['success'].'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $base.self::RETURN_PATHS[$lang]['cancel'].'?cancelled=1',
            // Durée de vie de la page de paiement : 31 minutes (minimum accepté par Stripe : 30). Ensuite la commande est annulée.
            'expires_at' => time() + 31 * 60,
            'billing_address_collection' => 'auto',
            'metadata' => ['order_ref' => $order->getReference(), 'order_id' => (string) $order->getId()],
            'payment_intent_data' => [
                'description' => 'Les galets d’Ambre – '.$order->getReference(),
                'metadata' => ['order_ref' => $order->getReference(), 'order_id' => (string) $order->getId()],
            ],
        ];
        if ($order->getShippingCountry() !== null) {
            // Frais de port calculés par le site : un seul tarif, pour le pays et le mode choisis au panier
            $free = $order->getShippingCents() === 0;
            $en = $lang === 'en';
            $relay = $order->getRelayPoint();
            if ($order->isRelay() && $relay !== null) {
                // Point relais : pas d'adresse de livraison à saisir ; le téléphone sert à Mondial Relay pour prévenir de l'arrivée du colis
                $params['phone_number_collection'] = ['enabled' => true];
                $name = ($en ? 'Pick-up point: ' : 'Point relais : ').$relay['name'].', '.$relay['city'];
            } else {
                $params['shipping_address_collection'] = ['allowed_countries' => [$order->getShippingCountry()]];
                $name = match ($order->getShippingMethod()) {
                    'letter' => $en ? 'Tracked letter (La Poste)' : 'Lettre suivie La Poste',
                    default => $en ? 'Home delivery' : 'Livraison à domicile',
                };
            }
            $params['shipping_options'] = [['shipping_rate_data' => [
                'type' => 'fixed_amount',
                'fixed_amount' => ['amount' => $order->getShippingCents(), 'currency' => 'eur'],
                'display_name' => mb_substr(($free ? ($en ? 'Free – ' : 'Offerte – ') : '').$name, 0, 100),
            ]]];
        } elseif ($countries !== [] && !$order->isWorkshop()) {
            // (réservation d'atelier : rien à expédier, pas d'adresse de livraison)
            // Produits physiques : Stripe demande l'adresse de livraison (renvoyée ensuite dans le webhook)
            $params['shipping_address_collection'] = ['allowed_countries' => $countries];
        }
        if ($order->getShippingCountry() === null && trim($this->shippingRateId) !== '' && !$order->isWorkshop()) {
            $params['shipping_options'] = [['shipping_rate' => trim($this->shippingRateId)]];
        }
        if ($order->getDiscountCents() > 0) {
            // Remise (code promo + carte cadeau) : un coupon Stripe à usage unique, du montant exact calculé par le serveur
            $coupon = $this->client()->coupons->create([
                'amount_off' => $order->getDiscountCents(),
                'currency' => 'eur',
                'duration' => 'once',
                'max_redemptions' => 1,
                'name' => mb_substr($lang === 'en' ? 'Discount' : 'Remise', 0, 40),
                'metadata' => ['order_ref' => $order->getReference()],
            ], ['idempotency_key' => 'coupon-order-'.$order->getId()]);
            $params['discounts'] = [['coupon' => $coupon->id]];
        }

        // La clé d'idempotence évite de créer deux pages de paiement si la requête est rejouée
        $session = $this->client()->checkout->sessions->create($params, ['idempotency_key' => 'checkout-order-'.$order->getId()]);

        return ['id' => (string) $session->id, 'url' => (string) $session->url];
    }

    /**
     * Page de paiement de l'achat d'une carte cadeau (pas de livraison : le code part par e-mail).
     *
     * @return array{id: string, url: string}
     */
    public function createGiftCardCheckout(GiftCard $card): array
    {
        $lang = $card->getLang();
        $base = rtrim($this->frontendUrl, '/');
        $page = $base.($lang === 'en' ? '/en/gift-card' : '/carte-cadeau');
        $meta = ['gift_card_id' => (string) $card->getId()];

        $params = [
            'mode' => 'payment',
            'customer_email' => $card->getBuyerEmail(),
            'locale' => $lang,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'eur',
                    'unit_amount' => $card->getInitialCents(),
                    'product_data' => ['name' => $lang === 'en' ? 'Gift card – Les galets d’Ambre' : 'Carte cadeau – Les galets d’Ambre'],
                ],
            ]],
            'success_url' => $page.'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $page.'?cancelled=1',
            'expires_at' => time() + 31 * 60,
            'metadata' => $meta,
            'payment_intent_data' => ['description' => 'Les galets d’Ambre – carte cadeau', 'metadata' => $meta],
        ];

        $session = $this->client()->checkout->sessions->create($params, ['idempotency_key' => 'giftcard-'.$card->getId()]);

        return ['id' => (string) $session->id, 'url' => (string) $session->url];
    }

    /**
     * Page de paiement de l'ACOMPTE d'un devis de fresque (le montant vient de la base). Pas d'adresse de livraison à demander.
     *
     * @return array{id: string, url: string}
     */
    public function createQuoteDeposit(QuoteRequest $quote, int $cents, string $part = 'deposit'): array
    {
        $lang = $quote->getLang() === 'en' ? 'en' : 'fr';
        $balance = $part === 'balance';
        $page = rtrim($this->frontendUrl, '/').($lang === 'en' ? '/en/quote/' : '/devis/').$quote->getPayToken();
        $meta = ['quote_ref' => $quote->getReference(), 'quote_id' => (string) $quote->getId(), 'quote_part' => $balance ? 'balance' : 'deposit'];
        $name = $balance ? ($lang === 'en' ? 'Balance – mural ' : 'Solde – fresque murale ') : ($lang === 'en' ? 'Deposit – mural ' : 'Acompte – fresque murale ');

        $params = [
            'mode' => 'payment',
            'client_reference_id' => $quote->getReference(),
            'customer_email' => $quote->getEmail(),
            'locale' => $lang,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'eur',
                    'unit_amount' => $cents,
                    'product_data' => ['name' => $name.$quote->getReference()],
                ],
            ]],
            'success_url' => $page.'?paid=1',
            'cancel_url' => $page,
            'expires_at' => time() + 31 * 60,
            'metadata' => $meta,
            // Adresse de facturation demandée : elle figure sur les factures d'acompte et de solde
            'billing_address_collection' => 'required',
            'payment_intent_data' => ['description' => 'Les galets d’Ambre – '.($balance ? 'solde ' : 'acompte ').$quote->getReference(), 'metadata' => $meta],
        ];
        // Une pression en double sur le bouton dans la même minute ne crée qu'une seule page de paiement
        $session = $this->client()->checkout->sessions->create($params, ['idempotency_key' => 'quote-'.$quote->getId().'-'.($balance ? 'b' : 'd').'-'.$cents.'-'.intdiv(time(), 60)]);

        return ['id' => (string) $session->id, 'url' => (string) $session->url];
    }

    /** Session Checkout telle que Stripe la connaît (pour rattraper un webhook manqué). */
    public function retrieveSession(string $sessionId): array
    {
        return $this->client()->checkout->sessions->retrieve($sessionId)->toArray();
    }

    /** Remboursement total. */
    /**
     * Remboursement chez Stripe. Sans montant : tout ce qui reste. $refundId distingue les remboursements partiels
     * (clé d'idempotence différente pour chacun : un double clic ne rembourse jamais deux fois). Renvoie l'identifiant Stripe.
     */
    public function refund(Order $order, ?int $amountCents = null, ?int $refundId = null): string
    {
        $params = ['payment_intent' => $order->getPaymentIntentId(), 'metadata' => ['order_ref' => $order->getReference()]];
        if ($amountCents !== null) {
            $params['amount'] = $amountCents;
        }
        if ($refundId !== null) {
            $params['metadata']['refund_id'] = (string) $refundId;
        }
        $key = 'refund-order-'.$order->getId().($refundId !== null ? '-partial-'.$refundId : ($order->getRefunds() !== [] ? '-final' : ''));

        return $this->client()->refunds->create($params, ['idempotency_key' => $key])->id;
    }

    /**
     * Vérifie la signature du webhook (preuve que l'appel vient bien de Stripe) et renvoie l'événement.
     *
     * @throws \UnexpectedValueException                          corps illisible
     * @throws \Stripe\Exception\SignatureVerificationException   signature invalide
     */
    public function parseWebhook(string $payload, string $signatureHeader): Event
    {
        return Webhook::constructEvent($payload, $signatureHeader, $this->webhookSecret);
    }

    private function client(): StripeClient
    {
        return $this->client ??= new StripeClient($this->secretKey);
    }
}
