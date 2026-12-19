<?php

namespace App\Entity;

use App\Repository\ProgressBookRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Carnet de suivi : journal de fabrication d'une commande ou d'un devis (fresque), étape par étape avec photos.
 * Visible par le client dans « Mon compte » et par un lien secret (/carnet/{token}) envoyé par e-mail.
 */
#[ORM\Entity(repositoryClass: ProgressBookRepository::class)]
#[ORM\Table(name: 'progress_book')]
class ProgressBook
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32, unique: true)]
    private string $token;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'order_id', nullable: true, onDelete: 'CASCADE')]
    private ?Order $order = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'quote_id', nullable: true, onDelete: 'CASCADE')]
    private ?QuoteRequest $quote = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $title = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @var Collection<int, ProgressEntry> */
    #[ORM\OneToMany(mappedBy: 'book', targetEntity: ProgressEntry::class, cascade: ['remove'])]
    #[ORM\OrderBy(['createdAt' => 'ASC', 'id' => 'ASC'])]
    private Collection $entries;

    public function __construct(?Order $order, ?QuoteRequest $quote)
    {
        $this->order = $order;
        $this->quote = $quote;
        $this->token = bin2hex(random_bytes(12));
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
        $this->entries = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }
    public function getToken(): string { return $this->token; }
    public function getOrder(): ?Order { return $this->order; }
    public function getQuote(): ?QuoteRequest { return $this->quote; }
    public function getTitle(): ?string { return $this->title; }
    public function setTitle(?string $title): static { $this->title = $title === null || trim($title) === '' ? null : trim($title); return $this; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function touch(): void { $this->updatedAt = new \DateTimeImmutable(); }

    /** @return ProgressEntry[] */
    public function getEntries(): array { return $this->entries->toArray(); }

    /** CMD-1042 ou DEV-1007 */
    public function getReference(): string
    {
        return $this->order?->getReference() ?? $this->quote?->getReference() ?? '';
    }

    public function getEmail(): string
    {
        return $this->order?->getCustomerEmail() ?? $this->quote?->getEmail() ?? '';
    }

    public function getCustomerName(): string
    {
        return $this->order?->getCustomerName() ?? $this->quote?->getName() ?? '';
    }

    public function getLang(): string
    {
        return $this->quote?->getLang() ?? 'fr';
    }

    /** Titre affiché : celui choisi par l'admin, sinon les pièces de la commande ou « Votre fresque » */
    public function displayTitle(): string
    {
        if ($this->title !== null) {
            return $this->title;
        }
        if ($this->order !== null) {
            $names = array_map(static fn (array $i) => (string) ($i['name'] ?? ''), $this->order->getItems());

            return implode(', ', \array_slice(array_filter($names), 0, 3)) ?: 'Votre commande';
        }

        return $this->getLang() === 'en' ? 'Your mural' : 'Votre fresque';
    }

    /** Pour le client (page du carnet, « Mon compte ») */
    public function toPublicArray(): array
    {
        return [
            'token' => $this->token,
            'reference' => $this->getReference(),
            'kind' => $this->order !== null ? 'order' : 'quote',
            'title' => $this->displayTitle(),
            'updatedAt' => $this->updatedAt->format(\DATE_ATOM),
            'entries' => array_map(static fn (ProgressEntry $e) => $e->toArray(), $this->getEntries()),
        ];
    }

    public function toAdminArray(): array
    {
        return $this->toPublicArray() + [
            'id' => $this->id,
            'customTitle' => $this->title,
            'customer' => ['name' => $this->getCustomerName(), 'email' => $this->getEmail()],
        ];
    }
}
