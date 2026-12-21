<?php

namespace App\Controller;

use App\Service\SiteContent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Simulation de fresque : sert l'image d'un motif par /api/… pour qu'elle reçoive les en-têtes CORS (Nelmio).
 * Sans eux, le navigateur refuserait d'exporter l'image composée (photo du mur + motif) jointe à la demande de devis.
 * Seuls les fichiers du dossier public/uploads sont servis.
 */
final class MuralMotifController extends ApiController
{
    public function __construct(
        private readonly SiteContent $content,
        #[Autowire('%kernel.project_dir%/public/uploads')] private readonly string $dir,
    ) {
    }

    #[Route('/api/mural-motifs/{index}', name: 'api_mural_motif', requirements: ['index' => '\d{1,2}'], methods: ['GET'])]
    public function motif(int $index): BinaryFileResponse
    {
        $motif = $this->content->isEnabled('muralSimulator') ? ($this->content->get()['muralSimulator']['motifs'][$index] ?? null) : null;
        $path = (string) parse_url((string) ($motif['src'] ?? ''), \PHP_URL_PATH);
        $file = $this->dir.'/'.basename($path);
        if ($motif === null || !str_contains($path, '/uploads/') || !preg_match('~^[\w.-]+\.(webp|png|jpe?g|gif)$~i', basename($path)) || !is_file($file)) {
            throw new NotFoundHttpException('Motif introuvable.');
        }
        $res = new BinaryFileResponse($file);
        $res->setPublic();
        $res->setMaxAge(86400);

        return $res;
    }
}
