<?php

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

// Contrôle de santé pour la supervision (UptimeRobot…) : ne révèle aucun détail interne.
#[Route('/api')]
final class HealthController extends ApiController
{
    public function __construct(
        private readonly Connection $db,
        #[Autowire('%kernel.project_dir%/public/uploads')] private readonly string $uploadsDir,
    ) {
    }

    #[Route('/health', name: 'api_health', methods: ['GET', 'HEAD'])]
    public function health(): JsonResponse
    {
        $checks = ['database' => false, 'uploads' => false];

        try {
            $checks['database'] = (int) $this->db->fetchOne('SELECT 1') === 1;
        } catch (\Throwable) {
        }

        // Le dossier doit exister (suivre le lien symbolique) et accepter les écritures.
        $checks['uploads'] = is_dir($this->uploadsDir) && is_writable($this->uploadsDir);

        $ok = !\in_array(false, $checks, true);
        $res = new JsonResponse(['status' => $ok ? 'ok' : 'error', 'checks' => $checks], $ok ? 200 : 503);
        $res->headers->set('Cache-Control', 'no-store');

        return $res;
    }
}
