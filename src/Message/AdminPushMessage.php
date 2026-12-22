<?php

namespace App\Message;

// Notification à envoyer aux appareils des administrateurs abonnés au sujet donné (traitée par la file d'attente)
final class AdminPushMessage
{
    public function __construct(
        public readonly string $topic,
        public readonly string $title,
        public readonly string $body,
        public readonly string $url,
    ) {
    }
}
