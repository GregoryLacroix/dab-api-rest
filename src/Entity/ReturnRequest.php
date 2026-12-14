<?php

namespace App\Entity;

use App\Repository\ReturnRequestRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// Demande de retour (droit de rétractation) faite par le client depuis « Mon compte » :
// demandée -> acceptée (le client reçoit l'adresse de retour) -> remboursée (à la réception du colis, avec avoir)
//          -> refusée (avec un message au client)
#[ORM\Entity(repositoryClass: ReturnRequestRepository::class)]
#[ORM\Index(columns: ['status'])]
class ReturnRequest
{
    public const REQUESTED = 'demandée';
    public const ACCEPTED = 'acceptée';
    public const REFUSED = 'refusée';
    public const REFUNDED = 'remboursée';
    public const OPEN = [self::REQUESTED, self::ACCEPTED];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Order $order;

    /** @var list<array{index: int, qty: int, name: string}> lignes de la commande à retourner */
    #[ORM\Column(type: Types::JSON)]
    private array $items;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $reason;

    #[ORM\Column(length: 20)]
    private string $status = self::REQUESTED;

    // Message de l'atelier au client (instructions de retour, motif du refus)
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $note = null;

    // Remboursement partiel correspondant (Order::getRefunds()), 0 = remboursement total de la commande
    #[ORM\Column(nullable: true)]
    private ?int $refundId = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    public function __construct(Order $order, array $items, ?string $reason)
    {
        $this->order = $order;
        $this->items = $items;
        $reason = $reason === null ? null : trim($reason);
        $this->reason = $reason === '' ? null : $reason;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getOrder(): Order { return $this->order; }
    public function getItems(): array { return $this->items; }
    public function getReason(): ?string { return $this->reason; }
    public function getStatus(): string { return $this->status; }
    public function isOpen(): bool { return \in_array($this->status, self::OPEN, true); }
    public function getNote(): ?string { return $this->note; }
    public function getRefundId(): ?int { return $this->refundId; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getDecidedAt(): ?\DateTimeImmutable { return $this->decidedAt; }

    public function decide(string $status, ?string $note): static
    {
        $this->status = $status;
        $note = $note === null ? null : trim($note);
        $this->note = $note === '' ? null : $note;
        $this->decidedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $this;
    }

    public function markRefunded(?int $refundId): static
    {
        $this->status = self::REFUNDED;
        $this->refundId = $refundId;

        return $this;
    }

    /** Pour le client (« Mon compte ») */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'items' => $this->items,
            'reason' => $this->reason,
            'note' => $this->note,
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
            'decidedAt' => $this->decidedAt?->format(\DATE_ATOM),
        ];
    }

    /** Pour le back-office : + la commande */
    public function toAdminArray(): array
    {
        $o = $this->order;

        return $this->toArray() + ['order' => [
            'id' => $o->getReference(), 'customer' => ['name' => $o->getCustomerName(), 'email' => $o->getCustomerEmail()],
            'status' => $o->getStatus()->value, 'total' => Money::fromCents($o->getTotalCents()),
            'refundable' => Money::fromCents($o->getRefundableCents()),
            'deadline' => $o->getWithdrawalDeadline()?->format(\DATE_ATOM),
            'lines' => array_map(static fn (array $i) => ['name' => $i['name'], 'price' => $i['price'], 'qty' => $i['qty']], $o->getItems()),
        ]];
    }
}
