<?php

namespace App\Service;

use App\Entity\Certificate;
use App\Entity\Order;
use App\Entity\Review;
use App\Repository\CertificateRepository;
use App\Repository\ProductRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Certificats d'authenticité : un par pièce vendue, créés au paiement quand l'option est activée (Contenu du site,
 * features.certificates), ou à la demande depuis le back-office. Réglages : « certificate » (technique par défaut, signature).
 */
final class CertificateService
{
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CertificateRepository $certificates,
        private readonly ProductRepository $products,
        private readonly SiteContent $content,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->content->isEnabled('certificates');
    }

    /** @return array{technique: string, signature: string} */
    public function settings(): array
    {
        $s = $this->content->get()['certificate'] ?? [];

        return ['technique' => (string) ($s['technique'] ?? ''), 'signature' => (string) ($s['signature'] ?? '')];
    }

    /**
     * Certificats d'une commande payée (une pièce = un certificat). Sans effet si l'option est désactivée (sauf $force),
     * pour un atelier, ou si la commande a déjà ses certificats.
     *
     * @return Certificate[]
     */
    public function issueForOrder(Order $order, bool $force = false): array
    {
        if ((!$force && !$this->isEnabled()) || $order->getPaidAt() === null || $order->isWorkshop()) {
            return [];
        }
        $existing = $this->certificates->forOrder($order->getReference());
        if ($existing !== []) {
            return $existing;
        }
        $year = $order->getPaidAt()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y');
        $seq = $this->certificates->lastSequence($year);
        $technique = trim($this->settings()['technique']) ?: null;
        $owner = Review::displayName($order->getCustomerName());
        $out = [];
        foreach ($order->getItems() as $index => $item) {
            $productId = isset($item['productId']) ? (int) $item['productId'] : null;
            $product = $productId ? $this->products->find($productId) : null;
            $image = null;
            foreach ($product?->getImages() ?? [] as $img) {
                if (!empty($img['src'])) {
                    $image = (string) $img['src'];
                    break;
                }
            }
            $custom = \is_array($item['custom'] ?? null) ? (($item['custom']['summary'] ?? '') ?: null) : null;
            // Galet mystère : la précision du client (souvent personnelle) ne va pas sur le certificat public
            if ($custom !== null && !empty($item['custom']['note'])) {
                $custom = trim((string) preg_replace('/ · (Précision|Note) : .*$/u', '', $custom)) ?: null;
            }
            for ($n = 0; $n < max(1, (int) ($item['qty'] ?? 1)); ++$n) {
                $cert = new Certificate($this->newCode(), sprintf('%s-%04d', $year, ++$seq), $order, (int) $index, (string) $item['name'],
                    $productId, $image, $custom === null ? null : mb_substr($custom, 0, 200), $owner, $technique);
                $this->em->persist($cert);
                $out[] = $cert;
            }
        }
        $this->em->flush();

        return $out;
    }

    private function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 8; ++$i) {
                $code .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
            }
        } while ($this->certificates->findOneBy(['code' => $code]) !== null);

        return $code;
    }
}
