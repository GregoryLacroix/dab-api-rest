<?php

namespace App\Controller;

use App\Service\ReplyTemplateService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Réponses toutes faites du back-office : liste et enregistrement de toute la liste
#[Route('/api/admin/reply-templates')]
#[IsGranted('ROLE_ADMIN')]
final class AdminReplyTemplateController extends ApiController
{
    public function __construct(private readonly ReplyTemplateService $templates)
    {
    }

    #[Route('', name: 'api_admin_reply_templates', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['data' => $this->templates->all()]);
    }

    // { items: [{ title, body, kinds: ['messages'|'reviews'|'photos'] }] }
    #[Route('', name: 'api_admin_reply_templates_save', methods: ['PUT'])]
    public function save(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => $this->templates->save($this->body($request)['items'] ?? null)]);
    }
}
