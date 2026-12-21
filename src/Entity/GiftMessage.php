<?php

namespace App\Entity;

use App\Repository\GiftMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Galet message : un message écrit et/ou vocal que l'acheteur laisse pour la personne qui reçoit le galet.
 * Une petite carte avec un QR code (lien secret /message/{token}) est glissée dans le colis.
 * Un message par commande ; il s'écrit après le paiement et se modifie jusqu'à l'expédition.
 */
#[ORM\Entity(repositoryClass: GiftMessageRepository::class)]
#[ORM\Table(name: 'gift_message')]
class GiftMessage
{
    public const MAX_TEXT = 1000;
    public const MAX_NAME = 60;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32, unique: true)]
    private string $token;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'order_id', nullable: false, unique: true, onDelete: 'CASCADE')]
    private Order $order;

    #[ORM\Column(length: 60)]
    private string $fromName = '';

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $toName = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $text = null;

    /** Fichier du vocal (nom aléatoire, rangé hors du dossier public : var/gift-messages) */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $audioFile = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $audioMime = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $audioSeconds = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** Première ouverture par le destinataire (les ouvertures avant l'expédition sont des essais : non comptées) */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $openedAt = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $openCount = 0;

    /** Nombre de « merci » envoyés par le destinataire (limité) */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $thanksCount = 0;

    public function __construct(Order $order)
    {
        $this->order = $order;
        $this->token = bin2hex(random_bytes(12));
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getToken(): string { return $this->token; }
    public function getOrder(): Order { return $this->order; }
    public function getFromName(): string { return $this->fromName; }
    public function getToName(): ?string { return $this->toName; }
    public function getText(): ?string { return $this->text; }
    public function getAudioFile(): ?string { return $this->audioFile; }
    public function getAudioMime(): ?string { return $this->audioMime; }
    public function getAudioSeconds(): ?int { return $this->audioSeconds; }
    public function hasAudio(): bool { return $this->audioFile !== null; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getOpenedAt(): ?\DateTimeImmutable { return $this->openedAt; }
    public function getOpenCount(): int { return $this->openCount; }
    public function getThanksCount(): int { return $this->thanksCount; }

    public function write(string $fromName, ?string $toName, ?string $text): static
    {
        $this->fromName = $fromName;
        $this->toName = $toName === null || trim($toName) === '' ? null : trim($toName);
        $this->text = $text === null || trim($text) === '' ? null : trim($text);
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function setAudio(?string $file, ?string $mime, ?int $seconds): static
    {
        $this->audioFile = $file;
        $this->audioMime = $file !== null ? $mime : null;
        $this->audioSeconds = $file !== null ? $seconds : null;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    /** Ouverture par le destinataire : comptée seulement une fois le colis parti */
    public function markOpened(): void
    {
        if ($this->order->getShippedAt() === null) {
            return;
        }
        $this->openedAt ??= new \DateTimeImmutable();
        ++$this->openCount;
    }

    public function addThanks(): void { ++$this->thanksCount; }

    /** Page du destinataire */
    public function toPublicArray(): array
    {
        return [
            'fromName' => $this->fromName,
            'toName' => $this->toName,
            'text' => $this->text,
            'audio' => $this->hasAudio() ? ['seconds' => $this->audioSeconds, 'mime' => $this->audioMime] : null,
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
            'canThank' => $this->thanksCount < 3,
        ];
    }

    /** Page de l'acheteur (rédaction) */
    public function toOwnerArray(): array
    {
        return $this->toPublicArray() + [
            'updatedAt' => $this->updatedAt->format(\DATE_ATOM),
            'openedAt' => $this->openedAt?->format(\DATE_ATOM),
            'thanksCount' => $this->thanksCount,
        ];
    }

    /** Back-office : jamais le contenu (le message est privé), seulement ce qu'il faut pour préparer la carte */
    public function toAdminArray(): array
    {
        return [
            'id' => $this->id,
            'token' => $this->token,
            'reference' => $this->order->getReference(),
            'customer' => $this->order->getCustomerName(),
            'toName' => $this->toName,
            'hasText' => $this->text !== null,
            'audioSeconds' => $this->audioSeconds,
            'hasAudio' => $this->hasAudio(),
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
            'updatedAt' => $this->updatedAt->format(\DATE_ATOM),
            'shippedAt' => $this->order->getShippedAt()?->format(\DATE_ATOM),
            'openedAt' => $this->openedAt?->format(\DATE_ATOM),
            'openCount' => $this->openCount,
            'thanksCount' => $this->thanksCount,
        ];
    }
}
