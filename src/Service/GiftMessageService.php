<?php

namespace App\Service;

use App\Entity\GiftMessage;
use App\Entity\Order;
use App\Repository\GiftMessageRepository;
use App\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Galet message : l'acheteur écrit (et/ou enregistre) un message pour la personne qui reçoit le galet ;
 * une carte avec un QR code glissée dans le colis mène à ce message.
 *
 * Accès de l'acheteur sans compte : lien /message/ecrire/{CMD-…}/{clé}, la clé étant une signature de la commande
 * (HMAC avec le secret de l'application) : rien à stocker, impossible à deviner. Le lien est donné sur la page de
 * confirmation du paiement, dans l'e-mail de confirmation et dans « Mon compte ».
 */
final class GiftMessageService
{
    public const MAX_AUDIO_BYTES = 6 * 1024 * 1024;
    public const MAX_THANKS = 3;
    public const MAX_THANKS_TEXT = 500;
    /** Formats reconnus -> [type servi au navigateur, extension] (les navigateurs n'enregistrent pas tous dans le même format) */
    private const AUDIO = [
        'audio/webm' => ['audio/webm', 'webm'], 'video/webm' => ['audio/webm', 'webm'],
        'audio/ogg' => ['audio/ogg', 'ogg'], 'video/ogg' => ['audio/ogg', 'ogg'], 'application/ogg' => ['audio/ogg', 'ogg'],
        'audio/mp4' => ['audio/mp4', 'm4a'], 'video/mp4' => ['audio/mp4', 'm4a'], 'audio/x-m4a' => ['audio/mp4', 'm4a'], 'audio/aac' => ['audio/aac', 'aac'],
        'audio/mpeg' => ['audio/mpeg', 'mp3'], 'audio/wav' => ['audio/wav', 'wav'], 'audio/x-wav' => ['audio/wav', 'wav'],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GiftMessageRepository $messages,
        private readonly OrderRepository $orders,
        private readonly SiteContent $content,
        private readonly AppMailer $mailer,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
        #[Autowire('%kernel.project_dir%/var/gift-messages')] private readonly string $dir,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->content->isEnabled('giftMessages');
    }

    /** @return array{voice: bool, maxSeconds: int, intro: string, introEn: string} */
    public function settings(): array
    {
        $s = $this->content->get()['giftMessages'] ?? [];

        return [
            'voice' => (bool) ($s['voice'] ?? true),
            'maxSeconds' => max(15, min(180, (int) ($s['maxSeconds'] ?? 60))),
            'intro' => (string) ($s['intro'] ?? ''),
            'introEn' => (string) ($s['introEn'] ?? ''),
        ];
    }

    /** Clé du lien de rédaction d'une commande (32 caractères hexadécimaux) */
    public function editKey(Order $order): string
    {
        return substr(hash_hmac('sha256', 'gift-message|'.$order->getId(), $this->secret), 0, 32);
    }

    /** Lien de rédaction (chemin du site React), ou null si la commande ne s'y prête pas */
    public function composePath(Order $order, string $lang = 'fr'): ?string
    {
        if (!$this->isEnabled() || !$this->eligible($order) || $order->getShippedAt() !== null) {
            return null;
        }

        return ($lang === 'en' ? '/en/message/write/' : '/message/ecrire/').$order->getReference().'/'.$this->editKey($order);
    }

    /**
     * « Mon compte » : où en est le message d'une commande, avec le lien de la page de rédaction
     * (en lecture seule une fois le colis parti). Null si rien à proposer.
     *
     * @return array{state: string, path: string, written: bool, openedAt: ?string, thanksCount: int}|null
     */
    public function accountInfo(Order $order, ?GiftMessage $message, string $lang = 'fr'): ?array
    {
        $state = $this->state($order);
        if ($message === null && $state !== 'open') {
            return null;
        }
        if ($message === null && !$this->eligible($order)) {
            return null;
        }

        return [
            'state' => $state,
            'path' => ($lang === 'en' ? '/en/message/write/' : '/message/ecrire/').$order->getReference().'/'.$this->editKey($order),
            'written' => $message !== null,
            'openedAt' => $message?->getOpenedAt()?->format(\DATE_ATOM),
            'thanksCount' => $message?->getThanksCount() ?? 0,
        ];
    }

    /** Commande payée, non remboursée, avec des galets (pas une réservation d'atelier) */
    public function eligible(Order $order): bool
    {
        return $order->getPaidAt() !== null && $order->getRefundedAt() === null && $order->getWorkshop() === null;
    }

    /**
     * Commande désignée par le lien de rédaction ; null si la référence ou la clé ne correspondent pas
     * (même réponse dans les deux cas : on ne peut pas deviner les commandes).
     */
    public function orderFor(string $ref, string $key): ?Order
    {
        if (!preg_match('/^CMD-(\d{1,9})$/', strtoupper($ref), $m) || !preg_match('/^[a-f0-9]{32}$/', $key)) {
            return null;
        }
        $id = (int) $m[1] - Order::REF_OFFSET;
        $order = $id > 0 ? $this->orders->find($id) : null;

        return $order !== null && hash_equals($this->editKey($order), $key) ? $order : null;
    }

    public function find(Order $order): ?GiftMessage
    {
        return $this->messages->forOrder($order);
    }

    /**
     * Où en est la rédaction : open (on peut écrire), locked (colis parti), closed (commande non concernée),
     * disabled (option désactivée dans le back-office).
     */
    public function state(Order $order): string
    {
        return match (true) {
            !$this->eligible($order) => 'closed',
            !$this->isEnabled() => 'disabled',
            $order->getShippedAt() !== null => 'locked',
            default => 'open',
        };
    }

    /** Page de rédaction de l'acheteur */
    public function composeView(Order $order): array
    {
        $message = $this->find($order);
        $settings = $this->settings();
        $first = trim(explode(' ', trim($order->getCustomerName()))[0] ?? '');

        return [
            'reference' => $order->getReference(),
            'state' => $this->state($order),
            'settings' => ['voice' => $settings['voice'], 'maxSeconds' => $settings['maxSeconds'], 'maxText' => GiftMessage::MAX_TEXT],
            'defaultFromName' => mb_substr($first, 0, GiftMessage::MAX_NAME),
            'items' => array_map(static fn (array $i) => $i['name'], $order->getItems()),
            'message' => $message?->toOwnerArray(),
            'token' => $message?->getToken(), // aperçu de la page du destinataire
        ];
    }

    /**
     * Enregistre le message (création ou modification). Champs : fromName, toName, text, audioSeconds, removeAudio.
     */
    public function save(Order $order, array $d, ?UploadedFile $audio): GiftMessage
    {
        $state = $this->state($order);
        if ($state !== 'open') {
            throw new ValidationFailedException(['message' => match ($state) {
                'locked' => 'Le colis est parti : le message ne peut plus être modifié.',
                'disabled' => 'Les messages ne sont pas proposés pour le moment.',
                default => 'Cette commande ne permet pas d’ajouter un message.',
            }]);
        }
        $settings = $this->settings();
        $fromName = trim((string) ($d['fromName'] ?? ''));
        $toName = trim((string) ($d['toName'] ?? ''));
        $text = trim(str_replace("\r\n", "\n", (string) ($d['text'] ?? '')));
        $removeAudio = \in_array($d['removeAudio'] ?? null, ['1', 'true', 'on', true, 1], true);
        $message = $this->find($order);

        $errors = [];
        if ($fromName === '') {
            $errors['fromName'] = 'Indiquez votre prénom : il apparaîtra sous le message.';
        } elseif (mb_strlen($fromName) > GiftMessage::MAX_NAME) {
            $errors['fromName'] = GiftMessage::MAX_NAME.' caractères au maximum.';
        }
        if (mb_strlen($toName) > GiftMessage::MAX_NAME) {
            $errors['toName'] = GiftMessage::MAX_NAME.' caractères au maximum.';
        }
        if (mb_strlen($text) > GiftMessage::MAX_TEXT) {
            $errors['text'] = GiftMessage::MAX_TEXT.' caractères au maximum.';
        }
        $audioInfo = null;
        if ($audio !== null) {
            if (!$settings['voice']) {
                $errors['audio'] = 'Les messages vocaux ne sont pas proposés pour le moment.';
            } elseif (!$audio->isValid()) {
                $errors['audio'] = 'L’envoi du vocal a échoué (fichier trop lourd ?).';
            } elseif ($audio->getSize() > self::MAX_AUDIO_BYTES) {
                $errors['audio'] = 'Le vocal est trop long.';
            } elseif (($audioInfo = $this->audioType($audio)) === null) {
                $errors['audio'] = 'Ce format audio n’est pas reconnu.';
            }
        }
        $keepsAudio = $audio !== null || ($message?->hasAudio() && !$removeAudio);
        if ($text === '' && !$keepsAudio && !isset($errors['audio'])) {
            $errors['text'] = 'Écrivez quelques mots ou enregistrez un message vocal.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        $message ??= new GiftMessage($order);
        $message->write($fromName, $toName, $text);
        $old = $message->getAudioFile();
        if ($audio !== null) {
            $seconds = (int) ($d['audioSeconds'] ?? 0);
            $message->setAudio($this->store($audio, $audioInfo[1]), $audioInfo[0], $seconds > 0 ? min($seconds, $settings['maxSeconds'] + 5) : null);
        } elseif ($removeAudio) {
            $message->setAudio(null, null, null);
        }
        $this->em->persist($message);
        $this->em->flush();
        if ($old !== null && $old !== $message->getAudioFile()) {
            $this->unlink($old);
        }

        return $message;
    }

    public function delete(GiftMessage $message): void
    {
        if ($this->state($message->getOrder()) !== 'open') {
            throw new ValidationFailedException(['message' => 'Le colis est parti : le message ne peut plus être supprimé.']);
        }
        $this->remove($message);
    }

    /** Page du destinataire : le message reste lisible même si l'option est désactivée ensuite (les cartes sont déjà parties) */
    public function open(string $token): ?GiftMessage
    {
        $message = $this->byToken($token);
        if ($message !== null) {
            $message->markOpened();
            $this->em->flush();
        }

        return $message;
    }

    public function byToken(string $token): ?GiftMessage
    {
        return preg_match('/^[a-f0-9]{24}$/', $token) ? $this->messages->findOneBy(['token' => $token]) : null;
    }

    /** Le destinataire dit merci : un e-mail part vers l'acheteur (le texte n'est pas conservé) */
    public function thank(GiftMessage $message, array $d): void
    {
        $text = trim(str_replace("\r\n", "\n", (string) ($d['text'] ?? '')));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($d['name'] ?? '')));
        $errors = [];
        if ($message->getThanksCount() >= self::MAX_THANKS) {
            $errors['text'] = 'Vos remerciements ont déjà été transmis.';
        } elseif ($text === '') {
            $errors['text'] = 'Écrivez quelques mots.';
        } elseif (mb_strlen($text) > self::MAX_THANKS_TEXT) {
            $errors['text'] = self::MAX_THANKS_TEXT.' caractères au maximum.';
        }
        if (mb_strlen($name) > GiftMessage::MAX_NAME) {
            $errors['name'] = GiftMessage::MAX_NAME.' caractères au maximum.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        $this->mailer->sendGiftMessageThanks($message, $text, $name === '' ? null : $name);
        $message->addThanks();
        $this->em->flush();
    }

    public function audioPath(GiftMessage $message): ?string
    {
        $path = $this->dir.'/'.basename((string) $message->getAudioFile());

        return $message->hasAudio() && is_file($path) ? $path : null;
    }

    /**
     * Fin de conservation : messages écrits il y a plus de N mois, supprimés avec leur vocal.
     *
     * @return int nombre de messages (supprimés, ou à supprimer si $dry)
     */
    public function purge(\DateTimeImmutable $cut, bool $dry = false): int
    {
        $old = $this->messages->olderThan($cut);
        if (!$dry) {
            foreach ($old as $m) {
                $this->remove($m, false);
            }
            $this->em->flush();
        }

        return \count($old);
    }

    private function remove(GiftMessage $message, bool $flush = true): void
    {
        $file = $message->getAudioFile();
        $this->em->remove($message);
        if ($flush) {
            $this->em->flush();
        }
        $this->unlink($file);
    }

    /** @return array{0: string, 1: string}|null [type servi, extension] */
    private function audioType(UploadedFile $file): ?array
    {
        $detected = strtolower((string) $file->getMimeType());
        if (isset(self::AUDIO[$detected])) {
            return self::AUDIO[$detected];
        }
        // Certains enregistrements ne sont pas reconnus par le serveur : on se fie alors au type annoncé par le navigateur,
        // limité aux formats audio de la liste (le fichier est toujours servi comme du son, jamais comme une page)
        $client = strtolower(explode(';', (string) $file->getClientMimeType())[0]);

        return \in_array($detected, ['application/octet-stream', ''], true) && isset(self::AUDIO[$client]) ? self::AUDIO[$client] : null;
    }

    private function store(UploadedFile $file, string $ext): string
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0770, true);
        }
        $name = bin2hex(random_bytes(16)).'.'.$ext;
        $file->move($this->dir, $name);

        return $name;
    }

    private function unlink(?string $file): void
    {
        $path = $this->dir.'/'.basename((string) $file);
        if ($file !== null && $file !== '' && is_file($path)) {
            @unlink($path);
        }
    }
}
