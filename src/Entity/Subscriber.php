<?php

namespace App\Entity;

use App\Repository\SubscriberRepository;
use Doctrine\ORM\Mapping as ORM;

// Abonné à la newsletter. Double confirmation : « en attente » tant que le lien reçu par e-mail n'a pas été ouvert.
// Désinscription = la ligne est supprimée (on ne garde pas l'adresse).
#[ORM\Entity(repositoryClass: SubscriberRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_subscriber_email', columns: ['email'])]
class Subscriber
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email;

    #[ORM\Column(length: 2)]
    private string $lang = 'fr';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    // Dernier envoi du lien de confirmation (évite de renvoyer le message en boucle)
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $confirmSentAt = null;

    public function __construct(string $email, string $lang)
    {
        $this->email = mb_strtolower($email);
        $this->lang = $lang === 'en' ? 'en' : 'fr';
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getEmail(): string { return $this->email; }
    public function getLang(): string { return $this->lang; }
    public function setLang(string $lang): static { $this->lang = $lang === 'en' ? 'en' : 'fr'; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isConfirmed(): bool { return $this->confirmedAt !== null; }
    public function confirm(): static { $this->confirmedAt ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC')); return $this; }
    public function getConfirmSentAt(): ?\DateTimeImmutable { return $this->confirmSentAt; }
    public function markConfirmSent(): static { $this->confirmSentAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC')); return $this; }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'lang' => $this->lang,
            'status' => $this->isConfirmed() ? 'confirmé' : 'en attente',
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
            'confirmedAt' => $this->confirmedAt?->format(\DATE_ATOM),
        ];
    }
}
