<?php

namespace App\Service\Push;

use App\Entity\PushSubscription;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Envoie une notification à un appareil abonné, par le service de notification de son navigateur (Google, Mozilla, Apple,
 * Microsoft). Clés VAPID : VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY dans .env.local (créées par `php bin/console app:push:keys`).
 */
final class PushSender
{
    // Seuls les services de notification connus sont contactés (une adresse d'envoi pointant ailleurs est refusée)
    private const HOSTS = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'push.services.mozilla.com', 'push.apple.com', 'notify.windows.com'];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(default::VAPID_PUBLIC_KEY)%')] private readonly ?string $publicKey,
        #[Autowire('%env(default::VAPID_PRIVATE_KEY)%')] private readonly ?string $privateKey,
        #[Autowire('%env(MAIL_FROM)%')] private readonly string $contact,
    ) {
    }

    public function isConfigured(): bool
    {
        return ($this->publicKey ?? '') !== '' && ($this->privateKey ?? '') !== '';
    }

    public function publicKey(): ?string
    {
        return $this->isConfigured() ? $this->publicKey : null;
    }

    public static function isAllowedEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || isset($parts['user'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        foreach (self::HOSTS as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{title: string, body: string, url: string, tag?: string} $notification
     *
     * @return int code HTTP du service (201 = remise), 0 si l'envoi n'a pas pu se faire. Un abonnement expiré (404/410) est supprimé.
     */
    public function send(PushSubscription $sub, array $notification): int
    {
        if (!$this->isConfigured() || !self::isAllowedEndpoint($sub->getEndpoint())) {
            return 0;
        }
        try {
            $body = WebPushCrypto::encrypt(json_encode($notification, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                WebPushCrypto::unb64($sub->getP256dh()), WebPushCrypto::unb64($sub->getAuth()));
            $response = $this->http->request('POST', $sub->getEndpoint(), [
                'headers' => [
                    'Authorization' => WebPushCrypto::vapidHeader($sub->getEndpoint(), 'mailto:'.$this->contact,
                        WebPushCrypto::unb64((string) $this->publicKey), WebPushCrypto::unb64((string) $this->privateKey)),
                    'Content-Encoding' => 'aes128gcm',
                    'Content-Type' => 'application/octet-stream',
                    'TTL' => '86400',      // gardée 24 h par le service si l'appareil est éteint
                    'Urgency' => 'high',
                ],
                'body' => $body,
                'timeout' => 10,
            ]);
            $status = $response->getStatusCode();
        } catch (ExceptionInterface|\InvalidArgumentException|\RuntimeException $e) {
            $this->logger->warning('Notification non envoyée : '.$e->getMessage(), ['subscription' => $sub->getId()]);

            return 0;
        }

        if ($status === 404 || $status === 410) {
            $this->em->remove($sub);          // l'appareil s'est désabonné ou a été réinitialisé
        } elseif ($status >= 200 && $status < 300) {
            $sub->markSent();
        } else {
            $this->logger->warning('Notification refusée par le service ('.$status.')', ['subscription' => $sub->getId()]);
        }
        $this->em->flush();

        return $status;
    }
}
