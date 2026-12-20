<?php

namespace App\Controller;

use App\Entity\DateReminder;
use App\Entity\User;
use App\Repository\DateReminderRepository;
use App\Service\DateReminderService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Rappel des dates importantes : les dates du client (« Mon compte »), et dans le back-office les chiffres et un e-mail de test
final class DateReminderController extends ApiController
{
    public function __construct(
        private readonly DateReminderService $service,
        private readonly DateReminderRepository $reminders,
    ) {
    }

    #[Route('/api/auth/me/reminders', name: 'api_account_reminders', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function list(): JsonResponse
    {
        if (!$this->service->isEnabled()) {
            return new JsonResponse(['enabled' => false, 'data' => []]);
        }
        $today = new \DateTimeImmutable('today');
        $data = array_map(static fn (DateReminder $r) => $r->toArray(DateReminderService::nextOccurrence($r->getDay(), $r->getMonth(), $today)), $this->reminders->forUser($this->user()));
        usort($data, static fn ($a, $b) => $a['next'] <=> $b['next']); // la plus proche d'abord

        return new JsonResponse(['enabled' => true, 'max' => DateReminder::MAX_PER_USER, 'data' => $data], 200, ['Cache-Control' => 'no-store']);
    }

    /** { label, day, month, daysBefore, lang } */
    #[Route('/api/auth/me/reminders', name: 'api_account_reminders_create', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function create(Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $body = $this->body($request);
        $r = $this->service->create($this->user(), $body, (string) ($body['lang'] ?? 'fr'));

        return new JsonResponse($r->toArray(DateReminderService::nextOccurrence($r->getDay(), $r->getMonth(), new \DateTimeImmutable('today'))), 201);
    }

    #[Route('/api/auth/me/reminders/{id}', name: 'api_account_reminders_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function update(int $id, Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $r = $this->mine($id);
        $this->service->update($r, $this->body($request));

        return new JsonResponse($r->toArray(DateReminderService::nextOccurrence($r->getDay(), $r->getMonth(), new \DateTimeImmutable('today'))));
    }

    #[Route('/api/auth/me/reminders/{id}', name: 'api_account_reminders_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function delete(int $id): JsonResponse
    {
        $this->service->delete($this->mine($id)); // possible même option désactivée : le client garde la main sur ses données

        return new JsonResponse(null, 204);
    }

    #[Route('/api/admin/reminders', name: 'api_admin_reminders', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function stats(): JsonResponse
    {
        $today = new \DateTimeImmutable('today');
        $soon = 0;
        foreach ($this->reminders->findAll() as $r) { // e-mails qui partiront dans les 30 prochains jours
            $next = DateReminderService::nextOccurrence($r->getDay(), $r->getMonth(), $today);
            $sendOn = $next->modify(sprintf('-%d days', $r->getDaysBefore()));
            if ($sendOn <= $today->modify('+30 days') && $r->getLastSentYear() !== (int) $next->format('Y')) {
                ++$soon;
            }
        }

        return new JsonResponse(['enabled' => $this->service->isEnabled(), 'soon' => $soon] + $this->reminders->stats(), 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/admin/reminders/test', name: 'api_admin_reminders_test', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function test(): JsonResponse
    {
        return new JsonResponse(['sent' => $this->service->sendTest($this->user())]);
    }

    private function user(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }

    private function mine(int $id): DateReminder
    {
        $r = $this->reminders->find($id);
        if ($r === null || $r->getUser()->getId() !== $this->user()->getId()) {
            throw new NotFoundHttpException('Date introuvable.');
        }

        return $r;
    }

    private function ensureEnabled(): void
    {
        if (!$this->service->isEnabled()) {
            throw new NotFoundHttpException('Les rappels de dates ne sont pas proposés pour le moment.');
        }
    }
}
