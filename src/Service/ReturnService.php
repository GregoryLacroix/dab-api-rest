<?php

namespace App\Service;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\ReturnRequest;
use App\Repository\ReturnRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

// Droit de rétractation : le client demande le retour d'articles depuis « Mon compte » (14 jours après la livraison),
// l'atelier accepte (le client reçoit l'adresse de retour) ou refuse, puis rembourse à la réception du colis
// (remboursement partiel ou total, avec avoir, et remise en vente des pièces si on le souhaite).
// Exclus par la loi : les articles personnalisés et les ateliers (prestation de loisirs à date fixée).
final class ReturnService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReturnRequestRepository $returns,
        private readonly PaymentService $payments,
        private readonly StockService $stock,
        private readonly AppMailer $mailer,
        private readonly SiteContent $content,
        #[Autowire('%env(CONTACT_EMAIL)%')] private readonly string $shopEmail,
    ) {
    }

    /**
     * Ce que le client peut encore retourner : null si la commande n'ouvre pas droit à rétractation (ou plus),
     * sinon { until, lines: [{ index, name, qty }] } (quantités déjà remboursées ou déjà demandées déduites).
     */
    public function returnable(Order $order, ?\DateTimeImmutable $now = null): ?array
    {
        $deadline = $order->getWithdrawalDeadline();
        if ($order->isWorkshop() || $order->getPaidAt() === null || $order->getRefundedAt() !== null || $deadline === null
            || !\in_array($order->getStatus(), [OrderStatus::Shipped, OrderStatus::Delivered], true)
            || ($now ?? new \DateTimeImmutable()) > $deadline) {
            return null;
        }
        $taken = $order->getRefundedQtyByIndex();
        foreach ($this->returns->forOrder($order) as $r) {
            if ($r->isOpen()) {
                foreach ($r->getItems() as $i) {
                    $taken[$i['index']] = ($taken[$i['index']] ?? 0) + $i['qty'];
                }
            }
        }
        $lines = [];
        foreach ($order->getItems() as $index => $item) {
            $left = (int) $item['qty'] - ($taken[$index] ?? 0);
            if ($left > 0 && !Order::isPersonalized($item)) {
                $lines[] = ['index' => $index, 'name' => (string) $item['name'], 'qty' => $left];
            }
        }

        return $lines === [] ? null : ['until' => $deadline->format(\DATE_ATOM), 'lines' => $lines];
    }

    /** Demande du client : { items: [{ index, qty }], reason } */
    public function request(Order $order, array $d, string $lang): ReturnRequest
    {
        $en = $lang === 'en';
        $returnable = $this->returnable($order);
        if ($returnable === null) {
            throw new ConflictHttpException($en
                ? 'This order can no longer be returned online (the '.Order::WITHDRAWAL_DAYS.'-day period has ended, or the items are not eligible). Please contact us.'
                : 'Cette commande ne peut plus être retournée en ligne (délai de '.Order::WITHDRAWAL_DAYS.' jours dépassé, ou articles non concernés). Contactez-nous.');
        }
        $allowed = array_column($returnable['lines'], 'qty', 'index');
        $lines = $order->getItems();
        $items = [];
        $errors = [];
        foreach (\is_array($d['items'] ?? null) ? $d['items'] : [] as $k => $line) {
            $index = \is_array($line) && is_numeric($line['index'] ?? null) ? (int) $line['index'] : -1;
            $qty = \is_array($line) && is_numeric($line['qty'] ?? null) ? (int) $line['qty'] : 0;
            if ($qty === 0) {
                continue;
            }
            if (!isset($allowed[$index]) || $qty < 0 || $qty > $allowed[$index]) {
                $errors["items.$k"] = $en ? 'This item cannot be returned in this quantity.' : 'Cet article ne peut pas être retourné dans cette quantité.';
                continue;
            }
            $items[] = ['index' => $index, 'qty' => $qty, 'name' => (string) $lines[$index]['name']];
        }
        if ($errors === [] && $items === []) {
            $errors['items'] = $en ? 'Choose at least one item to return.' : 'Choisissez au moins un article à retourner.';
        }
        $reason = trim((string) ($d['reason'] ?? ''));
        if (mb_strlen($reason) > 1000) {
            $errors['reason'] = $en ? '1,000 characters at most.' : '1 000 caractères au maximum.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        $request = new ReturnRequest($order, $items, $reason);
        $this->em->persist($request);
        $this->em->flush();
        $this->mailer->sendReturnRequested($request, $this->shopEmail);

        return $request;
    }

    /** Acceptée : le client reçoit l'adresse de retour (adresse légale du back-office) et le message éventuel */
    public function accept(ReturnRequest $r, ?string $note): void
    {
        $this->open($r);
        $r->decide(ReturnRequest::ACCEPTED, $note);
        $this->em->flush();
        $this->mailer->sendReturnDecision($r, $this->returnAddress());
    }

    public function refuse(ReturnRequest $r, ?string $note): void
    {
        $this->open($r);
        if (trim((string) $note) === '') {
            throw new ValidationFailedException(['note' => 'Expliquez au client pourquoi le retour est refusé.']);
        }
        $r->decide(ReturnRequest::REFUSED, $note);
        $this->em->flush();
        $this->mailer->sendReturnDecision($r, null);
    }

    /**
     * Colis reçu : remboursement des articles retournés (remboursement partiel, ou total si c'est tout ce qui reste),
     * avec l'avoir et l'e-mail habituels. $other : frais de port aller remboursés en plus (euros), si vous le souhaitez.
     */
    public function refund(ReturnRequest $r, bool $restock, float|int|string $other = 0): void
    {
        if ($r->getStatus() !== ReturnRequest::ACCEPTED) {
            throw new ConflictHttpException('Acceptez d’abord la demande, puis remboursez à la réception du colis.');
        }
        $order = $r->getOrder();
        $before = \count($order->getRefunds());
        $this->payments->refund($order, [
            'items' => array_map(static fn (array $i) => ['index' => $i['index'], 'qty' => $i['qty']], $r->getItems()),
            'other' => $other, 'reason' => 'Rétractation', 'restock' => $restock,
        ]);
        $refunds = $order->getRefunds();
        $r->markRefunded(\count($refunds) > $before ? (int) end($refunds)['id'] : 0);
        $this->em->flush();
        // Tout ce qui restait a été remboursé (remboursement total) : pour une commande déjà livrée, les pièces ne sont pas
        // remises en vente automatiquement ; ici elles sont revenues, donc on les remet en vente si demandé
        if ($restock && $order->getRefundedAt() !== null) {
            $this->stock->release($order);
        }
    }

    private function open(ReturnRequest $r): void
    {
        if ($r->getStatus() !== ReturnRequest::REQUESTED) {
            throw new ConflictHttpException('Cette demande a déjà été traitée.');
        }
    }

    /** Adresse de retour : nom et adresse de la rubrique « Mentions légales » du back-office */
    private function returnAddress(): ?string
    {
        $legal = $this->content->get()['legal'] ?? [];
        $address = trim((string) ($legal['address'] ?? ''));
        if ($address === '') {
            return null;
        }

        return trim(($legal['company'] ?? '') !== '' ? $legal['company']."\n".$address : $address);
    }
}
