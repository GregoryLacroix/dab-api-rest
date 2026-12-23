<?php

namespace App\Controller;

use App\Service\AccountingService;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Comptabilité : récapitulatif des recettes par mois et trimestre (déclaration URSSAF), et livre des recettes en CSV
// (ouvrable dans Excel / LibreOffice) pour un mois, un trimestre ou une année.
#[IsGranted('ROLE_ADMIN')]
final class AccountingController extends ApiController
{
    public function __construct(private readonly AccountingService $accounting)
    {
    }

    // ?year=2026 (année en cours par défaut)
    #[Route('/api/admin/accounting', name: 'api_admin_accounting_summary', methods: ['GET'])]
    public function summary(Request $request): JsonResponse
    {
        $years = $this->accounting->years();
        $year = (int) $request->query->get('year', (string) $years[0]);
        if ($year < 2000 || $year > 2100) {
            throw new BadRequestHttpException('Année invalide.');
        }

        return new JsonResponse($this->accounting->year($year) + ['years' => $years]);
    }

    // ?month=2026-11 | ?quarter=2026-T4 | ?year=2026 (le mois précédent par défaut). Dates et périodes en heure de Paris.
    #[Route('/api/admin/accounting.csv', name: 'api_admin_accounting', methods: ['GET'])]
    public function export(Request $request): Response
    {
        $paris = $this->accounting->paris();
        $q = $request->query;
        if ($q->has('year')) {
            $label = (string) $q->get('year');
            if (!preg_match('/^20\d\d$/', $label)) {
                throw new BadRequestHttpException('Année invalide (format AAAA).');
            }
            $start = new \DateTimeImmutable($label.'-01-01 00:00:00', $paris);
            $end = $start->modify('+1 year');
        } elseif ($q->has('quarter')) {
            $label = strtoupper((string) $q->get('quarter'));
            if (!preg_match('/^(20\d\d)-T([1-4])$/', $label, $m)) {
                throw new BadRequestHttpException('Trimestre invalide (format AAAA-T1 à AAAA-T4).');
            }
            $start = new \DateTimeImmutable(\sprintf('%s-%02d-01 00:00:00', $m[1], ((int) $m[2] - 1) * 3 + 1), $paris);
            $end = $start->modify('+3 months');
        } else {
            $label = (string) $q->get('month', (new \DateTimeImmutable('first day of last month', $paris))->format('Y-m'));
            if (!preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $label)) {
                throw new BadRequestHttpException('Mois invalide (format AAAA-MM).');
            }
            $start = new \DateTimeImmutable($label.'-01 00:00:00', $paris);
            $end = $start->modify('+1 month');
        }
        $utc = new \DateTimeZone('UTC');
        $entries = $this->accounting->entries($start->setTimezone($utc), $end->setTimezone($utc));

        $out = "\xEF\xBB\xBF"; // BOM UTF-8 : Excel affiche correctement les accents
        $out .= $this->csv(AccountingService::HEADERS);
        $sums = [AccountingService::SALES => 0, AccountingService::SERVICES => 0];
        foreach ($entries as $e) {
            $out .= $this->csv($e['cells']);
            $sums[$e['category']] += $e['cents'];
        }
        // Totaux par catégorie, à reporter dans la déclaration
        $out .= "\r\n";
        foreach ($sums as $cat => $cents) {
            $out .= $this->csv(['', 'Total '.mb_strtolower(AccountingService::CATEGORY_LABELS[$cat]), '', '', '', '', '', '', '', '', '', '', $this->accounting->eur($cents), '', '']);
        }

        return new Response($out, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, "livre-des-recettes-$label.csv"),
            'Cache-Control' => 'no-store',
        ]);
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
