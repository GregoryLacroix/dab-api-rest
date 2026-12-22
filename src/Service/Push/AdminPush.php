<?php

namespace App\Service\Push;

use App\Entity\PushSubscription;
use App\Message\AdminPushMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Prévient les appareils des administrateurs (« 📦 Nouvelle commande… »). L'envoi passe par la file d'attente : la commande du
 * client ou le formulaire de contact ne patientent jamais. Sans clés VAPID, ne fait rien.
 */
final class AdminPush
{
    public function __construct(private readonly MessageBusInterface $bus, private readonly PushSender $sender, private readonly LoggerInterface $logger)
    {
    }

    /** @param string $url adresse du back-office à ouvrir au toucher (ex. /admin/commandes?open=CMD-1042) */
    public function notify(string $topic, string $title, string $body, string $url): void
    {
        if (!$this->sender->isConfigured() || !isset(PushSubscription::TOPICS[$topic])) {
            return;
        }
        try {
            $this->bus->dispatch(new AdminPushMessage($topic, mb_substr($title, 0, 80), mb_substr($body, 0, 180), $url));
        } catch (ExceptionInterface $e) {
            $this->logger->error('Notification non mise en file : '.$e->getMessage());
        }
    }
}
