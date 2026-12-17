<?php

namespace App\Service;

use App\Entity\GiftCard;
use App\Entity\Order;
use App\Entity\PromoCode;
use App\Entity\User;
use App\Repository\GiftCardRepository;
use App\Repository\OrderRepository;
use App\Repository\PromoCodeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Parrainage : chaque client a son code (un code promo lié à son compte). Son filleul profite d'une remise sur sa première
 * commande ; quand cette commande est payée, le parrain reçoit une carte cadeau (bon d'achat) par e-mail.
 * Réglages (remise, minimum, montant du bon) : Contenu du site, rubrique « referral » ; activation : features.referral.
 */
final class ReferralService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PromoCodeRepository $promos,
        private readonly OrderRepository $orders,
        private readonly GiftCardRepository $cards,
        private readonly SiteContent $content,
        private readonly AppMailer $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->content->isEnabled('referral');
    }

    /** @return array{percent: int, minOrder: float, reward: float} */
    public function settings(): array
    {
        $s = $this->content->get()['referral'] ?? [];

        return ['percent' => (int) ($s['percent'] ?? 10), 'minOrder' => (float) ($s['minOrder'] ?? 30), 'reward' => (float) ($s['reward'] ?? 5)];
    }

    /** Code du client (créé à la première demande), aligné sur les réglages actuels. */
    public function codeFor(User $user): PromoCode
    {
        $promo = $this->promos->findOneBy(['referrer' => $user]);
        if ($promo === null) {
            $first = strtoupper((string) (new AsciiSlugger('fr'))->slug(explode(' ', trim($user->getName()))[0] ?? ''));
            $first = substr(preg_replace('/[^A-Z]/', '', $first) ?: 'AMI', 0, 10);
            do {
                $code = $first.'-'.substr(str_shuffle('ABCDEFGHJKMNPQRSTUVWXYZ23456789'), 0, 4);
            } while ($this->promos->findByCode($code) !== null);
            $promo = (new PromoCode())->setCode($code)->setReferrer($user);
            $this->em->persist($promo);
        }
        $this->sync($promo);
        $this->em->flush();

        return $promo;
    }

    /**
     * Code de parrainage saisi au panier ou à la commande : réglages à jour, et règles propres au parrainage
     * (parrainage actif, pas son propre code, première commande seulement). $email vide : vérifié à la commande.
     */
    public function check(PromoCode $promo, string $email): void
    {
        if (!$this->isEnabled()) {
            throw new ValidationFailedException(['code' => 'Le parrainage n’est pas proposé pour le moment.']);
        }
        $this->sync($promo);
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return;
        }
        if ($promo->getReferrer() !== null && mb_strtolower($promo->getReferrer()->getEmail()) === $email) {
            throw new ValidationFailedException(['code' => 'Vous ne pouvez pas utiliser votre propre code de parrainage : partagez-le avec vos proches !']);
        }
        if ($this->orders->countPaidForEmail($email) > 0) {
            throw new ValidationFailedException(['code' => 'Le code de parrainage est réservé à une première commande.']);
        }
    }

    /** Commande payée avec un code de parrainage : bon d'achat pour le parrain (une seule fois par commande). */
    public function rewardFor(Order $order): void
    {
        if ($order->getPromoCode() === null || $order->getReferralReward() !== null || !$this->isEnabled()) {
            return;
        }
        $promo = $this->promos->findByCode($order->getPromoCode());
        $referrer = $promo?->getReferrer();
        if ($referrer === null || mb_strtolower($referrer->getEmail()) === mb_strtolower($order->getCustomerEmail())) {
            return;
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        do {
            $code = GiftCard::generateCode();
        } while ($this->cards->findOneBy(['code' => $code]) !== null);
        $card = (new GiftCard())->setCode($code)->setInitialCents((int) round($this->settings()['reward'] * 100))
            ->setBuyer($referrer->getName(), $referrer->getEmail())->setRecipient(null, null)
            ->setMessage('Merci pour votre parrainage !')->setStatus(GiftCard::ACTIVE)->setPaidAt($now)->setExpiresAt($now->modify(GiftCard::VALIDITY));
        $this->em->persist($card);
        $order->setReferralReward($code);
        $this->em->flush();
        try {
            $this->mailer->sendReferralReward($card, $referrer, $order);
        } catch (\Throwable $e) {
            $this->logger->error('Parrainage : e-mail du bon d’achat non envoyé ('.$e->getMessage().')', ['order' => $order->getReference()]);
        }
    }

    /** « Mon compte » : code, réglages et bilan du parrain. */
    public function summary(User $user): array
    {
        $promo = $this->codeFor($user);
        $rewards = [];
        $referred = 0;
        foreach ($this->orders->findBy(['promoCode' => $promo->getCode()]) as $order) {
            if ($order->getPaidAt() !== null) {
                ++$referred;
            }
            if ($order->getReferralReward() !== null && ($card = $this->cards->findOneBy(['code' => $order->getReferralReward()])) !== null) {
                $rewards[] = ['code' => $card->getCode(), 'amount' => $card->getInitialCents() / 100, 'balance' => $card->getBalanceCents() / 100,
                    'expiresAt' => $card->getExpiresAt()?->format(\DATE_ATOM)];
            }
        }

        return ['enabled' => $this->isEnabled(), 'code' => $promo->getCode(), 'settings' => $this->settings(), 'referred' => $referred, 'rewards' => $rewards];
    }

    private function sync(PromoCode $promo): void
    {
        $s = $this->settings();
        $promo->setKind(PromoCode::PERCENT)->setValue($s['percent'])->setMinOrderCents((int) round($s['minOrder'] * 100))
            ->setOnePerCustomer(true)->setMaxUses(null)->setActive($this->isEnabled());
    }
}
