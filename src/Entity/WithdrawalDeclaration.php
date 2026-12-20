<?php

namespace App\Entity;

use App\Repository\WithdrawalDeclarationRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Déclaration de rétractation envoyée en ligne (« Renoncer au contrat ici », articles L.221-21 et D.221-5 du Code de la consommation).
 * Accessible sans compte. Elle est enregistrée telle quelle, avec la date et l'heure d'envoi, même si la commande n'est pas retrouvée.
 */
#[ORM\Entity(repositoryClass: WithdrawalDeclarationRepository::class)]
#[ORM\Table(name: 'withdrawal_declaration')]
class WithdrawalDeclaration
{
    public const NEW = 'new';
    public const HANDLED = 'handled';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Numéro communiqué au client (RET-AAAAMMJJ-XXXX) */
    #[ORM\Column(length: 24, unique: true)]
    private string $reference;

    /** Commande retrouvée (numéro et e-mail concordants) ; null sinon */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'order_id', nullable: true, onDelete: 'SET NULL')]
    private ?Order $order;

    #[ORM\Column(length: 40)]
    private string $orderRef;

    #[ORM\Column(length: 80)]
    private string $firstName;

    #[ORM\Column(length: 80)]
    private string $lastName;

    /** Adresse où l'accusé de réception est envoyé */
    #[ORM\Column(length: 180)]
    private string $email;

    /** Articles concernés, tels que saisis (vide = toute la commande) */
    #[ORM\Column(length: 1000, nullable: true)]
    private ?string $items;

    #[ORM\Column(length: 1000, nullable: true)]
    private ?string $message;

    #[ORM\Column(length: 2)]
    private string $lang;

    #[ORM\Column]
    private \DateTimeImmutable $submittedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $ackSentAt = null;

    #[ORM\Column(length: 10)]
    private string $status = self::NEW;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $handledAt = null;

    public function __construct(?Order $order, string $orderRef, string $firstName, string $lastName, string $email, ?string $items, ?string $message, string $lang)
    {
        $this->submittedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->reference = 'RET-'.$this->submittedAt->format('Ymd').'-'.substr(str_shuffle('ABCDEFGHJKMNPQRSTUVWXYZ23456789'), 0, 5);
        $this->order = $order;
        $this->orderRef = $orderRef;
        $this->firstName = $firstName;
        $this->lastName = $lastName;
        $this->email = $email;
        $this->items = $items;
        $this->message = $message;
        $this->lang = $lang === 'en' ? 'en' : 'fr';
    }

    public function getId(): ?int { return $this->id; }
    public function getReference(): string { return $this->reference; }
    public function getOrder(): ?Order { return $this->order; }
    public function getOrderRef(): string { return $this->orderRef; }
    public function getFirstName(): string { return $this->firstName; }
    public function getLastName(): string { return $this->lastName; }
    public function getFullName(): string { return $this->firstName.' '.$this->lastName; }
    public function getEmail(): string { return $this->email; }
    public function getItems(): ?string { return $this->items; }
    public function getMessage(): ?string { return $this->message; }
    public function getLang(): string { return $this->lang; }
    public function getSubmittedAt(): \DateTimeImmutable { return $this->submittedAt; }
    public function getStatus(): string { return $this->status; }
    public function markAckSent(): void { $this->ackSentAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC')); }

    public function setHandled(bool $handled): void
    {
        $this->status = $handled ? self::HANDLED : self::NEW;
        $this->handledAt = $handled ? new \DateTimeImmutable('now', new \DateTimeZone('UTC')) : null;
    }

    /** Date et heure d'envoi, à l'heure de Paris (« 20/12/2026 à 20:21 ») */
    public function submittedLabel(bool $en = false): string
    {
        $d = $this->submittedAt->setTimezone(new \DateTimeZone('Europe/Paris'));

        return $en ? $d->format('d/m/Y \a\t H:i').' (Paris time)' : $d->format('d/m/Y à H:i').' (heure de Paris)';
    }

    /** Ce que le client voit (écran de confirmation) */
    public function toPublicArray(): array
    {
        return [
            'reference' => $this->reference,
            'orderRef' => $this->orderRef,
            'firstName' => $this->firstName,
            'lastName' => $this->lastName,
            'email' => $this->email,
            'items' => $this->items,
            'message' => $this->message,
            'submittedAt' => $this->submittedAt->format(\DATE_ATOM),
        ];
    }

    public function toArray(): array
    {
        return $this->toPublicArray() + [
            'id' => $this->id,
            'orderFound' => $this->order !== null,
            'withinPeriod' => $this->withinPeriod(),
            'ackSent' => $this->ackSentAt !== null,
            'status' => $this->status,
            'handledAt' => $this->handledAt?->format(\DATE_ATOM),
        ];
    }

    /** Envoyée dans le délai de 14 jours ? (null : commande non retrouvée ou pas encore expédiée) */
    public function withinPeriod(): ?bool
    {
        $end = $this->order?->getWithdrawalDeadline();

        return $end === null ? null : $this->submittedAt <= $end;
    }
}
