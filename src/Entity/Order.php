<?php

namespace App\Entity;

use App\Repository\OrderRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OrderRepository::class)]
#[ORM\Table(name: 'shop_order')]
class Order
{
    // CMD-1001 = identifiant 1 + 1000, comme les commandes d'exemple du React
    public const REF_OFFSET = 1000;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(length: 20, enumType: OrderStatus::class)]
    private OrderStatus $status = OrderStatus::Pending;

    #[ORM\Column(length: 120)]
    private string $customerName = '';

    #[ORM\Column(length: 180)]
    private string $customerEmail = '';

    /** @var array<int, array{productId: int, name: string, price: int|float, qty: int}> */
    #[ORM\Column(type: Types::JSON)]
    private array $items = [];

    #[ORM\Column]
    private int $totalCents = 0;

    // Remises : code promo et/ou carte cadeau utilisés sur les articles (centimes). Le total ci-dessus est déjà net de ces remises.
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $promoCode = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $promoCents = 0;

    #[ORM\Column(length: 24, nullable: true)]
    private ?string $giftCode = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $giftCents = 0;

    // Frais de port calculés par le site (centimes, inclus dans le total) et pays de livraison choisi au panier
    #[ORM\Column(options: ['default' => 0])]
    private int $shippingCents = 0;

    #[ORM\Column(length: 2, nullable: true)]
    private ?string $shippingCountry = null;

    // Mode de livraison choisi au panier : colissimo (domicile), relay (point relais Mondial Relay), letter (lettre suivie)
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $shippingMethod = null;

    // Parrainage : carte cadeau offerte au parrain pour cette commande (évite de la donner deux fois)
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $referralReward = null;

    // Point relais choisi : { id, name, address, postalCode, city, country }
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $relayPoint = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $user = null;

    // Téléphone facultatif (réservation d'atelier : pour prévenir en cas d'imprévu)
    #[ORM\Column(length: 30, nullable: true)]
    private ?string $phone = null;

    // Tableau de production (back-office) : todo | drying | varnish | ready ; null = étape par défaut (voir defaultProductionStage)
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $productionStage = null;

    // Note privée du back-office sur cette commande (jamais montrée au client : absente de toArray())
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $adminNote = null;

    // Réservation d'atelier : la session réservée (les lignes portent workshopId au lieu de productId, et il n'y a pas de livraison)
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Workshop $workshop = null;

    // --- Paiement Stripe (Checkout). Tous nuls pour une commande enregistrée sans paiement en ligne.
    #[ORM\Column(length: 255, nullable: true, unique: true)]
    private ?string $stripeSessionId = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $paymentIntentId = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $refundedAt = null;

    // Avoir : établi quand la commande est remboursée (facture négative qui annule la facture d'origine). Série à part : AV-2026-0001…
    #[ORM\Column(length: 30, nullable: true, unique: true)]
    private ?string $creditNoteNumber = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $creditNotedAt = null;

    /**
     * Remboursements PARTIELS (la commande reste payée), du plus ancien au plus récent. Chacun a son propre avoir.
     * Le remboursement du solde (total) reste porté par refundedAt / creditNoteNumber ci-dessus.
     * Forme : [{ id, amountCents, at, items: [{ index, qty, name, unitCents }], otherCents, reason, restocked, status: pending|done,
     *           stripeRefundId, source: admin|stripe, creditNoteNumber, creditNotedAt }]
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $refunds = null;

    // Expédition : transporteur, numéro et lien de suivi, saisis dans le back-office au passage à « expédiée »
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $carrier = null;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $trackingNumber = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $trackingUrl = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $shippedAt = null;

    // Passage au statut « livrée » (point de départ du délai de rétractation)
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deliveredAt = null;

    // Stock : vrai quand les pièces réservées par cette commande ont été remises en vente (ou n'ont jamais été réservées :
    // les commandes antérieures à la gestion du stock reçoivent « vrai » par défaut en base). Évite toute restitution en double.
    #[ORM\Column(options: ['default' => true])]
    private bool $stockReleased = false;

    // Remise « lot » (automatique selon le nombre de pièces) : montant en centimes et pourcentage appliqué
    #[ORM\Column(options: ['default' => 0])]
    private int $bundleCents = 0;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $bundlePercent = 0;

    // Remises rendues (code promo / solde de carte cadeau) : évite de les rendre deux fois
    #[ORM\Column(options: ['default' => false])]
    private bool $discountReleased = false;

    // Facture : numéro unique et continu (FA-2026-0001), attribué au paiement (ou à la première demande pour les anciennes commandes)
    #[ORM\Column(length: 30, nullable: true, unique: true)]
    private ?string $invoiceNumber = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $invoicedAt = null;

    /** @var array{name: ?string, line1: ?string, line2: ?string, postalCode: ?string, city: ?string, state: ?string, country: ?string}|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $shippingAddress = null;

    // Rappel « commande non finalisée » : envoyé UNE seule fois, et seulement si le client a coché la case au moment de commander
    // (la relance qui cherche à convaincre d'acheter est de la prospection : consentement préalable obligatoire).
    #[ORM\Column(options: ['default' => false])]
    private bool $reminderConsent = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reminderSentAt = null;

    // Demande d'avis après livraison : UNE seule fois par commande, avec lien de désinscription à chaque message
    // (client existant, produits similaires : exception à l'accord préalable, art. L34-5 CPCE).
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reviewRequestSentAt = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $reviewOptOut = false;

    // Emballage cadeau (option payante) et petit message joint
    #[ORM\Column(options: ['default' => false])]
    private bool $giftWrap = false;

    #[ORM\Column(options: ['default' => 0])]
    private int $giftWrapCents = 0;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $giftMessage = null;

    // Langue de la commande (fr / en) : sert aux e-mails envoyés plus tard
    #[ORM\Column(length: 2, options: ['default' => 'fr'])]
    private string $locale = 'fr';

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getReference(): string { return 'CMD-'.(self::REF_OFFSET + (int) $this->id); }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function setCreatedAt(\DateTimeImmutable $at): static { $this->createdAt = $at; return $this; }
    public function getStatus(): OrderStatus { return $this->status; }
    public function setStatus(OrderStatus $status): static { $this->status = $status; return $this; }
    public function getCustomerName(): string { return $this->customerName; }
    public function getCustomerEmail(): string { return $this->customerEmail; }
    public function setCustomer(string $name, string $email): static { $this->customerName = $name; $this->customerEmail = $email; return $this; }
    public function hasReminderConsent(): bool { return $this->reminderConsent; }
    public function setReminderConsent(bool $consent, string $locale = 'fr'): static { $this->reminderConsent = $consent; $this->locale = $locale === 'en' ? 'en' : 'fr'; return $this; }
    public function getReminderSentAt(): ?\DateTimeImmutable { return $this->reminderSentAt; }
    public function markReminderSent(): static { $this->reminderSentAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC')); return $this; }
    public function getLocale(): string { return $this->locale; }
    public function getReviewRequestSentAt(): ?\DateTimeImmutable { return $this->reviewRequestSentAt; }
    public function markReviewRequestSent(): static { $this->reviewRequestSentAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC')); return $this; }
    public function hasGiftWrap(): bool { return $this->giftWrap; }
    public function getGiftWrapCents(): int { return $this->giftWrapCents; }
    public function getGiftMessage(): ?string { return $this->giftMessage; }
    public function setGiftWrap(bool $wrap, int $cents, ?string $message): static
    {
        $this->giftWrap = $wrap;
        $this->giftWrapCents = $wrap ? max(0, $cents) : 0;
        $this->giftMessage = $wrap && $message !== null && $message !== '' ? $message : null;

        return $this;
    }
    public function getItems(): array { return $this->items; }
    public function setItems(array $items): static { $this->items = array_values($items); return $this; }
    public function getTotalCents(): int { return $this->totalCents; }
    public function setTotalCents(int $cents): static { $this->totalCents = $cents; return $this; }
    public function getShippingCents(): int { return $this->shippingCents; }
    public function getShippingCountry(): ?string { return $this->shippingCountry; }
    public function setShippingCost(int $cents, ?string $country): static { $this->shippingCents = $cents; $this->shippingCountry = $country; return $this; }
    public function getShippingMethod(): ?string { return $this->shippingMethod; }
    public function getRelayPoint(): ?array { return $this->relayPoint; }
    public function setShippingMethod(?string $method, ?array $relayPoint = null): static { $this->shippingMethod = $method; $this->relayPoint = $method === 'relay' ? $relayPoint : null; return $this; }
    public function isRelay(): bool { return $this->shippingMethod === 'relay'; }
    public function getReferralReward(): ?string { return $this->referralReward; }
    public function setReferralReward(?string $code): static { $this->referralReward = $code; return $this; }

    /** Nom du mode de livraison (e-mails, facture) ; null si les frais de port ne sont pas calculés par le site. */
    public function deliveryLabel(bool $en = false): ?string
    {
        return match ($this->shippingMethod) {
            'relay' => $en ? 'Mondial Relay pick-up point' : 'Point relais Mondial Relay',
            'letter' => $en ? 'Tracked letter (La Poste)' : 'Lettre suivie La Poste',
            'colissimo' => $en ? 'Home delivery (Colissimo)' : 'Livraison à domicile (Colissimo)',
            default => null,
        };
    }

    /** Lignes d'adresse du point relais choisi (vide si livraison à domicile). @return string[] */
    public function relayLines(): array
    {
        $p = $this->relayPoint;
        if (!$this->isRelay() || $p === null) {
            return [];
        }

        return array_values(array_filter([$p['name'] ?? null, $p['address'] ?? null, trim(($p['postalCode'] ?? '').' '.($p['city'] ?? '')), $p['country'] ?? null,
            isset($p['id']) ? 'N° '.$p['id'] : null], static fn ($l) => \is_string($l) && trim($l) !== ''));
    }
    public function getPromoCode(): ?string { return $this->promoCode; }
    public function getPromoCents(): int { return $this->promoCents; }
    public function getGiftCode(): ?string { return $this->giftCode; }
    public function getGiftCents(): int { return $this->giftCents; }
    public function setDiscounts(?string $promoCode, int $promoCents, ?string $giftCode, int $giftCents): static
    {
        $this->promoCode = $promoCode;
        $this->promoCents = $promoCents;
        $this->giftCode = $giftCode;
        $this->giftCents = $giftCents;

        return $this;
    }
    public function getBundleCents(): int { return $this->bundleCents; }
    public function getBundlePercent(): int { return $this->bundlePercent; }
    public function setBundle(int $cents, int $percent): static { $this->bundleCents = $cents; $this->bundlePercent = $percent; return $this; }
    /** Total des remises (lot + code promo + carte cadeau), en centimes */
    public function getDiscountCents(): int { return $this->bundleCents + $this->promoCents + $this->giftCents; }
    public function getPhone(): ?string { return $this->phone; }
    public function setPhone(?string $p): static { $this->phone = $p; return $this; }
    public const PRODUCTION_STAGES = ['todo', 'drying', 'varnish', 'ready'];

    /** Étape au tableau de production : celle choisie, sinon « à peindre » s'il y a une personnalisation, « prêt » sinon */
    public function getProductionStage(): string
    {
        if ($this->productionStage !== null) {
            return $this->productionStage;
        }
        foreach ($this->items as $i) {
            if (array_filter((array) ($i['custom'] ?? []), static fn ($v) => $v !== null && $v !== '') !== []) {
                return 'todo';
            }
        }

        return 'ready';
    }

    public function setProductionStage(?string $stage): static
    {
        $this->productionStage = \in_array($stage, self::PRODUCTION_STAGES, true) ? $stage : null;

        return $this;
    }

    public function getAdminNote(): ?string { return $this->adminNote; }
    public function setAdminNote(?string $note): static { $note = trim((string) $note); $this->adminNote = $note === '' ? null : mb_substr($note, 0, 2000); return $this; }
    public function getWorkshop(): ?Workshop { return $this->workshop; }
    public function setWorkshop(?Workshop $w): static { $this->workshop = $w; return $this; }
    /** Réservation d'atelier (pas d'envoi de colis) */
    public function isWorkshop(): bool { return $this->workshop !== null || ($this->items !== [] && isset($this->items[0]['workshopId'])); }
    /** Le client peut encore annuler lui-même (remboursement) : payée, pas remboursée, plus de 48 h avant le début */
    public function isCancellableByCustomer(?\DateTimeImmutable $now = null): bool
    {
        return $this->workshop !== null && $this->paidAt !== null && $this->refundedAt === null && $this->getRefunds() === []
            && \in_array($this->status, [OrderStatus::Paid], true) && ($now ?? new \DateTimeImmutable()) < $this->workshop->getCancellableUntil();
    }
    public function getUser(): ?User { return $this->user; }
    public function setUser(?User $user): static { $this->user = $user; return $this; }
    public function getStripeSessionId(): ?string { return $this->stripeSessionId; }
    public function setStripeSessionId(?string $id): static { $this->stripeSessionId = $id; return $this; }
    public function getPaymentIntentId(): ?string { return $this->paymentIntentId; }
    public function setPaymentIntentId(?string $id): static { $this->paymentIntentId = $id; return $this; }
    public function getPaidAt(): ?\DateTimeImmutable { return $this->paidAt; }
    public function setPaidAt(?\DateTimeImmutable $at): static { $this->paidAt = $at; return $this; }
    public function getRefundedAt(): ?\DateTimeImmutable { return $this->refundedAt; }
    public function setRefundedAt(?\DateTimeImmutable $at): static { $this->refundedAt = $at; return $this; }
    public function getCreditNoteNumber(): ?string { return $this->creditNoteNumber; }
    public function getCreditNotedAt(): ?\DateTimeImmutable { return $this->creditNotedAt; }
    public function setCreditNote(string $number, \DateTimeImmutable $at): static { $this->creditNoteNumber = $number; $this->creditNotedAt = $at; return $this; }
    /** Un avoir existe (ou peut être établi) pour une commande payée puis remboursée. */
    /** @return list<array<string, mixed>> */
    public function getRefunds(): array { return $this->refunds ?? []; }

    /** Ajoute un remboursement partiel (numéroté 1, 2…) et renvoie son numéro. */
    public function addRefund(array $refund): int
    {
        $refunds = $this->getRefunds();
        $id = \count($refunds) === 0 ? 1 : max(array_column($refunds, 'id')) + 1;
        $refunds[] = ['id' => $id] + $refund;
        $this->refunds = $refunds;

        return $id;
    }

    public function getRefund(int $id): ?array
    {
        foreach ($this->getRefunds() as $r) {
            if ($r['id'] === $id) {
                return $r;
            }
        }

        return null;
    }

    public function updateRefund(int $id, array $changes): static
    {
        $this->refunds = array_map(static fn (array $r) => $r['id'] === $id ? array_replace($r, $changes) : $r, $this->getRefunds());

        return $this;
    }

    public function removeRefund(int $id): static
    {
        $left = array_values(array_filter($this->getRefunds(), static fn (array $r) => $r['id'] !== $id));
        $this->refunds = $left === [] ? null : $left;

        return $this;
    }

    /** Total déjà rendu par des remboursements partiels (en attente de Stripe compris) */
    public function getPartialRefundedCents(): int
    {
        return array_sum(array_map(static fn (array $r) => (int) $r['amountCents'], $this->getRefunds()));
    }

    /** Ce qu'il reste à rembourser (0 si la commande est entièrement remboursée) */
    public function getRefundableCents(): int
    {
        return $this->refundedAt !== null ? 0 : max(0, $this->totalCents - $this->getPartialRefundedCents());
    }

    /** Montant du remboursement final (solde) : total moins les remboursements partiels */
    public function getFinalRefundCents(): int
    {
        return max(0, $this->totalCents - $this->getPartialRefundedCents());
    }

    /** @return array<int, int> index de ligne => quantité déjà remboursée (partiellement) */
    public function getRefundedQtyByIndex(): array
    {
        $qty = [];
        foreach ($this->getRefunds() as $r) {
            foreach ($r['items'] ?? [] as $i) {
                $qty[(int) $i['index']] = ($qty[(int) $i['index']] ?? 0) + (int) $i['qty'];
            }
        }

        return $qty;
    }

    /** @return array<int, int> index de ligne => quantité déjà remise en stock lors d'un remboursement partiel */
    public function getRestockedQtyByIndex(): array
    {
        $qty = [];
        foreach ($this->getRefunds() as $r) {
            if (!($r['restocked'] ?? false)) {
                continue;
            }
            foreach ($r['items'] ?? [] as $i) {
                $qty[(int) $i['index']] = ($qty[(int) $i['index']] ?? 0) + (int) $i['qty'];
            }
        }

        return $qty;
    }

    public function isCreditNoteable(): bool
    {
        return $this->refundedAt !== null && ($this->paidAt !== null || $this->invoiceNumber !== null);
    }
    public function getCarrier(): ?string { return $this->carrier; }
    public function getTrackingNumber(): ?string { return $this->trackingNumber; }
    public function getTrackingUrl(): ?string { return $this->trackingUrl; }
    public function getShippedAt(): ?\DateTimeImmutable { return $this->shippedAt; }
    public function getDeliveredAt(): ?\DateTimeImmutable { return $this->deliveredAt; }
    public function setDeliveredAt(?\DateTimeImmutable $at): static { $this->deliveredAt = $at; return $this; }

    /** Droit de rétractation : 14 jours après la livraison */
    public const WITHDRAWAL_DAYS = 14;
    /** Article abîmé ou non conforme : signalement en ligne (avec photos) jusqu'à 30 jours après la livraison */
    public const DAMAGE_REPORT_DAYS = 30;

    /** Date limite de signalement en ligne d'un article abîmé (mêmes règles de départ que la rétractation) */
    public function getDamageDeadline(): ?\DateTimeImmutable
    {
        if ($this->deliveredAt !== null) {
            return $this->deliveredAt->modify('+'.self::DAMAGE_REPORT_DAYS.' days');
        }

        return $this->shippedAt?->modify('+'.(self::DAMAGE_REPORT_DAYS + 7).' days');
    }

    /**
     * Date limite de rétractation : 14 jours après la livraison (« livrée » dans le back-office) ; si la livraison n'a pas été
     * notée, 14 jours après l'envoi + 7 jours d'acheminement (en faveur du client). null = pas encore expédiée.
     */
    public function getWithdrawalDeadline(): ?\DateTimeImmutable
    {
        if ($this->deliveredAt !== null) {
            return $this->deliveredAt->modify('+'.self::WITHDRAWAL_DAYS.' days');
        }

        return $this->shippedAt?->modify('+'.(self::WITHDRAWAL_DAYS + 7).' days');
    }

    /** Une ligne personnalisée (prénom, message…) est exclue du droit de rétractation (bien fabriqué selon les indications du client) */
    public static function isPersonalized(array $item): bool
    {
        $custom = $item['custom'] ?? [];
        unset($custom['summary']);

        return \is_array($custom) && array_filter($custom, static fn ($v) => $v !== null && $v !== '' && $v !== []) !== [];
    }
    public function setShippedAt(?\DateTimeImmutable $at): static { $this->shippedAt = $at; return $this; }
    public function setTracking(?string $carrier, ?string $number, ?string $url): static
    {
        $this->carrier = $carrier;
        $this->trackingNumber = $number;
        $this->trackingUrl = $url;

        return $this;
    }
    public function isStockReleased(): bool { return $this->stockReleased; }
    public function isDiscountReleased(): bool { return $this->discountReleased; }
    public function getInvoiceNumber(): ?string { return $this->invoiceNumber; }
    public function getInvoicedAt(): ?\DateTimeImmutable { return $this->invoicedAt; }
    public function setInvoice(string $number, \DateTimeImmutable $at): static { $this->invoiceNumber = $number; $this->invoicedAt = $at; return $this; }
    /** Une facture existe pour une commande payée (et non remboursée / annulée) */
    public function isInvoiceable(): bool
    {
        if ($this->invoiceNumber !== null) {
            return true; // facture déjà émise : elle reste consultable, même remboursée (l'avoir l'annule)
        }

        return \in_array($this->status, [OrderStatus::Paid, OrderStatus::Shipped, OrderStatus::Delivered], true) && $this->refundedAt === null;
    }
    public function getShippingAddress(): ?array { return $this->shippingAddress; }
    public function setShippingAddress(?array $address): static { $this->shippingAddress = $address; return $this; }

    /** Forme exposée au React : identique à une commande du store */
    public function toArray(): array
    {
        return [
            'id' => $this->getReference(),
            'date' => $this->createdAt->format(\DATE_ATOM),
            'status' => $this->status->value,
            'total' => Money::fromCents($this->totalCents),
            'shippingCost' => $this->shippingCountry === null ? null : ['amount' => Money::fromCents($this->shippingCents), 'country' => $this->shippingCountry, 'method' => $this->shippingMethod ?? 'colissimo'],
            'relayPoint' => $this->relayPoint,
            'phone' => $this->phone,
            'discount' => $this->getDiscountCents() === 0 ? null : [
                'bundle' => Money::fromCents($this->bundleCents), 'bundlePercent' => $this->bundlePercent,
                'promoCode' => $this->promoCode, 'promo' => Money::fromCents($this->promoCents),
                'giftCode' => $this->giftCode === null ? null : substr($this->giftCode, 0, 4).'…'.substr($this->giftCode, -4), 'gift' => Money::fromCents($this->giftCents),
            ],
            'customer' => ['name' => $this->customerName, 'email' => $this->customerEmail],
            'items' => $this->items,
            'giftWrap' => $this->giftWrap ? ['amount' => Money::fromCents($this->giftWrapCents), 'message' => $this->giftMessage] : null,
            // Paiement en ligne (online = commande passée via Stripe) et adresse de livraison saisie chez Stripe
            'payment' => [
                'online' => $this->stripeSessionId !== null,
                'paidAt' => $this->paidAt?->format(\DATE_ATOM),
                'refundedAt' => $this->refundedAt?->format(\DATE_ATOM),
                // Remboursements partiels (chacun avec son avoir) et ce qu'il reste à rembourser
                'refunds' => array_map(static fn (array $r) => [
                    'id' => $r['id'],
                    'amount' => Money::fromCents((int) $r['amountCents']),
                    'at' => $r['at'],
                    'items' => array_map(static fn (array $i) => ['index' => $i['index'], 'qty' => $i['qty'], 'name' => $i['name']], $r['items'] ?? []),
                    'other' => Money::fromCents((int) ($r['otherCents'] ?? 0)),
                    'reason' => $r['reason'] ?? null,
                    'restocked' => (bool) ($r['restocked'] ?? false),
                    'pending' => ($r['status'] ?? 'done') === 'pending',
                    'source' => $r['source'] ?? 'admin',
                    'creditNote' => $r['creditNoteNumber'] ?? null,
                ], $this->getRefunds()),
                'refunded' => Money::fromCents($this->refundedAt !== null ? $this->totalCents : $this->getPartialRefundedCents()),
                'refundable' => Money::fromCents($this->paidAt !== null ? $this->getRefundableCents() : 0),
            ],
            'shipping' => $this->shippingAddress,
            'invoice' => ['available' => $this->isInvoiceable(), 'number' => $this->invoiceNumber],
            'creditNote' => ['available' => $this->isCreditNoteable(), 'number' => $this->creditNoteNumber],
            'workshop' => $this->workshop === null ? null : [
                'id' => $this->workshop->getId(),
                'title' => $this->workshop->getTitle(),
                'startsAt' => $this->workshop->getStartsAt()->format(\DATE_ATOM),
                'place' => ['name' => $this->workshop->getPlaceName(), 'address' => $this->workshop->getAddress()],
                'cancellableUntil' => $this->workshop->getCancellableUntil()->format(\DATE_ATOM),
                'cancellable' => $this->isCancellableByCustomer(),
                'sessionCancelled' => $this->workshop->getCancelledAt() !== null,
            ],
            'tracking' => ($this->trackingNumber === null && $this->shippedAt === null) ? null : [
                'carrier' => $this->carrier,
                'number' => $this->trackingNumber,
                'url' => $this->trackingUrl,
                'shippedAt' => $this->shippedAt?->format(\DATE_ATOM),
            ],
        ];
    }
}
