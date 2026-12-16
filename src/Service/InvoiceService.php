<?php

namespace App\Service;

use App\Entity\Order;
use App\Entity\QuoteRequest;
use App\Entity\Setting;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

// Factures des commandes payées : numérotation continue + PDF (bibliothèque FPDF, sans dépendance).
// La numérotation d'une facture doit être chronologique et sans trou (règle comptable) : le numéro est donc attribué
// à la confirmation du paiement (PaymentService), jamais pour une commande abandonnée ou annulée avant paiement.
final class InvoiceService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SiteContent $content,
    ) {
    }

    /** Attribue le prochain numéro de l'année (FA-2026-0001…) s'il n'y en a pas encore ; renvoie le numéro. */
    public function ensureNumber(Order $order): string
    {
        if ($order->getInvoiceNumber() !== null) {
            return $order->getInvoiceNumber();
        }
        $year = ($order->getPaidAt() ?? $order->getCreatedAt())->format('Y');
        $this->assign('FA', 'invoice_counter_', $year, fn (string $n) => $order->setInvoice($n, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));

        return (string) $order->getInvoiceNumber();
    }

    /** Attribue le prochain numéro d'AVOIR de l'année (AV-2026-0001…), série distincte de celle des factures ; renvoie le numéro. */
    public function ensureCreditNoteNumber(Order $order): string
    {
        if ($order->getCreditNoteNumber() !== null) {
            return $order->getCreditNoteNumber();
        }
        $this->ensureNumber($order); // l'avoir renvoie à une facture : elle doit exister
        $year = ($order->getRefundedAt() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y');
        $this->assign('AV', 'credit_counter_', $year, fn (string $n) => $order->setCreditNote($n, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));

        return (string) $order->getCreditNoteNumber();
    }

    /** Contenu du fichier PDF de la facture (attribue le numéro si besoin). */
    public function render(Order $order): string
    {
        return $this->build($order, false);
    }

    /** PDF de l'avoir d'une commande remboursée (attribue les numéros si besoin). */
    public function renderCreditNote(Order $order): string
    {
        return $this->build($order, true);
    }

    /** PDF de l'avoir d'un remboursement PARTIEL (n° $refundId de la commande) ; attribue son numéro si besoin. */
    public function renderPartialCreditNote(Order $order, int $refundId): string
    {
        if ($order->getRefund($refundId) === null) {
            throw new \InvalidArgumentException('Remboursement inconnu.');
        }

        return $this->build($order, true, $refundId);
    }

    /** Numéro d'avoir d'un remboursement partiel (même série AV que les avoirs totaux) */
    public function ensurePartialCreditNoteNumber(Order $order, int $refundId): string
    {
        $refund = $order->getRefund($refundId) ?? throw new \InvalidArgumentException('Remboursement inconnu.');
        if (($refund['creditNoteNumber'] ?? null) !== null) {
            return $refund['creditNoteNumber'];
        }
        $this->ensureNumber($order);
        $year = (new \DateTimeImmutable($refund['at']))->format('Y');
        $this->assign('AV', 'credit_counter_', $year, fn (string $n) => $order->updateRefund($refundId, [
            'creditNoteNumber' => $n, 'creditNotedAt' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DATE_ATOM),
        ]));

        return (string) $order->getRefund($refundId)['creditNoteNumber'];
    }

    public function partialCreditNoteFileName(Order $order, int $refundId): string
    {
        $number = $order->getRefund($refundId)['creditNoteNumber'] ?? $order->getReference().'-'.$refundId;

        return ($order->getLocale() === 'en' ? 'credit-note-' : 'avoir-').$number.'.pdf';
    }

    /**
     * Compteur par année et par série, verrouillé le temps de la transaction : deux opérations simultanées n'obtiennent jamais le même
     * numéro, et un échec d'enregistrement ne laisse pas de trou dans la série (règle comptable).
     *
     * @param callable(string): mixed $apply reçoit le numéro et l'inscrit sur la commande
     */
    private function assign(string $prefix, string $counterKey, string $year, callable $apply): void
    {
        $this->em->wrapInTransaction(function () use ($prefix, $counterKey, $year, $apply): void {
            $key = $counterKey.$year;
            $counter = $this->em->find(Setting::class, $key, LockMode::PESSIMISTIC_WRITE);
            if ($counter === null) {
                $counter = new Setting($key, ['last' => 0]);
                $this->em->persist($counter);
            }
            $next = (int) ($counter->getValue()['last'] ?? 0) + 1;
            $counter->setValue(['last' => $next]);
            $apply(sprintf('%s-%s-%04d', $prefix, $year, $next));
        });
    }

    /** Facture ($credit = false) ou avoir ($credit = true) : même mise en page, montants négatifs pour l'avoir. */
    private function build(Order $order, bool $credit, ?int $refundId = null): string
    {
        $invoiceNumber = $this->ensureNumber($order);
        $partial = $refundId !== null ? $order->getRefund($refundId) : null;
        $number = $partial !== null ? $this->ensurePartialCreditNoteNumber($order, $refundId) : ($credit ? $this->ensureCreditNoteNumber($order) : $invoiceNumber);
        if ($partial !== null) {
            $partial = $order->getRefund($refundId); // avec son numéro
        }
        $legal = $this->content->get()['legal'] ?? [];
        $when = $partial !== null ? new \DateTimeImmutable($partial['creditNotedAt'] ?? $partial['at'])
            : ($credit ? ($order->getCreditNotedAt() ?? $order->getRefundedAt() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            : ($order->getPaidAt() ?? $order->getCreatedAt()));
        $sign = $credit ? -1 : 1;
        $paris = new \DateTimeZone('Europe/Paris');
        // Client anglophone : le document reste une facture française, avec chaque intitulé suivi de sa traduction (« Facture / Invoice »)
        $en = $order->getLocale() === 'en';
        $L = static fn (string $fr, string $english): string => $en ? $fr.' / '.$english : $fr;

        $pdf = new \FPDF('P', 'mm', 'A4');
        $pdf->SetMargins(18, 18, 18);
        $pdf->SetAutoPageBreak(true, 22);
        $pdf->SetTitle($this->t(($credit ? $L('Avoir', 'Credit note') : $L('Facture', 'Invoice')).' '.$number));
        $pdf->SetAuthor($this->t((string) (($legal['company'] ?? '') ?: 'Les galets d’Ambre')));
        $pdf->AddPage();

        // --- En-tête : vendeur à gauche, facture à droite
        $pdf->SetFont('Helvetica', 'B', 16);
        $pdf->SetXY(18, 18);
        $pdf->Cell(110, 8, $this->t('Les galets d’Ambre'), 0, 0);
        $pdf->SetFont('Helvetica', 'B', $en ? 14 : 20); // titre bilingue plus long
        $pdf->Cell(0, 8, $this->t($credit ? $L('AVOIR', 'CREDIT NOTE') : $L('FACTURE', 'INVOICE')), 0, 1, 'R');

        $pdf->SetFont('Helvetica', '', 9);
        $seller = array_values(array_filter([
            $this->field($legal, 'company').(($legal['status'] ?? '') !== '' ? ' ('.$legal['status'].')' : ''),
            $this->field($legal, 'address'),
            'SIRET : '.$this->field($legal, 'siret'),
            'E-mail : '.($this->field($legal, 'email', $this->content->get()['contact']['email'] ?? '')),
            ($legal['phone'] ?? '') !== '' ? 'Tél. : '.$legal['phone'] : null,
        ]));
        $y0 = $pdf->GetY() + 1;
        $pdf->SetXY(18, $y0);
        $pdf->MultiCell(100, 4.6, $this->t(implode("\n", $seller)), 0, 'L');
        $sellerEnd = $pdf->GetY();

        $pdf->SetXY(120, $y0);
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->Cell(0, 5, $this->t('N° '.$number), 0, 1, 'R');
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->SetX(120);
        $pdf->Cell(0, 4.6, $this->t('Date : '.$when->setTimezone($paris)->format('d/m/Y')), 0, 1, 'R');
        $pdf->SetX(120);
        $pdf->Cell(0, 4.6, $this->t($L('Commande', 'Order').' : '.$order->getReference()), 0, 1, 'R');
        if ($credit) {
            $pdf->SetX(120);
            $pdf->Cell(0, 4.6, $this->t($partial !== null
                ? ($en ? 'Facture / Invoice ' : 'Se rapporte à la facture ').$invoiceNumber
                : ($en ? 'Annule / Cancels ' : 'Annule la facture ').$invoiceNumber), 0, 1, 'R');
        }

        // --- Client
        $pdf->SetY(max($sellerEnd, $pdf->GetY()) + 8);
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->Cell(0, 5, $this->t($L('Facturé à', 'Billed to')), 0, 1);
        $pdf->SetFont('Helvetica', '', 10);
        $customer = [$order->getCustomerName(), $order->getCustomerEmail()];
        $relay = $order->relayLines();
        $ship = $relay !== [] ? $relay : $this->addressLines($order->getShippingAddress());
        $pdf->MultiCell(90, 5, $this->t(implode("\n", $customer)), 0, 'L');
        if ($ship !== []) {
            $pdf->Ln(1);
            $pdf->SetFont('Helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->t($relay !== [] ? $L('Livraison en point relais Mondial Relay', 'Mondial Relay pick-up point') : $L('Livraison', 'Delivery')), 0, 1);
            $pdf->SetFont('Helvetica', '', 10);
            $pdf->MultiCell(90, 5, $this->t(implode("\n", $ship)), 0, 'L');
        }

        // --- Lignes
        $pdf->Ln(8);
        $x = 18;
        $w = $en ? ['name' => 82, 'qty' => 20, 'unit' => 36, 'total' => 36] : ['name' => 92, 'qty' => 18, 'unit' => 32, 'total' => 32];
        $pdf->SetFont('Helvetica', 'B', $en ? 8 : 9);
        $pdf->SetFillColor(238, 232, 220);
        $pdf->Cell($w['name'], 7, $this->t($L('Désignation', 'Description')), 0, 0, 'L', true);
        $pdf->Cell($w['qty'], 7, $this->t($L('Qté', 'Qty')), 0, 0, 'R', true);
        $pdf->Cell($w['unit'], 7, $this->t($en ? 'P.U. TTC / Unit price' : 'Prix unitaire TTC'), 0, 0, 'R', true);
        $pdf->Cell($w['total'], 7, $this->t($en ? 'Total TTC / incl. VAT' : 'Total TTC'), 0, 1, 'R', true);

        $pdf->SetFont('Helvetica', '', 10);
        $itemsCents = 0;
        if ($partial !== null) {
            // Avoir partiel : seulement les articles remboursés, et l'éventuel autre montant (frais de port, geste commercial…)
            $orderItems = $order->getItems();
            foreach ($partial['items'] ?? [] as $i) {
                $label = AppMailer::itemName($orderItems[$i['index']] ?? ['name' => $i['name']], $en ? 'en' : 'fr');
                $this->row($pdf, $x, $w, $label, (string) $i['qty'], $this->eur(-(int) $i['unitCents']), $this->eur(-(int) $i['unitCents'] * (int) $i['qty']));
            }
            if (($partial['otherCents'] ?? 0) > 0) {
                $label = $L('Remboursement', 'Refund').(($partial['reason'] ?? null) ? ' – '.$partial['reason'] : '');
                $this->row($pdf, $x, $w, $label, '1', $this->eur(-(int) $partial['otherCents']), $this->eur(-(int) $partial['otherCents']));
            }
            $totalCents = -(int) $partial['amountCents'];
        } else {
        foreach ($order->getItems() as $item) {
            $qty = (int) $item['qty'];
            $unitCents = (int) round(((float) $item['price']) * 100);
            $lineCents = $unitCents * $qty;
            $itemsCents += $lineCents;
            $label = AppMailer::itemName($item, $en ? 'en' : 'fr');
            $summary = trim((string) ($item['custom']['summary'] ?? ''));
            if ($summary !== '') {
                $label .= ' ('.$summary.')';
            }
            $this->row($pdf, $x, $w, $label, (string) $qty, $this->eur($sign * $unitCents), $this->eur($sign * $lineCents));
        }
        // Emballage cadeau (option payante)
        if ($order->hasGiftWrap() && $order->getGiftWrapCents() > 0) {
            $this->row($pdf, $x, $w, $L('Emballage cadeau', 'Gift wrapping'), '1', $this->eur($sign * $order->getGiftWrapCents()), $this->eur($sign * $order->getGiftWrapCents()));
        }
        // Remises (lot, code promo, carte cadeau) : lignes négatives
        if ($order->getBundleCents() > 0) {
            $this->row($pdf, $x, $w, $L('Remise lot', 'Bundle discount').' -'.$order->getBundlePercent().' %', '1', $this->eur(-$sign * $order->getBundleCents()), $this->eur(-$sign * $order->getBundleCents()));
        }
        if ($order->getPromoCents() > 0) {
            $label = $L('Code promo', 'Promo code').' '.$order->getPromoCode();
            $this->row($pdf, $x, $w, $label, '1', $this->eur(-$sign * $order->getPromoCents()), $this->eur(-$sign * $order->getPromoCents()));
        }
        if ($order->getGiftCents() > 0) {
            $this->row($pdf, $x, $w, $L('Carte cadeau', 'Gift card'), '1', $this->eur(-$sign * $order->getGiftCents()), $this->eur(-$sign * $order->getGiftCents()));
        }
        // Frais de port éventuels : différence entre le total encaissé et le total des articles (remises déduites)
        $shippingCents = $order->getTotalCents() - ($itemsCents - $order->getDiscountCents()) - $order->getGiftWrapCents();
        if ($shippingCents > 0) {
            $label = $order->deliveryLabel() !== null ? $L($order->deliveryLabel(), (string) $order->deliveryLabel(true)) : $L('Livraison', 'Delivery');
            $this->row($pdf, $x, $w, $label, '1', $this->eur($sign * $shippingCents), $this->eur($sign * $shippingCents));
        }
        $totalCents = $sign * $order->getTotalCents();
        // Avoir du solde après des remboursements partiels : ce qui a déjà été rendu (avec ses avoirs) n'est pas remboursé une 2e fois
        if ($credit && $order->getPartialRefundedCents() > 0) {
            $numbers = array_filter(array_map(static fn (array $r) => $r['creditNoteNumber'] ?? null, $order->getRefunds()));
            $label = $L('Déjà remboursé', 'Already refunded').($numbers !== [] ? ' ('.implode(', ', $numbers).')' : '');
            $this->row($pdf, $x, $w, $label, '1', $this->eur($order->getPartialRefundedCents()), $this->eur($order->getPartialRefundedCents()));
            $totalCents = -$order->getFinalRefundCents();
        }
        }

        // --- Total
        $pdf->Ln(2);
        $pdf->SetDrawColor(160, 150, 130);
        $pdf->Line($x, $pdf->GetY(), $x + array_sum($w), $pdf->GetY());
        $pdf->Ln(2);
        $pdf->SetFont('Helvetica', 'B', 12);
        $pdf->Cell($w['name'] + $w['qty'] + $w['unit'], 8, $this->t($credit ? $L('Total TTC remboursé (euros)', 'Total refunded incl. VAT') : $L('Total TTC (euros)', 'Total incl. VAT')), 0, 0, 'R');
        $pdf->Cell($w['total'], 8, $this->t($this->eur($totalCents)), 0, 1, 'R');

        // --- Mentions
        $pdf->Ln(4);
        $pdf->SetFont('Helvetica', '', 9);
        $vat = trim((string) ($legal['vatNote'] ?? ''));
        if ($vat !== '') {
            $pdf->MultiCell(0, 4.6, $this->t($vat), 0, 'L');
        }
        if ($partial !== null) {
            $paidLine = 'Avoir établi suite au remboursement partiel de la facture '.$invoiceNumber
                .' du '.($order->getPaidAt() ?? $order->getCreatedAt())->setTimezone($paris)->format('d/m/Y')
                .'. Remboursement effectué le '.(new \DateTimeImmutable($partial['at']))->setTimezone($paris)->format('d/m/Y').' sur le moyen de paiement d’origine.';
        } elseif ($credit) {
            $paidLine = 'Avoir établi suite au remboursement '.($order->getPartialRefundedCents() > 0 ? 'du solde' : 'intégral').' de la facture '.$invoiceNumber
                .' du '.($order->getPaidAt() ?? $order->getCreatedAt())->setTimezone($paris)->format('d/m/Y')
                .($order->getRefundedAt() !== null ? '. Remboursement effectué le '.$order->getRefundedAt()->setTimezone($paris)->format('d/m/Y').' sur le moyen de paiement d’origine.' : '.');
        } else {
            $paidLine = $order->getPaidAt() !== null
                ? 'Facture acquittée : payée le '.$order->getPaidAt()->setTimezone($paris)->format('d/m/Y').' par paiement en ligne sécurisé.'
                : 'Facture acquittée.';
        }
        $pdf->MultiCell(0, 4.6, $this->t($paidLine), 0, 'L');
        if ($en) {
            // Traduction des mentions (le texte français fait foi)
            $paidDate = ($order->getPaidAt() ?? $order->getCreatedAt())->setTimezone($paris)->format('d/m/Y');
            $english = $partial !== null
                ? 'Credit note issued following the partial refund of invoice '.$invoiceNumber.' dated '.$paidDate.'. Refunded on '
                    .(new \DateTimeImmutable($partial['at']))->setTimezone($paris)->format('d/m/Y').' to the original payment method.'
                : ($credit
                ? 'Credit note issued following the '.($order->getPartialRefundedCents() > 0 ? 'refund of the balance' : 'full refund').' of invoice '.$invoiceNumber.' dated '.$paidDate.'.'
                    .($order->getRefundedAt() !== null ? ' Refunded on '.$order->getRefundedAt()->setTimezone($paris)->format('d/m/Y').' to the original payment method.' : '')
                : ($order->getPaidAt() !== null ? 'Invoice paid on '.$paidDate.' by secure online payment.' : 'Invoice paid.'));
            if (str_contains($vat, '293 B')) {
                $english = 'VAT not applicable (article 293 B of the French tax code). '.$english;
            }
            $pdf->SetFont('Helvetica', 'I', 9);
            $pdf->MultiCell(0, 4.6, $this->t($english), 0, 'L');
            $pdf->SetFont('Helvetica', '', 9);
        }

        // Pied de page : jamais de saut de page pour lui (2 lignes de plus pour la traduction anglaise)
        $pdf->SetAutoPageBreak(false);
        $pdf->SetY($en ? -32 : -28);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->SetTextColor(110, 100, 85);
        $pdf->MultiCell(0, 4, $this->t(
            'Les galets d’Ambre – '.$this->field($legal, 'company').' – SIRET '.$this->field($legal, 'siret')."\n".
            ($partial !== null ? 'Cet avoir réduit la facture '.$invoiceNumber.' du montant indiqué.'
                : ($credit ? 'Cet avoir annule la facture '.$invoiceNumber.' pour le montant indiqué.' : 'Conservez cette facture : elle fait office de justificatif d’achat (garanties légales de conformité).'))
            .($en ? "\n".($partial !== null ? 'This credit note reduces invoice '.$invoiceNumber.' by the amount shown.'
                : ($credit ? 'This credit note cancels invoice '.$invoiceNumber.' for the amount shown.' : 'Keep this invoice: it is your proof of purchase (legal guarantee of conformity).')) : '')
        ), 0, 'C');
        $pdf->SetAutoPageBreak(true, 22);

        return $pdf->Output('S');
    }

    public function fileName(Order $order): string
    {
        return ($order->getLocale() === 'en' ? 'invoice-' : 'facture-').($order->getInvoiceNumber() ?? $order->getReference()).'.pdf';
    }

    public function creditNoteFileName(Order $order): string
    {
        return ($order->getLocale() === 'en' ? 'credit-note-' : 'avoir-').($order->getCreditNoteNumber() ?? $order->getReference()).'.pdf';
    }

    // ------------------------------------------------------------------ fresques sur devis : acompte et solde

    public const QUOTE_DEPOSIT = 'deposit';
    public const QUOTE_BALANCE = 'balance';

    /** Numéro de la facture d'acompte ou de solde d'un devis, dans la même série que les factures de la boutique (FA-2026-0001…). */
    public function ensureQuoteNumber(QuoteRequest $quote, string $kind): string
    {
        $balance = $kind === self::QUOTE_BALANCE;
        $paidAt = $balance ? $quote->getBalancePaidAt() : $quote->getDepositPaidAt();
        if ($paidAt === null) {
            throw new \LogicException($balance ? 'Solde non réglé : pas de facture de solde.' : 'Acompte non réglé : pas de facture d’acompte.');
        }
        $existing = $balance ? $quote->getBalanceInvoiceNumber() : $quote->getDepositInvoiceNumber();
        if ($existing !== null) {
            return $existing;
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->assign('FA', 'invoice_counter_', $paidAt->format('Y'), $balance
            ? fn (string $n) => $quote->setBalanceInvoice($n, $now)
            : fn (string $n) => $quote->setDepositInvoice($n, $now));

        return (string) ($balance ? $quote->getBalanceInvoiceNumber() : $quote->getDepositInvoiceNumber());
    }

    public function quoteFileName(QuoteRequest $quote, string $kind): string
    {
        $en = $quote->getLang() === 'en';
        $number = ($kind === self::QUOTE_BALANCE ? $quote->getBalanceInvoiceNumber() : $quote->getDepositInvoiceNumber()) ?? $quote->getReference();

        return ($kind === self::QUOTE_BALANCE ? ($en ? 'invoice-' : 'facture-solde-') : ($en ? 'deposit-invoice-' : 'facture-acompte-')).$number.'.pdf';
    }

    /**
     * Facture d'acompte (au paiement de l'acompte) ou facture de solde (fresque terminée et soldée) d'un devis.
     * La facture de solde reprend le prix total de la fresque et déduit l'acompte déjà facturé.
     */
    public function renderQuote(QuoteRequest $quote, string $kind): string
    {
        $balance = $kind === self::QUOTE_BALANCE;
        // Facture d'acompte d'abord (numéro antérieur à celui du solde), même pour un ancien devis qui n'en avait pas encore
        $depositNumber = $balance && $quote->getDepositPaidAt() !== null ? $this->ensureQuoteNumber($quote, self::QUOTE_DEPOSIT) : null;
        $number = $this->ensureQuoteNumber($quote, $kind);
        $paidAt = $balance ? $quote->getBalancePaidAt() : $quote->getDepositPaidAt();
        $legal = $this->content->get()['legal'] ?? [];
        $paris = new \DateTimeZone('Europe/Paris');
        $en = $quote->getLang() === 'en';
        $L = static fn (string $fr, string $english): string => $en ? $fr.' / '.$english : $fr;
        $title = $balance ? $L('FACTURE DE SOLDE', 'FINAL INVOICE') : $L('FACTURE D’ACOMPTE', 'DEPOSIT INVOICE');

        $pdf = new \FPDF('P', 'mm', 'A4');
        $pdf->SetMargins(18, 18, 18);
        $pdf->SetAutoPageBreak(true, 22);
        $pdf->SetTitle($this->t($title.' '.$number));
        $pdf->SetAuthor($this->t((string) (($legal['company'] ?? '') ?: 'Les galets d’Ambre')));
        $pdf->AddPage();

        // --- En-tête : vendeur à gauche, facture à droite
        $pdf->SetFont('Helvetica', 'B', 16);
        $pdf->SetXY(18, 18);
        $pdf->Cell(90, 8, $this->t('Les galets d’Ambre'), 0, 0);
        $pdf->SetFont('Helvetica', 'B', $en ? 12 : 16);
        $pdf->Cell(0, 8, $this->t($title), 0, 1, 'R');
        $pdf->SetFont('Helvetica', '', 9);
        $seller = array_values(array_filter([
            $this->field($legal, 'company').(($legal['status'] ?? '') !== '' ? ' ('.$legal['status'].')' : ''),
            $this->field($legal, 'address'),
            'SIRET : '.$this->field($legal, 'siret'),
            'E-mail : '.($this->field($legal, 'email', $this->content->get()['contact']['email'] ?? '')),
            ($legal['phone'] ?? '') !== '' ? 'Tél. : '.$legal['phone'] : null,
        ]));
        $y0 = $pdf->GetY() + 1;
        $pdf->SetXY(18, $y0);
        $pdf->MultiCell(100, 4.6, $this->t(implode("\n", $seller)), 0, 'L');
        $sellerEnd = $pdf->GetY();
        $pdf->SetXY(120, $y0);
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->Cell(0, 5, $this->t('N° '.$number), 0, 1, 'R');
        $pdf->SetFont('Helvetica', '', 9);
        foreach (array_filter([
            'Date : '.$paidAt->setTimezone($paris)->format('d/m/Y'),
            $L('Devis', 'Quote').' : '.$quote->getReference(),
            $depositNumber !== null ? $L('Acompte', 'Deposit').' : '.$depositNumber : null,
        ]) as $line) {
            $pdf->SetX(120);
            $pdf->Cell(0, 4.6, $this->t($line), 0, 1, 'R');
        }

        // --- Client
        $pdf->SetY(max($sellerEnd, $pdf->GetY()) + 8);
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->Cell(0, 5, $this->t($L('Facturé à', 'Billed to')), 0, 1);
        $pdf->SetFont('Helvetica', '', 10);
        $address = $this->addressLines($quote->getBillingAddress());
        if ($address !== [] && trim((string) ($quote->getBillingAddress()['name'] ?? '')) !== '') {
            array_shift($address); // nom saisi chez Stripe : remplacé par celui de la demande, suivi de l'e-mail
        }
        $pdf->MultiCell(90, 5, $this->t(implode("\n", array_merge([$quote->getName(), $quote->getEmail()], $address))), 0, 'L');

        // --- Prestation
        $details = array_filter([
            $L($quote->getProjectType() === 'exterieur' ? 'extérieur' : 'intérieur', $quote->getProjectType() === 'exterieur' ? 'outdoor' : 'indoor'),
            $quote->getWidthCm() && $quote->getHeightCm() ? $quote->getWidthCm().' × '.$quote->getHeightCm().' cm' : null,
            $quote->getLocation(),
        ]);
        $mural = $L('Fresque murale peinte à la main', 'Hand-painted mural').' ('.implode(', ', $details).')';
        $amount = (int) $quote->getAmountCents();
        $deposit = $quote->paidDepositCents();

        $pdf->Ln(8);
        $x = 18;
        $w = $en ? ['name' => 82, 'qty' => 20, 'unit' => 36, 'total' => 36] : ['name' => 92, 'qty' => 18, 'unit' => 32, 'total' => 32];
        $pdf->SetFont('Helvetica', 'B', $en ? 8 : 9);
        $pdf->SetFillColor(238, 232, 220);
        $pdf->Cell($w['name'], 7, $this->t($L('Désignation', 'Description')), 0, 0, 'L', true);
        $pdf->Cell($w['qty'], 7, $this->t($L('Qté', 'Qty')), 0, 0, 'R', true);
        $pdf->Cell($w['unit'], 7, $this->t($en ? 'P.U. TTC / Unit price' : 'Prix unitaire TTC'), 0, 0, 'R', true);
        $pdf->Cell($w['total'], 7, $this->t($en ? 'Total TTC / incl. VAT' : 'Total TTC'), 0, 1, 'R', true);
        $pdf->SetFont('Helvetica', '', 10);
        if ($balance) {
            $this->row($pdf, $x, $w, $mural, '1', $this->eur($amount), $this->eur($amount));
            if ($deposit > 0) {
                $label = $L('Acompte déjà réglé', 'Deposit already paid').($depositNumber !== null ? ' ('.$L('facture', 'invoice').' '.$depositNumber.')' : '');
                $this->row($pdf, $x, $w, $label, '1', $this->eur(-$deposit), $this->eur(-$deposit));
            }
            $total = $amount - $deposit;
        } else {
            $label = $L('Acompte de '.$quote->getDepositPercent().' %', $quote->getDepositPercent().' % deposit').' – '.$mural
                ."\n".$L('Montant total du devis : ', 'Total quote amount: ').$this->eur($amount).' TTC';
            $this->row($pdf, $x, $w, $label, '1', $this->eur($deposit), $this->eur($deposit));
            $total = $deposit;
        }

        // --- Total
        $pdf->Ln(2);
        $pdf->SetDrawColor(160, 150, 130);
        $pdf->Line($x, $pdf->GetY(), $x + array_sum($w), $pdf->GetY());
        $pdf->Ln(2);
        $pdf->SetFont('Helvetica', 'B', 12);
        $pdf->Cell($w['name'] + $w['qty'] + $w['unit'], 8, $this->t($balance ? $L('Solde réglé TTC (euros)', 'Balance paid incl. VAT') : $L('Acompte réglé TTC (euros)', 'Deposit paid incl. VAT')), 0, 0, 'R');
        $pdf->Cell($w['total'], 8, $this->t($this->eur($total)), 0, 1, 'R');

        // --- Mentions
        $pdf->Ln(4);
        $pdf->SetFont('Helvetica', '', 9);
        $vat = trim((string) ($legal['vatNote'] ?? ''));
        if ($vat !== '') {
            $pdf->MultiCell(0, 4.6, $this->t($vat), 0, 'L');
        }
        $date = $paidAt->setTimezone($paris)->format('d/m/Y');
        $rest = $amount - $deposit;
        $pdf->MultiCell(0, 4.6, $this->t($balance
            ? 'Facture acquittée : solde payé le '.$date.' par paiement en ligne sécurisé. Prix total de la fresque : '.$this->eur($amount).' TTC.'
            : 'Facture d’acompte acquittée : payée le '.$date.' par paiement en ligne sécurisé. Le solde de '.$this->eur($rest).' TTC fera l’objet d’une facture de solde à la fin de la réalisation.'), 0, 'L');
        if ($en) {
            $english = $balance
                ? 'Invoice paid: balance paid on '.$date.' by secure online payment. Total price of the mural: '.$this->eur($amount).' incl. VAT.'
                : 'Deposit invoice paid on '.$date.' by secure online payment. The balance of '.$this->eur($rest).' incl. VAT will be invoiced when the mural is completed.';
            if (str_contains($vat, '293 B')) {
                $english = 'VAT not applicable (article 293 B of the French tax code). '.$english;
            }
            $pdf->SetFont('Helvetica', 'I', 9);
            $pdf->MultiCell(0, 4.6, $this->t($english), 0, 'L');
        }

        $pdf->SetAutoPageBreak(false);
        $pdf->SetY($en ? -28 : -24);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->SetTextColor(110, 100, 85);
        $pdf->MultiCell(0, 4, $this->t('Les galets d’Ambre – '.$this->field($legal, 'company').' – SIRET '.$this->field($legal, 'siret')
            ."\n".'Conservez cette facture : elle fait office de justificatif de paiement.'
            .($en ? "\n".'Keep this invoice: it is your proof of payment.' : '')), 0, 'C');
        $pdf->SetAutoPageBreak(true, 22);

        return $pdf->Output('S');
    }

    // ---------------------------------------------------------------------------------------------------------------------

    /** Une ligne de tableau dont la désignation peut passer sur plusieurs lignes. */
    private function row(\FPDF $pdf, float $x, array $w, string $name, string $qty, string $unit, string $total): void
    {
        $y = $pdf->GetY();
        $pdf->SetXY($x, $y);
        $pdf->MultiCell($w['name'], 6, $this->t($name), 0, 'L');
        $h = max(6, $pdf->GetY() - $y);
        $pdf->SetXY($x + $w['name'], $y);
        $pdf->Cell($w['qty'], $h, $this->t($qty), 0, 0, 'R');
        $pdf->Cell($w['unit'], $h, $this->t($unit), 0, 0, 'R');
        $pdf->Cell($w['total'], $h, $this->t($total), 0, 1, 'R');
        $pdf->SetY($y + $h);
    }

    private function eur(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ').' €';
    }

    /** Champ légal ; s'il n'est pas encore rempli dans le back-office, un repère visible plutôt qu'un blanc. */
    private function field(array $legal, string $key, string $fallback = ''): string
    {
        $value = trim((string) ($legal[$key] ?? ''));

        return $value !== '' ? $value : ($fallback !== '' ? $fallback : '[à compléter]');
    }

    /** @return string[] */
    private function addressLines(?array $a): array
    {
        if ($a === null) {
            return [];
        }
        $city = trim(($a['postalCode'] ?? '').' '.($a['city'] ?? ''));

        return array_values(array_filter([$a['name'] ?? null, $a['line1'] ?? null, $a['line2'] ?? null, $city, $a['state'] ?? null, $a['country'] ?? null],
            static fn ($l) => \is_string($l) && trim($l) !== ''));
    }

    /** FPDF (polices standard) attend du Windows-1252 : accents et « € » passent, les caractères exotiques deviennent « ? ». */
    private function t(string $utf8): string
    {
        return mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8');
    }
}
