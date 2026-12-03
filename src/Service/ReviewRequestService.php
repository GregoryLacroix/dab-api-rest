<?php

namespace App\Service;

use App\Entity\Order;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use App\Repository\ReviewRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

// Demande d'avis unique, quelques jours après l'expédition. Chaque message propose de se désinscrire.
final class ReviewRequestService
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly ProductRepository $products,
        private readonly ReviewRepository $reviews,
        private readonly AppMailer $mailer,
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
        #[Autowire('%env(FRONTEND_URL)%')] private readonly string $frontendUrl,
    ) {
    }

    public function optOutToken(string $email): string
    {
        return hash_hmac('sha256', 'review-optout|'.mb_strtolower($email), $this->secret);
    }

    public function optOutUrl(string $email, string $locale): string
    {
        return $this->urls->generate('api_review_optout', [
            'e' => rtrim(strtr(base64_encode(mb_strtolower($email)), '+/', '-_'), '='),
            't' => $this->optOutToken($email),
            'lang' => $locale,
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * @param int $afterDays jours d'attente après l'expédition
     * @param int $withinDays ne pas relancer au-delà (évite d'écrire à d'anciens clients au premier passage)
     * @return array{sent: int, skipped: int, details: array<int, array{0: string, 1: string}>}
     */
    public function run(\DateTimeImmutable $now, int $afterDays, int $withinDays, bool $dryRun = false): array
    {
        $sent = 0;
        $skipped = 0;
        $details = [];
        foreach ($this->orders->findReviewRequestCandidates($now->modify("-$afterDays days"), $now->modify("-$withinDays days")) as $order) {
            $items = $this->reviewable($order);
            if ($items === []) {
                ++$skipped;
                if (!$dryRun) { // plus rien à noter : on ne la reprendra pas à chaque passage
                    $order->markReviewRequestSent();
                    $this->em->flush();
                }
                $details[] = [$order->getReference(), 'ignorée : rien à noter'];
                continue;
            }
            if ($dryRun) {
                ++$sent;
                $details[] = [$order->getReference(), 'serait envoyée'];
                continue;
            }
            if ($this->mailer->sendReviewRequest($order, $items, $this->optOutUrl($order->getCustomerEmail(), $order->getLocale()))) {
                $order->markReviewRequestSent();
                $this->em->flush();
                ++$sent;
                $details[] = [$order->getReference(), 'envoyée'];
            } else {
                $details[] = [$order->getReference(), 'échec d’envoi (sera retentée)'];
            }
        }

        return ['sent' => $sent, 'skipped' => $skipped, 'details' => $details];
    }

    /** Pièces de la commande encore publiées et pas déjà notées par ce compte.
     * @return array<int, array{name: string, url: string}> */
    private function reviewable(Order $order): array
    {
        $en = $order->getLocale() === 'en';
        $ids = array_values(array_unique(array_filter(array_map(fn ($i) => (int) ($i['productId'] ?? 0), $order->getItems()))));
        $products = $this->products->findPublishedByIds($ids);
        $base = rtrim($this->frontendUrl, '/');
        $out = [];
        foreach ($ids as $id) {
            $p = $products[$id] ?? null;
            if ($p === null) {
                continue;
            }
            if ($order->getUser() !== null && $this->reviews->findOneByUserAndProduct($order->getUser(), $p) !== null) {
                continue;
            }
            $out[] = [
                'name' => ($en && $p->getNameEn()) ? $p->getNameEn() : $p->getName(),
                'url' => $base.($en ? '/en/shop/' : '/produits/').$p->getId().'#reviews-title',
            ];
        }

        return $out;
    }
}
