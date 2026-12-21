<?php

namespace App\Controller;

use App\Entity\GiftMessage;
use App\Entity\Order;
use App\Repository\GiftMessageRepository;
use App\Service\GiftMessageService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Galet message : rédaction par l'acheteur (lien signé), page du destinataire (QR code de la carte), back-office
final class GiftMessageController extends ApiController
{
    private const KEY = '[a-f0-9]{32}';
    private const REF = 'CMD-\d{1,9}';
    private const TOKEN = '[a-f0-9]{24}';

    public function __construct(
        private readonly GiftMessageService $service,
        private readonly GiftMessageRepository $messages,
        #[Autowire(service: 'limiter.gift_message')] private readonly RateLimiterFactory $limiter,
        #[Autowire(service: 'limiter.contact')] private readonly RateLimiterFactory $thanksLimiter,
    ) {
    }

    // --- Acheteur : /message/ecrire/{ref}/{clé}

    #[Route('/api/gift-messages/compose/{ref}/{key}', name: 'api_gift_message_compose', requirements: ['ref' => self::REF, 'key' => self::KEY], methods: ['GET'])]
    public function compose(string $ref, string $key, Request $request): JsonResponse
    {
        $this->throttle($this->limiter, $request->getClientIp() ?? 'unknown');

        return $this->json200($this->service->composeView($this->order($ref, $key)));
    }

    /** Enregistre le message (multipart) : fromName, toName, text, audio (fichier), audioSeconds, removeAudio */
    #[Route('/api/gift-messages/compose/{ref}/{key}', name: 'api_gift_message_save', requirements: ['ref' => self::REF, 'key' => self::KEY], methods: ['POST'])]
    public function save(string $ref, string $key, Request $request): JsonResponse
    {
        $this->throttle($this->limiter, $request->getClientIp() ?? 'unknown');
        $order = $this->order($ref, $key);
        $this->service->save($order, $request->request->all(), $request->files->get('audio'));

        return $this->json200($this->service->composeView($order));
    }

    #[Route('/api/gift-messages/compose/{ref}/{key}', name: 'api_gift_message_delete', requirements: ['ref' => self::REF, 'key' => self::KEY], methods: ['DELETE'])]
    public function delete(string $ref, string $key, Request $request): JsonResponse
    {
        $this->throttle($this->limiter, $request->getClientIp() ?? 'unknown');
        $order = $this->order($ref, $key);
        $message = $this->service->find($order) ?? throw new NotFoundHttpException('Aucun message pour cette commande.');
        $this->service->delete($message);

        return $this->json200($this->service->composeView($order));
    }

    /** Réécoute du vocal par l'acheteur (ne compte pas comme une ouverture) */
    #[Route('/api/gift-messages/compose/{ref}/{key}/audio', name: 'api_gift_message_compose_audio', requirements: ['ref' => self::REF, 'key' => self::KEY], methods: ['GET'])]
    public function composeAudio(string $ref, string $key): BinaryFileResponse
    {
        return $this->audio($this->service->find($this->order($ref, $key)));
    }

    // --- Destinataire : /message/{token} (QR code de la carte)

    #[Route('/api/gift-messages/{token}', name: 'api_gift_message_show', requirements: ['token' => self::TOKEN], methods: ['GET'])]
    public function show(string $token): JsonResponse
    {
        $message = $this->service->open($token) ?? throw new NotFoundHttpException('Ce message n’existe pas ou n’est plus disponible.');

        return new JsonResponse($message->toPublicArray(), 200, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }

    #[Route('/api/gift-messages/{token}/audio', name: 'api_gift_message_audio', requirements: ['token' => self::TOKEN], methods: ['GET'])]
    public function audioFile(string $token): BinaryFileResponse
    {
        return $this->audio($this->service->byToken($token));
    }

    /** « Dire merci » : { text, name } -> e-mail à l'acheteur (3 fois au plus par message) */
    #[Route('/api/gift-messages/{token}/thanks', name: 'api_gift_message_thanks', requirements: ['token' => self::TOKEN], methods: ['POST'])]
    public function thanks(string $token, Request $request): JsonResponse
    {
        $this->throttle($this->thanksLimiter, $request->getClientIp() ?? 'unknown');
        $message = $this->service->byToken($token) ?? throw new NotFoundHttpException('Ce message n’existe pas ou n’est plus disponible.');
        $this->service->thank($message, $this->body($request));

        return new JsonResponse(['sent' => true, 'canThank' => $message->getThanksCount() < GiftMessageService::MAX_THANKS]);
    }

    // --- Back-office : jamais le contenu des messages, seulement de quoi préparer les cartes

    #[Route('/api/admin/gift-messages', name: 'api_admin_gift_messages', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function list(Request $request): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $perPage = min(50, max(5, $request->query->getInt('perPage', 20)));
        [$items, $total] = $this->messages->latest($page, $perPage);

        return $this->json200([
            'enabled' => $this->service->isEnabled(),
            'data' => array_map(static fn (GiftMessage $m) => $m->toAdminArray(), $items),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'pageCount' => max(1, (int) ceil($total / $perPage))],
        ]);
    }

    private function order(string $ref, string $key): Order
    {
        return $this->service->orderFor($ref, $key) ?? throw new NotFoundHttpException('Lien invalide.');
    }

    private function audio(?GiftMessage $message): BinaryFileResponse
    {
        $path = $message !== null ? $this->service->audioPath($message) : null;
        if ($path === null) {
            throw new NotFoundHttpException('Aucun message vocal.');
        }
        // BinaryFileResponse gère les demandes partielles (Range), indispensables à la lecture audio sur iPhone
        $response = new BinaryFileResponse($path, 200, [
            'Content-Type' => (string) $message->getAudioMime(),
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'private, max-age=3600',
        ]);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, 'message.'.pathinfo($path, \PATHINFO_EXTENSION));

        return $response;
    }

    private function json200(array $data): JsonResponse
    {
        return new JsonResponse($data, 200, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
