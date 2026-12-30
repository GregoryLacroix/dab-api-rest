<?php

namespace App\Controller;

use App\Entity\ProgressBook;
use App\Entity\ProgressEntry;
use App\Entity\User;
use App\Repository\OrderRepository;
use App\Repository\ProgressBookRepository;
use App\Repository\QuoteRequestRepository;
use App\Service\ProgressService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Carnet de suivi : page du client (lien secret), « Mon compte », et gestion des étapes dans le back-office
final class ProgressController extends ApiController
{
    public function __construct(
        private readonly ProgressService $service,
        private readonly ProgressBookRepository $books,
        private readonly OrderRepository $orders,
        private readonly QuoteRequestRepository $quotes,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** Page du carnet : /carnet/{token} (lien reçu par e-mail ou depuis « Mon compte ») */
    #[Route('/api/progress/{token}', name: 'api_progress', requirements: ['token' => '[a-f0-9]{24}'], methods: ['GET'])]
    public function show(string $token): JsonResponse
    {
        $book = $this->service->isEnabled() ? $this->books->findOneBy(['token' => $token]) : null;
        if ($book === null || $book->getEntries() === []) {
            throw new NotFoundHttpException('Carnet introuvable.');
        }

        return new JsonResponse($book->toPublicArray(), 200, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }

    #[Route('/api/auth/me/progress', name: 'api_account_progress', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function mine(): JsonResponse
    {
        $user = $this->getUser();
        \assert($user instanceof User);
        if (!$this->service->isEnabled()) {
            return new JsonResponse(['enabled' => false, 'data' => []]);
        }
        $quotes = $user->isVerified() ? $this->quotes->findByEmail($user->getEmail()) : [];
        $books = array_filter($this->books->forPerson($this->orders->findForPerson($user), $quotes), static fn (ProgressBook $b) => $b->getEntries() !== []);

        return new JsonResponse(['enabled' => true, 'data' => array_values(array_map(static fn (ProgressBook $b) => $b->toPublicArray(), $books))], 200, ['Cache-Control' => 'no-store']);
    }

    // --- Back-office

    #[Route('/api/admin/progress', name: 'api_admin_progress', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function list(Request $request): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $perPage = min(50, max(5, $request->query->getInt('perPage', 20)));
        [$items, $total] = $this->books->latest($page, $perPage);

        return new JsonResponse([
            'enabled' => $this->service->isEnabled(),
            'data' => array_map(static fn (ProgressBook $b) => $b->toAdminArray(), $items),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'pageCount' => max(1, (int) ceil($total / $perPage))],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** Ouvre le carnet d'une commande ou d'un devis : ?ref=CMD-1042 -> { reference, customer, book (ou null) } */
    #[Route('/api/admin/progress/lookup', name: 'api_admin_progress_lookup', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function lookup(Request $request): JsonResponse
    {
        $ref = (string) $request->query->get('ref', '');
        [$order, $quote] = $this->service->resolve($ref);
        $book = $this->service->find($ref);
        $preview = $book ?? new ProgressBook($order, $quote); // non enregistré : pour le titre et le client

        return new JsonResponse([
            'reference' => $preview->getReference(),
            'kind' => $order !== null ? 'order' : 'quote',
            'title' => $preview->displayTitle(),
            'customer' => ['name' => $preview->getCustomerName(), 'email' => $preview->getEmail()],
            'book' => $book?->toAdminArray(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** Nouvelle étape (multipart) : ref, step, message, notify (1/0), photo */
    #[Route('/api/admin/progress/entries', name: 'api_admin_progress_entries_create', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function add(Request $request): JsonResponse
    {
        $notify = \in_array($request->request->get('notify'), ['1', 'true', 'on'], true);
        $entry = $this->service->addEntry((string) $request->request->get('ref', ''), $request->request->all(), $request->files->get('photo'), $notify);

        $book = $entry->getBook()->toAdminArray();
        if ($notify && $entry->getNotifiedAt() === null) {
            $book['mailError'] = $this->service->lastMailError() ?? 'L’e-mail n’a pas pu être envoyé.';
        }

        return new JsonResponse($book, 201);
    }

    #[Route('/api/admin/progress/entries/{id}', name: 'api_admin_progress_entries_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function edit(int $id, Request $request): JsonResponse
    {
        $entry = $this->entry($id);
        $this->service->editEntry($entry, $this->body($request));

        return new JsonResponse($entry->getBook()->toAdminArray());
    }

    #[Route('/api/admin/progress/entries/{id}/notify', name: 'api_admin_progress_entries_notify', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function notify(int $id): JsonResponse
    {
        $entry = $this->entry($id);

        $sent = $this->service->notify($entry);

        return new JsonResponse(['sent' => $sent, 'error' => $sent ? null : $this->service->lastMailError(), 'book' => $entry->getBook()->toAdminArray()]);
    }

    #[Route('/api/admin/progress/entries/{id}', name: 'api_admin_progress_entries_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(int $id): JsonResponse
    {
        $this->service->deleteEntry($this->entry($id));

        return new JsonResponse(null, 204);
    }

    #[Route('/api/admin/progress/{id}', name: 'api_admin_progress_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function rename(int $id, Request $request): JsonResponse
    {
        $book = $this->books->find($id) ?? throw new NotFoundHttpException('Carnet introuvable.');
        $this->service->setTitle($book, $this->body($request)['title'] ?? null);

        return new JsonResponse($book->toAdminArray());
    }

    private function entry(int $id): ProgressEntry
    {
        return $this->em->find(ProgressEntry::class, $id) ?? throw new NotFoundHttpException('Étape introuvable.');
    }
}
