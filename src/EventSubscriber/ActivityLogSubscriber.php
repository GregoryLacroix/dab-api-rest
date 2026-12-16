<?php

namespace App\EventSubscriber;

use App\Entity\ActivityLog;
use App\Entity\User;
use App\Service\ActivityLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Journal d'activité : après chaque action réussie d'un administrateur sur une route listée dans ActivityLog::ACTIONS,
 * on note qui, quoi, sur quel élément, et quelques précisions utiles (jamais de mot de passe ni de jeton).
 */
final class ActivityLogSubscriber implements EventSubscriberInterface
{
    // Valeurs reprises telles quelles depuis la requête, si présentes (le reste n'est pas conservé)
    private const KEPT = ['status', 'amount', 'other', 'restock', 'reason', 'price', 'stock', 'percent', 'depositPercent', 'published', 'enabled', 'code', 'sendAt', 'subject'];
    // Champs de la réponse qui donnent un nom lisible à l'élément concerné
    private const NAMES = ['reference', 'name', 'title', 'code', 'question', 'subject', 'email'];

    public function __construct(private readonly Security $security, private readonly ActivityLogger $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -20]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route');
        $response = $event->getResponse();
        if (!$event->isMainRequest() || !isset(ActivityLog::ACTIONS[$route]) || !$response->isSuccessful() || $route === 'admin_login') {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User || !$user->isAdmin()) {
            return;
        }
        $this->logger->log($route, $user, null, $this->target($request, $response), $this->details($request));
    }

    private function target(Request $request, Response $response): ?string
    {
        $params = $request->attributes->get('_route_params', []);
        if (\is_string($params['ref'] ?? null)) {
            return $params['ref']; // CMD-1042, DEV-1007, ATL-…
        }
        $data = $this->json((string) $response->getContent());
        $name = null;
        foreach ([$data, $data['order'] ?? null, $data['product'] ?? null] as $source) {
            foreach (\is_array($source) ? self::NAMES : [] as $key) {
                if (\is_string($source[$key] ?? null) && trim($source[$key]) !== '') {
                    $name = trim($source[$key]);
                    break 2;
                }
            }
        }
        $id = $params['id'] ?? $data['id'] ?? null;
        $id = \is_scalar($id) ? (string) $id : null;

        return match (true) {
            $name !== null && $id !== null && $name !== $id => mb_substr($name, 0, 140).' (n° '.$id.')',
            $name !== null => $name,
            $id !== null => 'n° '.$id,
            default => null,
        };
    }

    private function details(Request $request): array
    {
        $body = str_starts_with((string) $request->headers->get('Content-Type'), 'multipart/form-data')
            ? $request->request->all() : $this->json((string) $request->getContent());
        $kept = [];
        foreach (self::KEPT as $key) {
            if (\array_key_exists($key, $body) && (\is_scalar($body[$key]) || $body[$key] === null)) {
                $kept[$key] = \is_string($body[$key]) ? mb_substr($body[$key], 0, 200) : $body[$key];
            }
        }
        // Remboursement partiel : nombre d'articles concernés
        if (\is_array($body['lines'] ?? null)) {
            $kept['lines'] = \count(array_filter($body['lines'], static fn ($l) => \is_array($l) && ($l['qty'] ?? 0) > 0));
        }

        return $kept;
    }

    private function json(string $content): array
    {
        if ($content === '' || \strlen($content) > 300_000) {
            return [];
        }
        $data = json_decode($content, true);

        return \is_array($data) ? $data : [];
    }
}
