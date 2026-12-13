<?php

namespace App\Entity;

use App\Repository\WorkshopWaitlistRepository;
use Doctrine\ORM\Mapping as ORM;

// Liste d'attente d'une session complète : prévenu(e) par e-mail dès qu'assez de places se libèrent (premier arrivé, premier servi).
#[ORM\Entity(repositoryClass: WorkshopWaitlistRepository::class)]
#[ORM\UniqueConstraint(columns: ['workshop_id', 'email'])]
class WorkshopWaitlist
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Workshop $workshop;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(length: 180)]
    private string $email;

    #[ORM\Column]
    private int $seats;

    #[ORM\Column(length: 2)]
    private string $lang;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $notifiedAt = null;

    public function __construct(Workshop $workshop, string $name, string $email, int $seats, string $lang)
    {
        $this->workshop = $workshop;
        $this->name = trim($name);
        $this->email = mb_strtolower(trim($email));
        $this->seats = $seats;
        $this->lang = $lang === 'en' ? 'en' : 'fr';
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getWorkshop(): Workshop { return $this->workshop; }
    public function getName(): string { return $this->name; }
    public function getEmail(): string { return $this->email; }
    public function getSeats(): int { return $this->seats; }
    public function getLang(): string { return $this->lang; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getNotifiedAt(): ?\DateTimeImmutable { return $this->notifiedAt; }
    public function markNotified(): static { $this->notifiedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC')); return $this; }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'email' => $this->email, 'seats' => $this->seats,
            'createdAt' => $this->createdAt->format(\DATE_ATOM), 'notifiedAt' => $this->notifiedAt?->format(\DATE_ATOM),
        ];
    }
}
