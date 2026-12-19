<?php

namespace App\Controller;

use App\Entity\Certificate;
use App\Entity\Order;
use App\Entity\User;
use App\Repository\CertificateRepository;
use App\Repository\OrderRepository;
use App\Service\CertificateService;
use App\Service\ProgressService;
use App\Service\ValidationFailedException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Certificats d'authenticité : vérification publique, « Mon compte », gestion dans le back-office
final class CertificateController extends ApiController
{
    public function __construct(
        private readonly CertificateRepository $certificates,
        private readonly CertificateService $service,
        private readonly OrderRepository $orders,
        private readonly EntityManagerInterface $em,
        private readonly ProgressService $progress,
    ) {
    }

    // Public : la page du certificat (lien du QR code) ; option désactivée -> introuvable
    #[Route('/api/certificates/{code}', name: 'api_certificate', requirements: ['code' => '[A-Za-z0-9]{6,12}'], methods: ['GET'])]
    public function show(string $code): JsonResponse
    {
        $c = $this->certificates->findOneBy(['code' => strtoupper($code)]);
        if ($c === null || !$this->service->isEnabled()) {
            throw new NotFoundHttpException('Certificat introuvable.');
        }

        return new JsonResponse($c->toPublicArray() + [
            'signature' => $this->service->settings()['signature'],
            // Making-of : photos du carnet de suivi de la commande (si les carnets sont activés), sauf certificat annulé
            'makingOf' => $c->isRevoked() ? [] : $this->progress->makingOf($c->getOrderRef()),
        ], 200, ['Cache-Control' => 'no-cache']);
    }

    // « Mon compte » : certificats des commandes du client
    #[Route('/api/auth/me/certificates', name: 'api_account_certificates', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function mine(): JsonResponse
    {
        $user = $this->getUser();
        \assert($user instanceof User);
        if (!$this->service->isEnabled()) {
            return new JsonResponse(['enabled' => false, 'data' => []]);
        }
        $refs = array_map(static fn (Order $o) => $o->getReference(), $this->orders->findForPerson($user));

        return new JsonResponse(['enabled' => true, 'data' => array_map(static fn (Certificate $c) => $c->toPublicArray() + ['order' => $c->getOrderRef()],
            array_filter($this->certificates->forOrders($refs), static fn (Certificate $c) => !$c->isRevoked()))], 200, ['Cache-Control' => 'no-store']);
    }

    // --- Back-office

    // ?q=…&page=… -> { enabled, settings, data, meta }
    #[Route('/api/admin/certificates', name: 'api_admin_certificates', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminIndex(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = min(100, max(1, (int) $request->query->get('perPage', 30)));
        $paginator = new Paginator($this->certificates->search($request->query->getString('q'))->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage), false);
        $total = \count($paginator);

        return new JsonResponse([
            'enabled' => $this->service->isEnabled(),
            'settings' => $this->service->settings(),
            'data' => array_map(static fn (Certificate $c) => $c->toAdminArray(), iterator_to_array($paginator, false)),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'pageCount' => max(1, (int) ceil($total / $perPage))],
        ]);
    }

    // { technique, story, owner, revoked }
    #[Route('/api/admin/certificates/{id}', name: 'api_admin_certificates_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function update(int $id, Request $request): JsonResponse
    {
        $c = $this->certificates->find($id) ?? throw new NotFoundHttpException('Certificat introuvable.');
        $d = $this->body($request);
        $text = static fn (string $k) => trim(\is_string($d[$k] ?? null) ? str_replace("\r\n", "\n", $d[$k]) : '');
        $errors = [];
        if (mb_strlen($text('technique')) > 400) {
            $errors['technique'] = '400 caractères au maximum.';
        }
        if (mb_strlen($text('story')) > 2000) {
            $errors['story'] = '2000 caractères au maximum.';
        }
        if ($text('owner') === '' || mb_strlen($text('owner')) > 60) {
            $errors['owner'] = 'Nom du propriétaire obligatoire (60 caractères maximum).';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        $c->edit($text('technique') ?: null, $text('story') ?: null, $text('owner'), ($d['revoked'] ?? false) === true);
        $this->em->flush();

        return new JsonResponse($c->toAdminArray());
    }

    // Créer les certificats d'une commande payée (commande passée avant l'activation, par exemple) : { order: "CMD-1042" }
    #[Route('/api/admin/certificates/issue', name: 'api_admin_certificates_issue', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function issue(Request $request): JsonResponse
    {
        $ref = strtoupper(trim((string) ($this->body($request)['order'] ?? '')));
        if (!preg_match('/^CMD-\d{1,9}$/', $ref)) {
            throw new ValidationFailedException(['order' => 'Numéro de commande invalide (exemple : CMD-1042).']);
        }
        $id = (int) substr($ref, 4) - Order::REF_OFFSET;
        $order = ($id > 0 ? $this->orders->find($id) : null) ?? throw new ValidationFailedException(['order' => 'Commande introuvable.']);
        if ($order->getPaidAt() === null) {
            throw new ConflictHttpException('Cette commande n’est pas payée : pas de certificat.');
        }
        if ($order->isWorkshop()) {
            throw new ConflictHttpException('Une réservation d’atelier n’a pas de certificat.');
        }

        return new JsonResponse(['data' => array_map(static fn (Certificate $c) => $c->toAdminArray(), $this->service->issueForOrder($order, true))], 201);
    }
}
