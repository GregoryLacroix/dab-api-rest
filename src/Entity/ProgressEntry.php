<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Une étape du carnet de suivi : esquisse, peinture, Posca, vernis, prêt à partir… avec une photo et un petit mot */
#[ORM\Entity]
#[ORM\Table(name: 'progress_entry')]
class ProgressEntry
{
    /** Étapes proposées (dans l'ordre de fabrication) ; « note » = simple petit mot */
    public const STEPS = ['sketch', 'paint', 'posca', 'varnish', 'ready', 'note'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'entries')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ProgressBook $book;

    #[ORM\Column(length: 20)]
    private string $step;

    #[ORM\Column(length: 1000, nullable: true)]
    private ?string $message;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $image;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $file;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $notifiedAt = null;

    public function __construct(ProgressBook $book, string $step, ?string $message, ?string $image, ?string $file)
    {
        $this->book = $book;
        $this->step = $step;
        $this->message = $message;
        $this->image = $image;
        $this->file = $file;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getBook(): ProgressBook { return $this->book; }
    public function getStep(): string { return $this->step; }
    public function getMessage(): ?string { return $this->message; }
    public function getImage(): ?string { return $this->image; }
    public function getFile(): ?string { return $this->file; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getNotifiedAt(): ?\DateTimeImmutable { return $this->notifiedAt; }
    public function markNotified(): void { $this->notifiedAt = new \DateTimeImmutable(); }

    public function edit(string $step, ?string $message): void
    {
        $this->step = $step;
        $this->message = $message;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'step' => $this->step,
            'message' => $this->message,
            'image' => $this->image,
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
            'notified' => $this->notifiedAt !== null,
        ];
    }
}
