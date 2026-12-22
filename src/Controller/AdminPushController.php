<?php

namespace App\Controller;

use App\Entity\PushSubscription;
use App\Entity\User;
use App\Repository\PushSubscriptionRepository;
use App\Service\Push\PushSender;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Notifications du back-office sur les appareils des administrateurs (abonnement par appareil, sujets, essai)
#[Route('/api/admin/push')]
#[IsGranted('ROLE_ADMIN')]
final class AdminPushController extends ApiController
{
    public function __construct(
        private readonly PushSubscriptionRepository $subscriptions,
        private readonly PushSender $sender,
        private readonly EntityManagerInterface $em,
    ) {
    }

    // Clé publique à donner au navigateur, sujets proposés, appareils déjà abonnés
    #[Route('', name: 'api_admin_push', methods: ['GET'])]
    public function info(): JsonResponse
    {
        return new JsonResponse([
            'configured' => $this->sender->isConfigured(),
            'publicKey' => $this->sender->publicKey(),
            'topics' => array_map(static fn (string $k, string $l) => ['key' => $k, 'label' => $l], array_keys(PushSubscription::TOPICS), PushSubscription::TOPICS),
            'devices' => array_map(static fn (PushSubscription $s) => $s->toArray(), $this->subscriptions->findBy([], ['createdAt' => 'ASC'])),
        ]);
    }

    // Abonner cet appareil, ou mettre à jour ses sujets : { endpoint, keys: { p256dh, auth }, topics?, label? }
    #[Route('/subscriptions', name: 'api_admin_push_subscribe', methods: ['POST'])]
    public function subscribe(Request $request): JsonResponse
    {
        $data = $this->body($request);
        $endpoint = (string) ($data['endpoint'] ?? '');
        $p256dh = (string) ($data['keys']['p256dh'] ?? '');
        $auth = (string) ($data['keys']['auth'] ?? '');
        if (strlen($endpoint) > 2000 || !PushSender::isAllowedEndpoint($endpoint)) {
            throw new BadRequestHttpException('Adresse de notification non reconnue.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{80,120}$/', $p256dh) || !preg_match('/^[A-Za-z0-9_-]{16,60}$/', $auth)) {
            throw new BadRequestHttpException('Clés de notification invalides.');
        }
        $user = $this->getUser();
        \assert($user instanceof User);

        $sub = $this->subscriptions->findByEndpoint($endpoint);
        $created = $sub === null;
        if ($created) {
            $sub = new PushSubscription($user, $endpoint);
            $this->em->persist($sub);
        }
        $sub->setUser($user)->setKeys($p256dh, $auth);
        if (isset($data['topics']) && \is_array($data['topics'])) {
            $sub->setTopics(array_map('strval', $data['topics']));
        }
        if (isset($data['label'])) {
            $sub->setLabel((string) $data['label']);
        }
        $this->em->flush();

        return new JsonResponse($sub->toArray(), $created ? 201 : 200);
    }

    // État de cet appareil : { endpoint } → { subscribed, topics }
    #[Route('/subscriptions/lookup', name: 'api_admin_push_lookup', methods: ['POST'])]
    public function lookup(Request $request): JsonResponse
    {
        $sub = $this->subscriptions->findByEndpoint((string) ($this->body($request)['endpoint'] ?? ''));

        return new JsonResponse($sub === null ? ['subscribed' => false] : ['subscribed' => true] + $sub->toArray());
    }

    // Désabonner un appareil : celui-ci ({ endpoint }) ou un autre de la liste (/subscriptions/{id})
    #[Route('/subscriptions', name: 'api_admin_push_unsubscribe', methods: ['DELETE'])]
    public function unsubscribe(Request $request): Response
    {
        $sub = $this->subscriptions->findByEndpoint((string) ($this->body($request)['endpoint'] ?? ''));
        if ($sub !== null) {
            $this->em->remove($sub);
            $this->em->flush();
        }

        return new Response(null, 204);
    }

    #[Route('/subscriptions/{id}', name: 'api_admin_push_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id): Response
    {
        $sub = $this->subscriptions->find($id) ?? throw new NotFoundHttpException();
        $this->em->remove($sub);
        $this->em->flush();

        return new Response(null, 204);
    }

    // Notification d'essai, envoyée tout de suite à cet appareil : { endpoint } → { ok, status }
    #[Route('/test', name: 'api_admin_push_test', methods: ['POST'])]
    public function test(Request $request): JsonResponse
    {
        $sub = $this->subscriptions->findByEndpoint((string) ($this->body($request)['endpoint'] ?? '')) ?? throw new NotFoundHttpException('Cet appareil n’est pas abonné.');
        $status = $this->sender->send($sub, ['title' => '🔔 Notifications activées', 'body' => 'Vous serez prévenue ici des nouvelles commandes, messages et avis.', 'url' => '/admin', 'tag' => 'test']);

        return new JsonResponse(['ok' => $status >= 200 && $status < 300, 'status' => $status]);
    }
}
