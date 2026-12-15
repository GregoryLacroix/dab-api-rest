<?php

namespace App\Controller;

use App\Entity\Order;
use App\Repository\OrderRepository;
use App\Repository\QuoteRequestRepository;
use App\Service\InvoiceService;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Export comptable : un fichier CSV (ouvrable dans Excel / LibreOffice) des ventes et des avoirs d'un mois.
final class AccountingController extends ApiController
{
    private const HEADERS = ['Date', 'Type', 'N° pièce', 'Commande / devis', 'Client', 'Pays', 'Articles', 'Remise lot', 'Code promo', 'Carte cadeau',
        'Emballage cadeau', 'Livraison', 'Total TTC', 'Paiement'];

    // ?month=2026-11 (le mois précédent par défaut). Dates et mois en heure de Paris.
    #[Route('/api/admin/accounting.csv', name: 'api_admin_accounting', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function export(Request $request, OrderRepository $orders, QuoteRequestRepository $quotes, InvoiceService $invoices): Response
    {
        $paris = new \DateTimeZone('Europe/Paris');
        $month = (string) $request->query->get('month', (new \DateTimeImmutable('first day of last month', $paris))->format('Y-m'));
        if (!preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $month)) {
            throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Mois invalide (format AAAA-MM).');
        }
        $startParis = new \DateTimeImmutable($month.'-01 00:00:00', $paris);
        $utc = new \DateTimeZone('UTC');
        $from = $startParis->setTimezone($utc);
        $to = $startParis->modify('+1 month')->setTimezone($utc);

        $rows = [];
        foreach ($orders->findForAccounting($from, $to) as $o) {
            if ($o->getPaidAt() !== null && $o->getPaidAt() >= $from && $o->getPaidAt() < $to) {
                $rows[] = [$o->getPaidAt(), $this->line($o, 1, 'Facture', $o->getInvoiceNumber(), $o->getPaidAt(), $paris)];
            }
            foreach ($o->getRefunds() as $r) {
                $at = new \DateTimeImmutable($r['at']);
                if (($r['status'] ?? 'done') === 'done' && $at >= $from && $at < $to) {
                    $rows[] = [$at, $this->partialLine($o, $r, $at, $paris)];
                }
            }
            if ($o->getRefundedAt() !== null && $o->getRefundedAt() >= $from && $o->getRefundedAt() < $to) {
                $rows[] = [$o->getRefundedAt(), $o->getPartialRefundedCents() > 0
                    ? $this->balanceLine($o, $paris) // solde après remboursements partiels : seul le total a un sens
                    : $this->line($o, -1, 'Avoir', $o->getCreditNoteNumber(), $o->getRefundedAt(), $paris)];
            }
        }
        // Fresques sur devis : facture d'acompte et facture de solde (montant encaissé dans « Articles » et « Total TTC »)
        foreach ($quotes->paidBetween($from, $to) as $q) {
            foreach ([InvoiceService::QUOTE_DEPOSIT => $q->getDepositPaidAt(), InvoiceService::QUOTE_BALANCE => $q->getBalancePaidAt()] as $kind => $at) {
                if ($at === null || $at < $from || $at >= $to) {
                    continue;
                }
                $deposit = $kind === InvoiceService::QUOTE_DEPOSIT;
                $cents = $deposit ? $q->paidDepositCents() : (int) $q->balanceCents();
                $rows[] = [$at, [
                    $at->setTimezone($paris)->format('d/m/Y'), $deposit ? 'Facture d’acompte (fresque)' : 'Facture de solde (fresque)',
                    $invoices->ensureQuoteNumber($q, $deposit ? InvoiceService::QUOTE_DEPOSIT : InvoiceService::QUOTE_BALANCE), $q->getReference(), $q->getName(),
                    (string) ($q->getBillingAddress()['country'] ?? ''), $this->eur($cents), '', '', '', '', '', $this->eur($cents), 'Carte (Stripe)',
                ]];
            }
        }
        usort($rows, static fn (array $a, array $b) => $a[0] <=> $b[0]);

        $out = "\xEF\xBB\xBF"; // BOM UTF-8 : Excel affiche correctement les accents
        $out .= $this->csv(self::HEADERS);
        foreach ($rows as [, $line]) {
            $out .= $this->csv($line);
        }

        return new Response($out, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, "comptabilite-$month.csv"),
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @return string[] */
    private function line(Order $o, int $sign, string $type, ?string $number, \DateTimeImmutable $date, \DateTimeZone $tz): array
    {
        $articles = 0;
        foreach ($o->getItems() as $i) {
            $articles += (int) round(((float) ($i['price'] ?? 0)) * 100) * (int) ($i['qty'] ?? 0);
        }

        return [
            $date->setTimezone($tz)->format('d/m/Y'), $type, $number ?? '', $o->getReference(), $o->getCustomerName(), $o->getShippingCountry() ?? '',
            $this->eur($sign * $articles), $this->eur(-$sign * $o->getBundleCents()), $this->eur(-$sign * $o->getPromoCents()), $this->eur(-$sign * $o->getGiftCents()),
            $this->eur($sign * $o->getGiftWrapCents()), $this->eur($sign * $o->getShippingCents()), $this->eur($sign * $o->getTotalCents()),
            $o->getStripeSessionId() !== null ? 'Carte (Stripe)' : 'Hors ligne',
        ];
    }

    /** Avoir d'un remboursement partiel : articles remboursés dans « Articles », autre montant (port, geste…) dans « Livraison » */
    private function partialLine(Order $o, array $r, \DateTimeImmutable $at, \DateTimeZone $tz): array
    {
        $articles = array_sum(array_map(static fn (array $i) => (int) $i['unitCents'] * (int) $i['qty'], $r['items'] ?? []));

        return [
            $at->setTimezone($tz)->format('d/m/Y'), 'Avoir partiel', (string) ($r['creditNoteNumber'] ?? ''), $o->getReference(), $o->getCustomerName(), $o->getShippingCountry() ?? '',
            $this->eur(-$articles), '', '', '', '', $this->eur(-(int) ($r['otherCents'] ?? 0)), $this->eur(-(int) $r['amountCents']),
            $o->getStripeSessionId() !== null ? 'Carte (Stripe)' : 'Hors ligne',
        ];
    }

    private function balanceLine(Order $o, \DateTimeZone $tz): array
    {
        return [
            $o->getRefundedAt()->setTimezone($tz)->format('d/m/Y'), 'Avoir (solde)', $o->getCreditNoteNumber() ?? '', $o->getReference(), $o->getCustomerName(), $o->getShippingCountry() ?? '',
            '', '', '', '', '', '', $this->eur(-$o->getFinalRefundCents()),
            $o->getStripeSessionId() !== null ? 'Carte (Stripe)' : 'Hors ligne',
        ];
    }

    private function eur(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '');
    }

    /** @param string[] $cells */
    private function csv(array $cells): string
    {
        $cells = array_map(static function (string $c): string {
            // Cellule qui commencerait par = + - @ : neutralisée pour qu'un tableur ne l'exécute pas comme une formule (noms saisis par les clients)
            if ($c !== '' && str_contains("=+-@\t\r", $c[0]) && !preg_match('/^-?\d+(,\d+)?$/', $c)) {
                $c = "'".$c;
            }

            return '"'.str_replace('"', '""', $c).'"';
        }, $cells);

        return implode(';', $cells)."\r\n";
    }
}
