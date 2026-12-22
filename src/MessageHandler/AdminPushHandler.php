<?php

namespace App\MessageHandler;

use App\Message\AdminPushMessage;
use App\Repository\PushSubscriptionRepository;
use App\Service\Push\PushSender;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class AdminPushHandler
{
    public function __construct(private readonly PushSubscriptionRepository $subscriptions, private readonly PushSender $sender)
    {
    }

    public function __invoke(AdminPushMessage $m): void
    {
        foreach ($this->subscriptions->findAll() as $sub) {
            if ($sub->wants($m->topic) && $sub->getUser()->isAdmin()) {
                // Même « tag » par sujet : sur l'écran verrouillé, une nouvelle commande remplace la précédente au lieu de s'empiler
                $this->sender->send($sub, ['title' => $m->title, 'body' => $m->body, 'url' => $m->url, 'tag' => $m->topic]);
            }
        }
    }
}
