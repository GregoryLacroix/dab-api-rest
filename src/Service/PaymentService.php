<?php

namespace App\Service;

use App\Entity\Money;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Stripe\Event;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Cycle de vie du paiement. Deux chemins mènent aux mêmes méthodes, et peuvent se croiser sans danger :
//   1. le webhook envoyé par Stripe (source de vérité) ;
//   2. la page de retour (ou la commande app:sync-payments) qui interroge Stripe si le webhook tarde ou n'est pas branché.
// Le passage « en attente » -> « payée » est atomique (OrderRepository::transition) : un seul des deux chemins l'emporte.
final class PaymentService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OrderRepository $orders,
        private readonly StripeGateway $stripe,
        private readonly AppMailer $mailer,
        private readonly InvoiceService $invoices,
        private readonly ReferralService $referral,
        private readonly CertificateService $certificates,
        private readonly StockService $stock,
        private readonly DiscountService $discounts,
        private readonly GiftCardService $giftCards,
        private readonly QuoteService $quotes,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(CONTACT_EMAIL)%')] private readonly string $shopEmail,
        private readonly ?GiftMessageService $giftMessages = null,
        private readonly ?CollectionService $collection = null,
    ) {
    }

    /** Événement reçu de Stripe (signature déjà vérifiée). Les événements inconnus sont ignorés. */
    public function handleEvent(Event $event): void
    {
        $object = $event->data->object->toArray();

        switch ($event->type) {
            case 'checkout.session.completed':
            case 'checkout.session.async_payment_succeeded':
            case 'checkout.session.expired':
                $order = $this->orderForSession($object);
                if ($order !== null) {
                    $this->applySession($order, $object);
                } elseif (!$this->quotes->handleSession($object) && !$this->giftCards->handleSession($object)) { // acompte d'un devis ou carte cadeau ?
                    $this->logger->warning('Stripe : événement pour une session inconnue.', ['session' => $object['id'] ?? null]);
                }
                break;

            case 'checkout.session.async_payment_failed': // virement / prélèvement refusé après coup
                $order = $this->orderForSession($object);
                if ($order !== null) {
                    $this->cancelUnpaid($order);
                }
                break;

            case 'charge.refunded': // remboursement fait depuis le tableau de bord Stripe
                $this->applyRefund($object);
                break;
        }
    }

    /** Rattrape un webhook manqué : demande à Stripe où en est la session d'une commande encore « en attente ». */
    public function sync(Order $order): void
    {
        if (!$this->stripe->isEnabled() || $order->getStripeSessionId() === null || $order->getStatus() !== OrderStatus::Pending) {
            return;
        }
        try {
            $session = $this->stripe->retrieveSession($order->getStripeSessionId());
        } catch (\Throwable $e) {
            $this->logger->warning('Stripe : session illisible ('.$e->getMessage().')', ['order' => $order->getReference()]);

            return;
        }
        $this->applySession($order, $session);
    }

    /**
     * Remboursement depuis le back-office.
     * - sans détail ($request vide) : remboursement de tout ce qui reste, la commande passe à « annulée » ;
     * - avec détail : remboursement PARTIEL de certaines lignes et/ou d'un autre montant (frais de port, geste commercial),
     *   la commande garde son statut. $request = { items: [{ index, qty }], other: euros, reason: string, restock: bool }.
     * Si le montant demandé est égal au reste à rembourser, c'est un remboursement total.
     */
    public function refund(Order $order, array $request = []): void
    {
        if ($order->getPaymentIntentId() === null || $order->getPaidAt() === null) {
            throw new ConflictHttpException('Cette commande n’a pas été payée en ligne : il n’y a rien à rembourser ici.');
        }
        if ($order->getRefundedAt() !== null || $order->getRefundableCents() === 0) {
            throw new ConflictHttpException('Cette commande est déjà entièrement remboursée.');
        }
        $recent = (new \DateTimeImmutable('-5 minutes', new \DateTimeZone('UTC')))->format(\DATE_ATOM); // même fuseau que « at »
        if (array_filter($order->getRefunds(), static fn (array $r) => ($r['status'] ?? '') === 'pending' && $r['at'] > $recent) !== []) {
            throw new ConflictHttpException('Un remboursement est déjà en cours pour cette commande : réessayez dans un instant.');
        }

        $partial = $request === [] ? null : $this->partialRefund($order, $request);
        if ($partial === null || $partial['amountCents'] === $order->getRefundableCents()) {
            $this->refundEverything($order);

            return;
        }

        // Enregistré AVANT l'appel à Stripe : le webhook « charge.refunded » qui arrive aussitôt le trouve et ne le compte pas deux fois
        $id = $order->addRefund($partial + ['status' => 'pending', 'source' => 'admin']);
        $this->em->flush();
        try {
            $stripeId = $this->stripe->refund($order, $partial['amountCents'], $id);
        } catch (\Throwable $e) {
            $order->removeRefund($id);
            $this->em->flush();
            $this->logger->error('Stripe : remboursement partiel impossible ('.$e->getMessage().')', ['order' => $order->getReference()]);
            throw new HttpException(502, 'Stripe a refusé le remboursement : '.$e->getMessage());
        }
        $order->updateRefund($id, ['status' => 'done', 'stripeRefundId' => $stripeId]);
        $this->em->flush();
        if ($partial['restocked']) {
            $this->stock->restockLines($order, array_column($partial['items'], 'qty', 'index'));
        }
        $this->sendPartialRefund($order, $id);
    }

    /** Remboursement de tout ce qui reste (total, ou solde après des remboursements partiels) */
    private function refundEverything(Order $order): void
    {
        try {
            $this->stripe->refund($order, $order->getRefunds() === [] ? null : $order->getRefundableCents());
        } catch (\Throwable $e) {
            $this->logger->error('Stripe : remboursement impossible ('.$e->getMessage().')', ['order' => $order->getReference()]);
            throw new HttpException(502, 'Stripe a refusé le remboursement : '.$e->getMessage());
        }
        $this->markRefunded($order);
    }

    /**
     * Vérifie et chiffre une demande de remboursement partiel (montants recalculés à partir de la commande, jamais du navigateur).
     *
     * @return array{amountCents: int, at: string, items: list<array{index: int, qty: int, name: string, unitCents: int}>, otherCents: int, reason: ?string, restocked: bool}
     */
    private function partialRefund(Order $order, array $request): array
    {
        $lines = $order->getItems();
        $already = $order->getRefundedQtyByIndex();
        $items = [];
        $errors = [];
        foreach (\is_array($request['items'] ?? null) ? $request['items'] : [] as $k => $line) {
            $index = \is_array($line) && is_numeric($line['index'] ?? null) ? (int) $line['index'] : -1;
            $qty = \is_array($line) && is_numeric($line['qty'] ?? null) ? (int) $line['qty'] : 0;
            if ($qty === 0) {
                continue;
            }
            if (!isset($lines[$index]) || $qty < 0) {
                $errors["items.$k"] = 'Ligne de commande inconnue.';
                continue;
            }
            $left = (int) $lines[$index]['qty'] - ($already[$index] ?? 0);
            if ($qty > $left) {
                $errors["items.$k"] = $left === 0 ? 'Cet article est déjà remboursé.' : "Au plus $left pour cet article.";
                continue;
            }
            $items[] = [
                'index' => $index, 'qty' => $qty, 'name' => (string) $lines[$index]['name'],
                'unitCents' => Money::toCents($lines[$index]['price']),
            ];
        }
        $other = $request['other'] ?? 0;
        $otherCents = is_numeric($other) ? Money::toCents($other) : -1;
        if ($otherCents < 0) {
            $errors['other'] = 'Montant invalide.';
        }
        $reason = trim((string) ($request['reason'] ?? ''));
        if (mb_strlen($reason) > 200) {
            $errors['reason'] = '200 caractères au maximum.';
        }
        $amount = array_sum(array_map(static fn (array $i) => $i['qty'] * $i['unitCents'], $items)) + max(0, $otherCents);
        if ($errors === [] && $amount <= 0) {
            $errors['other'] = 'Choisissez au moins un article ou indiquez un montant.';
        }
        if ($errors === [] && $amount > $order->getRefundableCents()) {
            $errors['other'] = 'Au plus '.number_format($order->getRefundableCents() / 100, 2, ',', ' ').' € peuvent encore être remboursés.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        return [
            'amountCents' => $amount,
            'at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DATE_ATOM),
            'items' => $items,
            'otherCents' => $otherCents,
            'reason' => $reason !== '' ? $reason : null,
            'restocked' => $items !== [] && (bool) ($request['restock'] ?? false),
        ];
    }

    /** Avoir partiel (numéro attribué maintenant) joint à l'e-mail du client */
    private function sendPartialRefund(Order $order, int $refundId): void
    {
        $pdf = null;
        try {
            $pdf = [$this->invoices->renderPartialCreditNote($order, $refundId), $this->invoices->partialCreditNoteFileName($order, $refundId)];
        } catch (\Throwable $e) {
            $this->logger->error('Avoir partiel non généré ('.$e->getMessage().')', ['order' => $order->getReference()]);
        }
        $this->mailer->sendPartialRefund($order, (array) $order->getRefund($refundId), $pdf);
    }

    // ---------------------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $session */
    private function applySession(Order $order, array $session): void
    {
        $state = $session['status'] ?? null;
        $payment = $session['payment_status'] ?? null;

        if ($state === 'complete' && \in_array($payment, ['paid', 'no_payment_required'], true)) {
            $this->markPaid($order, $session);
        } elseif ($state === 'expired') {
            $this->cancelUnpaid($order);
        }
        // complete + unpaid = paiement différé (virement…) : on attend l'événement async_payment_succeeded
    }

    /** @param array<string, mixed> $session */
    private function markPaid(Order $order, array $session): void
    {
        if (!$this->orders->transition($order, OrderStatus::Pending, OrderStatus::Paid)) {
            if ($order->getPaidAt() === null && $order->getStatus() === OrderStatus::Cancelled) {
                // Argent encaissé pour une commande annulée (annulation manuelle pendant le paiement ?) : à traiter à la main
                $this->logger->error('Stripe : paiement reçu pour une commande annulée, à vérifier.', ['order' => $order->getReference(), 'session' => $session['id'] ?? null]);
            }

            return; // déjà traitée par l'autre chemin (webhook ou page de retour)
        }

        $this->em->refresh($order);
        $intent = $session['payment_intent'] ?? null;
        $order->setPaidAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->setPaymentIntentId(\is_array($intent) ? ($intent['id'] ?? null) : (\is_string($intent) ? $intent : null))
            ->setShippingAddress($this->shippingFrom($session));
        // Téléphone saisi chez Stripe (demandé pour un envoi en point relais : Mondial Relay prévient de l'arrivée du colis)
        $phone = $session['customer_details']['phone'] ?? null;
        if (\is_string($phone) && $phone !== '' && $order->getPhone() === null) {
            $order->setPhone(mb_substr($phone, 0, 30));
        }
        // Le total encaissé par Stripe fait foi (il inclut les éventuels frais de port)
        $paid = $session['amount_total'] ?? null;
        if (\is_int($paid) && $paid > 0) {
            $order->setTotalCents($paid);
        }
        $this->em->flush();
        $this->invoices->ensureNumber($order); // numéro de facture attribué au moment du paiement (ordre chronologique)
        try {
            $this->referral->rewardFor($order); // commande d'un filleul : bon d'achat pour le parrain
        } catch (\Throwable $e) {
            $this->logger->error('Parrainage : bon d’achat non créé ('.$e->getMessage().')', ['order' => $order->getReference()]);
        }
        try {
            $this->collection?->onOrderPaid($order); // « Ma collection » : badges, et bon d'achat si un palier récompensé est franchi
        } catch (\Throwable $e) {
            $this->logger->error('Collection : badges non enregistrés ('.$e->getMessage().')', ['order' => $order->getReference()]);
        }
        try {
            $this->certificates->issueForOrder($order); // certificats d'authenticité (si l'option est activée)
        } catch (\Throwable $e) {
            $this->logger->error('Certificats d’authenticité non créés ('.$e->getMessage().')', ['order' => $order->getReference()]);
        }

        // La facture est jointe à l'e-mail de confirmation ; si elle ne peut pas être générée, le message part quand même sans pièce jointe
        $invoicePdf = null;
        try {
            $invoicePdf = [$this->invoices->render($order), $this->invoices->fileName($order)];
        } catch (\Throwable $e) {
            $this->logger->warning('Facture non jointe à l’e-mail ('.$e->getMessage().')', ['order' => $order->getReference()]);
        }
        // Galet message (si l'option est activée) : lien pour écrire le message à scanner
        $composePath = null;
        try {
            $composePath = $this->giftMessages?->composePath($order, $order->getLocale());
        } catch (\Throwable $e) {
            $this->logger->warning('Lien du galet message non ajouté ('.$e->getMessage().')', ['order' => $order->getReference()]);
        }
        $this->mailer->sendOrderConfirmation($order, $invoicePdf, $composePath);
        $this->mailer->sendNewOrderNotification($order, $this->shopEmail);
    }

    private function cancelUnpaid(Order $order): void
    {
        if ($this->orders->transition($order, OrderStatus::Pending, OrderStatus::Cancelled)) {
            $this->em->refresh($order);
            $this->stock->release($order); // paiement expiré, refusé ou abandonné : les pièces redeviennent disponibles
            $this->discounts->release($order);
        }
    }

    /** @param array<string, mixed> $charge */
    private function applyRefund(array $charge): void
    {
        $intent = $charge['payment_intent'] ?? null;
        $order = \is_string($intent) ? $this->orders->findOneBy(['paymentIntentId' => $intent]) : null;
        if ($order === null) {
            return;
        }
        if (($charge['refunded'] ?? false) !== true) {
            // Remboursement partiel fait depuis le tableau de bord Stripe (ceux du back-office sont déjà enregistrés) :
            // on enregistre la différence, avec son avoir et l'e-mail au client
            $stripeTotal = (int) ($charge['amount_refunded'] ?? 0);
            $missing = $stripeTotal - $order->getPartialRefundedCents();
            if ($order->getRefundedAt() === null && $missing > 0 && $missing < $order->getRefundableCents()) {
                $id = $order->addRefund([
                    'amountCents' => $missing, 'at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DATE_ATOM),
                    'items' => [], 'otherCents' => $missing, 'reason' => null, 'restocked' => false, 'status' => 'done', 'source' => 'stripe',
                ]);
                $this->em->flush();
                $this->sendPartialRefund($order, $id);
            }

            return;
        }
        $this->markRefunded($order);
    }

    private function markRefunded(Order $order): void
    {
        $first = $order->getRefundedAt() === null;
        $shipped = \in_array($order->getStatus(), [OrderStatus::Shipped, OrderStatus::Delivered], true);
        if ($first) {
            $order->setRefundedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        }
        $order->setStatus(OrderStatus::Cancelled);
        $this->em->flush();

        if ($first) {
            $this->discounts->release($order); // code promo et solde de carte cadeau rendus au client
            if (!$shipped) {
                $this->stock->release($order); // colis pas encore parti : la pièce est de nouveau en vente
            }
            // Avoir (numéroté, série à part) établi au remboursement et joint à l'e-mail du client
            $creditPdf = null;
            try {
                $creditPdf = [$this->invoices->renderCreditNote($order), $this->invoices->creditNoteFileName($order)];
            } catch (\Throwable $e) {
                $this->logger->error('Avoir non généré ('.$e->getMessage().')', ['order' => $order->getReference()]);
            }
            $this->mailer->sendRefund($order, $creditPdf);
        }
    }

    /** @param array<string, mixed> $session */
    private function orderForSession(array $session): ?Order
    {
        $id = $session['id'] ?? null;
        return \is_string($id) ? $this->orders->findOneBy(['stripeSessionId' => $id]) : null;
    }

    /**
     * Adresse de livraison saisie chez Stripe. Selon la version de l'API Stripe, elle se trouve dans
     * collected_information.shipping_details (récent) ou shipping_details (ancien).
     *
     * @param array<string, mixed> $session
     * @return array<string, ?string>|null
     */
    private function shippingFrom(array $session): ?array
    {
        $details = $session['collected_information']['shipping_details'] ?? $session['shipping_details'] ?? null;
        $address = \is_array($details) ? ($details['address'] ?? null) : null;
        if (!\is_array($address)) {
            return null;
        }

        return [
            'name' => $details['name'] ?? null,
            'line1' => $address['line1'] ?? null,
            'line2' => $address['line2'] ?? null,
            'postalCode' => $address['postal_code'] ?? null,
            'city' => $address['city'] ?? null,
            'state' => $address['state'] ?? null,
            'country' => $address['country'] ?? null,
        ];
    }
}
