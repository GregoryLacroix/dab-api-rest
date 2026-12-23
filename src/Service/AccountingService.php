<?php

namespace App\Service;

use App\Entity\GiftCard;
use App\Entity\Order;
use App\Entity\QuoteRequest;
use App\Repository\OrderRepository;
use App\Repository\QuoteRequestRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Recettes encaissées (micro-entreprise : on déclare ce qui est encaissé, à la date d'encaissement) :
 * - commandes payées, moins les remboursements à leur date ; carte cadeau vendue = encaissement à sa vente (la commande
 *   payée ensuite avec la carte n'en compte que le reste, son total étant déjà net de la carte) ;
 * - fresques sur devis : acompte et solde ; ateliers : commandes « atelier ».
 * Deux catégories, déclarées séparément à l'URSSAF : ventes de marchandises (galets, port, emballage, cartes cadeaux) et
 * prestations de services (fresques, ateliers). Toutes les dates et tous les mois sont en heure de Paris.
 */
final class AccountingService
{
    public const SALES = 'sales';
    public const SERVICES = 'services';
    public const CATEGORY_LABELS = [self::SALES => 'Vente de marchandises', self::SERVICES => 'Prestation de services'];
    public const HEADERS = ['Date', 'Type', 'N° pièce', 'Commande / devis', 'Client', 'Pays', 'Articles', 'Remise lot', 'Code promo', 'Carte cadeau',
        'Emballage cadeau', 'Livraison', 'Total TTC', 'Paiement', 'Catégorie'];

    private \DateTimeZone $paris;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly QuoteRequestRepository $quotes,
        private readonly InvoiceService $invoices,
        private readonly EntityManagerInterface $em,
    ) {
        $this->paris = new \DateTimeZone('Europe/Paris');
    }

    public function paris(): \DateTimeZone
    {
        return $this->paris;
    }

    /**
     * Écritures entre deux instants (UTC, fin exclue), triées par date.
     *
     * @return list<array{at: \DateTimeImmutable, category: string, cents: int, cells: string[]}>
     */
    public function entries(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $in = static fn (?\DateTimeImmutable $at) => $at !== null && $at >= $from && $at < $to;
        $rows = [];
        foreach ($this->orders->findForAccounting($from, $to) as $o) {
            $cat = $o->getWorkshop() !== null ? self::SERVICES : self::SALES;
            if ($in($o->getPaidAt()) && $o->getTotalCents() !== 0) {
                $rows[] = $this->row($o->getPaidAt(), $cat, $o->getTotalCents(), $this->line($o, 1, 'Facture', $o->getInvoiceNumber(), $o->getPaidAt()));
            }
            foreach ($o->getRefunds() as $r) {
                $at = new \DateTimeImmutable($r['at']);
                if (($r['status'] ?? 'done') === 'done' && $in($at)) {
                    $rows[] = $this->row($at, $cat, -(int) $r['amountCents'], $this->partialLine($o, $r, $at));
                }
            }
            if ($in($o->getRefundedAt())) {
                $partial = $o->getPartialRefundedCents() > 0;
                $cents = $partial ? $o->getFinalRefundCents() : $o->getTotalCents();
                if ($cents !== 0) {
                    $rows[] = $this->row($o->getRefundedAt(), $cat, -$cents, $partial
                        ? $this->balanceLine($o) // solde après remboursements partiels : seul le total a un sens
                        : $this->line($o, -1, 'Avoir', $o->getCreditNoteNumber(), $o->getRefundedAt()));
                }
            }
        }
        foreach ($this->quotes->paidBetween($from, $to) as $q) {
            foreach ([InvoiceService::QUOTE_DEPOSIT => $q->getDepositPaidAt(), InvoiceService::QUOTE_BALANCE => $q->getBalancePaidAt()] as $kind => $at) {
                if ($in($at)) {
                    $rows[] = $this->quoteRow($q, $kind, $at);
                }
            }
        }
        $cards = $this->em->createQueryBuilder()->select('g')->from(GiftCard::class, 'g')
            ->where('g.paidAt >= :from AND g.paidAt < :to')
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)->setParameter('to', $to, Types::DATETIME_IMMUTABLE)
            ->orderBy('g.id', 'ASC')->getQuery()->getResult();
        foreach ($cards as $g) {
            $rows[] = $this->row($g->getPaidAt(), self::SALES, $g->getInitialCents(), [
                $this->day($g->getPaidAt()), 'Carte cadeau vendue', 'CC-'.$g->getId(), '', $g->getBuyerName(), '',
                '', '', '', '', '', '', $this->eur($g->getInitialCents()), 'Carte (Stripe)',
            ]);
        }
        usort($rows, static fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return $rows;
    }

    /**
     * Récapitulatif d'une année civile : chaque mois et chaque trimestre, par catégorie (en euros, remboursements déduits).
     */
    public function year(int $year): array
    {
        $start = new \DateTimeImmutable("$year-01-01 00:00:00", $this->paris);
        $months = [];
        for ($m = 1; $m <= 12; ++$m) {
            $months[$m] = ['month' => \sprintf('%d-%02d', $year, $m), self::SALES => 0, self::SERVICES => 0, 'refunds' => 0, 'count' => 0];
        }
        foreach ($this->entries($start->setTimezone(new \DateTimeZone('UTC')), $start->modify('+1 year')->setTimezone(new \DateTimeZone('UTC'))) as $e) {
            $m = (int) $e['at']->setTimezone($this->paris)->format('n');
            $months[$m][$e['category']] += $e['cents'];
            if ($e['cents'] < 0) {
                $months[$m]['refunds'] += -$e['cents'];
            } else {
                ++$months[$m]['count'];
            }
        }
        $euros = static fn (array $r) => [self::SALES => $r[self::SALES] / 100, self::SERVICES => $r[self::SERVICES] / 100,
            'total' => ($r[self::SALES] + $r[self::SERVICES]) / 100, 'refunds' => $r['refunds'] / 100, 'count' => $r['count']];
        $quarters = [];
        foreach (array_chunk($months, 3) as $i => $chunk) {
            $sum = [self::SALES => 0, self::SERVICES => 0, 'refunds' => 0, 'count' => 0];
            foreach ($chunk as $r) {
                foreach ($sum as $k => $_) {
                    $sum[$k] += $r[$k];
                }
            }
            $quarters[] = ['quarter' => 'T'.($i + 1)] + $euros($sum);
        }
        $total = [self::SALES => 0, self::SERVICES => 0, 'refunds' => 0, 'count' => 0];
        foreach ($months as $r) {
            foreach ($total as $k => $_) {
                $total[$k] += $r[$k];
            }
        }

        return [
            'year' => $year,
            'months' => array_values(array_map(static fn (array $r) => ['month' => $r['month']] + $euros($r), $months)),
            'quarters' => $quarters,
            'total' => $euros($total),
        ];
    }

    /** Années ayant au moins un encaissement (de la première à l'année en cours) */
    public function years(): array
    {
        $first = $this->em->createQuery('SELECT MIN(o.paidAt) FROM App\Entity\Order o')->getSingleScalarResult();
        $now = (int) (new \DateTimeImmutable('now', $this->paris))->format('Y');
        $from = $first ? (int) (new \DateTimeImmutable((string) $first, new \DateTimeZone('UTC')))->setTimezone($this->paris)->format('Y') : $now;

        return range($now, min($from, $now));
    }

    public function eur(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '');
    }

    private function row(\DateTimeImmutable $at, string $category, int $cents, array $cells): array
    {
        $cells[] = self::CATEGORY_LABELS[$category];

        return ['at' => $at, 'category' => $category, 'cents' => $cents, 'cells' => $cells];
    }

    private function day(\DateTimeImmutable $at): string
    {
        return $at->setTimezone($this->paris)->format('d/m/Y');
    }

    private function payment(Order $o): string
    {
        return $o->getStripeSessionId() !== null ? 'Carte (Stripe)' : 'Hors ligne';
    }

    /** @return string[] */
    private function line(Order $o, int $sign, string $type, ?string $number, \DateTimeImmutable $date): array
    {
        $articles = 0;
        foreach ($o->getItems() as $i) {
            $articles += (int) round(((float) ($i['price'] ?? 0)) * 100) * (int) ($i['qty'] ?? 0);
        }
        $type = $o->getWorkshop() !== null ? $type.' (atelier)' : $type;

        return [
            $this->day($date), $type, $number ?? '', $o->getReference(), $o->getCustomerName(), $o->getShippingCountry() ?? '',
            $this->eur($sign * $articles), $this->eur(-$sign * $o->getBundleCents()), $this->eur(-$sign * $o->getPromoCents()), $this->eur(-$sign * $o->getGiftCents()),
            $this->eur($sign * $o->getGiftWrapCents()), $this->eur($sign * $o->getShippingCents()), $this->eur($sign * $o->getTotalCents()), $this->payment($o),
        ];
    }

    /** Avoir d'un remboursement partiel : articles remboursés dans « Articles », autre montant (port, geste…) dans « Livraison » */
    private function partialLine(Order $o, array $r, \DateTimeImmutable $at): array
    {
        $articles = array_sum(array_map(static fn (array $i) => (int) $i['unitCents'] * (int) $i['qty'], $r['items'] ?? []));

        return [
            $this->day($at), 'Avoir partiel', (string) ($r['creditNoteNumber'] ?? ''), $o->getReference(), $o->getCustomerName(), $o->getShippingCountry() ?? '',
            $this->eur(-$articles), '', '', '', '', $this->eur(-(int) ($r['otherCents'] ?? 0)), $this->eur(-(int) $r['amountCents']), $this->payment($o),
        ];
    }

    private function balanceLine(Order $o): array
    {
        return [
            $this->day($o->getRefundedAt()), 'Avoir (solde)', $o->getCreditNoteNumber() ?? '', $o->getReference(), $o->getCustomerName(), $o->getShippingCountry() ?? '',
            '', '', '', '', '', '', $this->eur(-$o->getFinalRefundCents()), $this->payment($o),
        ];
    }

    // Fresques sur devis : facture d'acompte et facture de solde (montant encaissé dans « Articles » et « Total TTC »)
    private function quoteRow(QuoteRequest $q, string $kind, \DateTimeImmutable $at): array
    {
        $deposit = $kind === InvoiceService::QUOTE_DEPOSIT;
        $cents = $deposit ? $q->paidDepositCents() : (int) $q->balanceCents();

        return $this->row($at, self::SERVICES, $cents, [
            $this->day($at), $deposit ? 'Facture d’acompte (fresque)' : 'Facture de solde (fresque)',
            $this->invoices->ensureQuoteNumber($q, $kind), $q->getReference(), $q->getName(),
            (string) ($q->getBillingAddress()['country'] ?? ''), $this->eur($cents), '', '', '', '', '', $this->eur($cents), 'Carte (Stripe)',
        ]);
    }
}
