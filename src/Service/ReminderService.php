<?php

namespace App\Service;

use App\Entity\Order;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

// Rappel unique pour les commandes dont la page de paiement a expiré, avec accord du client (case cochée à la commande).
final class ReminderService
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly ProductRepository $products,
        private readonly AppMailer $mailer,
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
        #[Autowire('%env(FRONTEND_URL)%')] private readonly string $frontendUrl,
    ) {
    }

    /** Jeton de désinscription lié à l'adresse (aucune base à consulter, impossible à deviner sans APP_SECRET) */
    public function optOutToken(string $email): string
    {
        return hash_hmac('sha256', 'reminder-optout|'.mb_strtolower($email), $this->secret);
    }

    public function optOutUrl(string $email, string $locale): string
    {
        return $this->urls->generate('api_reminder_optout', [
            'e' => rtrim(strtr(base64_encode(mb_strtolower($email)), '+/', '-_'), '='),
            't' => $this->optOutToken($email),
            'lang' => $locale,
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * @param bool $dryRun ne rien envoyer, seulement compter
     * @return array{sent: int, skipped: int, details: array<int, array{0: string, 1: string}>}
     */
    public function run(\DateTimeImmutable $now, int $afterMinutes, int $withinHours, bool $dryRun = false): array
    {
        $candidates = $this->orders->findReminderCandidates($now->modify("-$afterMinutes minutes"), $now->modify("-$withinHours hours"));
        $sent = 0;
        $skipped = 0;
        $details = [];

        foreach ($candidates as $order) {
            $reason = $this->skipReason($order);
            if ($reason !== null) {
                ++$skipped;
                $details[] = [$order->getReference(), 'ignorée : '.$reason];
                continue;
            }
            $lines = $this->availableLines($order);
            if ($lines === []) {
                ++$skipped;
                $details[] = [$order->getReference(), 'ignorée : plus aucun article disponible'];
                continue;
            }
            if ($dryRun) {
                $details[] = [$order->getReference(), 'serait envoyée'];
                ++$sent;
                continue;
            }
            $cartPath = $order->getLocale() === 'en' ? '/en/cart' : '/panier';
            if ($this->mailer->sendAbandonedReminder($order, $lines, rtrim($this->frontendUrl, '/').$cartPath, $this->optOutUrl($order->getCustomerEmail(), $order->getLocale()))) {
                $order->markReminderSent();
                $this->em->flush();
                ++$sent;
                $details[] = [$order->getReference(), 'envoyée'];
            } else {
                $details[] = [$order->getReference(), 'échec d’envoi (sera retentée)'];
            }
        }

        return ['sent' => $sent, 'skipped' => $skipped, 'details' => $details];
    }

    private function skipReason(Order $order): ?string
    {
        if ($this->orders->hasPaidSince($order->getCustomerEmail(), $order->getCreatedAt())) {
            return 'le client a déjà payé une commande depuis';
        }

        return null;
    }

    /** @return array<int, array{name: string, qty: int}> */
    private function availableLines(Order $order): array
    {
        $items = $order->getItems();
        $ids = array_values(array_filter(array_map(fn ($i) => (int) ($i['productId'] ?? 0), $items)));
        $products = $this->products->findPublishedByIds($ids);
        $en = $order->getLocale() === 'en';
        $lines = [];
        foreach ($items as $i) {
            $p = $products[(int) ($i['productId'] ?? 0)] ?? null;
            if ($p === null || $p->getStock() < 1) {
                continue;
            }
            $lines[] = ['name' => ($en && $p->getNameEn()) ? $p->getNameEn() : $p->getName(), 'qty' => min((int) $i['qty'], $p->getStock())];
        }

        return $lines;
    }
}
