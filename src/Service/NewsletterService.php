<?php

namespace App\Service;

use App\Entity\Campaign;
use App\Entity\Subscriber;
use App\Repository\CampaignRepository;
use App\Repository\SubscriberRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

// Newsletter : double confirmation, désinscription par lien signé (sans compte), envoi par lots.
final class NewsletterService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SubscriberRepository $subscribers,
        private readonly CampaignRepository $campaigns,
        private readonly AppMailer $mailer,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {
    }

    public function token(string $purpose, string $email): string
    {
        return hash_hmac('sha256', 'newsletter-'.$purpose.'|'.mb_strtolower($email), $this->secret);
    }

    public function validToken(string $purpose, string $email, string $token): bool
    {
        return hash_equals($this->token($purpose, $email), $token);
    }

    public static function encodeEmail(string $email): string
    {
        return rtrim(strtr(base64_encode(mb_strtolower($email)), '+/', '-_'), '=');
    }

    public static function decodeEmail(string $raw): ?string
    {
        $email = base64_decode(strtr($raw, '-_', '+/'), true);

        return \is_string($email) && $email !== '' ? $email : null;
    }

    public function confirmUrl(string $email, string $lang): string
    {
        return $this->urls->generate('api_newsletter_confirm', ['e' => self::encodeEmail($email), 't' => $this->token('confirm', $email), 'lang' => $lang], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function unsubscribeUrl(string $email, string $lang): string
    {
        return $this->urls->generate('api_newsletter_unsubscribe', ['e' => self::encodeEmail($email), 't' => $this->token('unsubscribe', $email), 'lang' => $lang], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * Inscription : la réponse est la même quelle que soit la situation (on ne révèle pas si une adresse est déjà inscrite).
     * Un abonné en attente reçoit de nouveau le lien au plus une fois toutes les 10 minutes.
     */
    public function subscribe(string $email, string $lang): void
    {
        $email = mb_strtolower($email);
        $sub = $this->subscribers->findOneByEmail($email);
        if ($sub !== null && $sub->isConfirmed()) {
            return;
        }
        if ($sub === null) {
            $sub = new Subscriber($email, $lang);
            $this->em->persist($sub);
        } else {
            $sub->setLang($lang);
            $last = $sub->getConfirmSentAt();
            if ($last !== null && $last > new \DateTimeImmutable('-10 minutes', new \DateTimeZone('UTC'))) {
                return;
            }
        }
        $sub->markConfirmSent();
        $this->em->flush();
        $this->mailer->sendNewsletterConfirmation($sub, $this->confirmUrl($email, $sub->getLang()));
    }

    public function confirm(string $email): bool
    {
        $sub = $this->subscribers->findOneByEmail($email);
        if ($sub === null) {
            return false;
        }
        $sub->confirm();
        $this->em->flush();

        return true;
    }

    public function unsubscribe(string $email): void
    {
        $sub = $this->subscribers->findOneByEmail($email);
        if ($sub !== null) {
            $this->em->remove($sub);
            $this->em->flush();
        }
    }

    /** Message d'essai envoyé à une seule adresse (la vôtre), avec un lien de désinscription factice */
    public function sendTest(Campaign $c, string $to): bool
    {
        return $this->mailer->sendNewsletter($to, 'fr', $c->contentFor('fr'), $this->unsubscribeUrl($to, 'fr'), '[TEST] ');
    }

    public function start(Campaign $c): void
    {
        $c->setTotalCount($this->subscribers->countConfirmed());
        $this->em->persist($c);
        $this->em->flush();
    }

    /**
     * Envoie au plus $limit messages de l'envoi en cours. Un échec d'envoi est compté et on passe au suivant
     * (pas de blocage sur une adresse en erreur). Retourne [envoyés, échecs, terminé ?].
     *
     * @return array{0: int, 1: int, 2: bool}
     */
    public function sendBatch(Campaign $c, int $limit): array
    {
        $sent = 0;
        $failed = 0;
        $batch = $this->subscribers->nextBatch($c->getLastSubscriberId(), $limit);
        foreach ($batch as $sub) {
            $ok = $this->mailer->sendNewsletter($sub->getEmail(), $sub->getLang(), $c->contentFor($sub->getLang()), $this->unsubscribeUrl($sub->getEmail(), $sub->getLang()));
            $c->advance((int) $sub->getId(), $ok);
            $ok ? ++$sent : ++$failed;
            $this->em->flush(); // le curseur est enregistré à chaque envoi : aucun doublon si le script est interrompu
        }
        $done = \count($batch) < $limit;
        if ($done) {
            $c->finish();
            $this->em->flush();
        }

        return [$sent, $failed, $done];
    }

    public function nextRunning(): ?Campaign
    {
        return $this->campaigns->findNextRunning();
    }
}
