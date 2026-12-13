<?php

namespace App\Entity;

use App\Repository\WorkshopRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// Session d'atelier de peinture sur galets : une date, un lieu, un nombre de places, un tarif adulte (et éventuellement enfant).
// Une réservation est une commande (Order) rattachée à la session : paiement Stripe, facture, remboursement et export comptable
// fonctionnent comme pour la boutique. Les places sont décomptées par une requête atomique (comme le stock des pièces uniques).
#[ORM\Entity(repositoryClass: WorkshopRepository::class)]
#[ORM\Index(columns: ['starts_at'])]
class Workshop
{
    /** Annulation (avec remboursement) possible depuis le compte du client jusqu'à 48 h avant le début */
    public const CANCEL_HOURS = 48;
    public const TZ = 'Europe/Paris';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    private string $title = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $description = '';

    // Début de la session, enregistré en HEURE DE PARIS (« 14:00 » reste 14:00 quel que soit le fuseau du serveur PHP).
    // Toujours lire avec getStartsAt(), qui rend une date avec le bon fuseau.
    #[ORM\Column]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column]
    private int $durationMinutes = 120;

    // Lieu propre à chaque session : nom (ex. « Café des Arts ») et adresse complète
    #[ORM\Column(length: 120)]
    private string $placeName = '';

    #[ORM\Column(length: 255)]
    private string $address = '';

    #[ORM\Column]
    private int $capacity = 8;

    // Places prises (commandes en attente de paiement comprises : la page de paiement dure 31 minutes)
    #[ORM\Column(options: ['default' => 0])]
    private int $booked = 0;

    #[ORM\Column]
    private int $priceCents = 0;

    // Tarif enfant (null = pas de tarif enfant pour cette session)
    #[ORM\Column(nullable: true)]
    private ?int $childPriceCents = null;

    // Précision affichée sous le tarif enfant (ex. « de 6 à 12 ans, accompagné d'un adulte »)
    #[ORM\Column(length: 160, nullable: true)]
    private ?string $childNote = null;

    #[ORM\Column]
    private bool $published = true;

    // Session annulée par l'atelier (toutes les réservations sont remboursées)
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->startsAt = new \DateTimeImmutable('+7 days 14:00', new \DateTimeZone(self::TZ));
    }

    public function getId(): ?int { return $this->id; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $t): static { $this->title = trim($t); return $this; }
    public function getDescription(): string { return $this->description; }
    public function setDescription(string $d): static { $this->description = trim($d); return $this; }
    public function getStartsAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->startsAt->format('Y-m-d H:i:s'), new \DateTimeZone(self::TZ));
    }
    public function setStartsAt(\DateTimeImmutable $at): static { $this->startsAt = $at->setTimezone(new \DateTimeZone(self::TZ)); return $this; }
    public function getEndsAt(): \DateTimeImmutable { return $this->getStartsAt()->modify('+'.$this->durationMinutes.' minutes'); }
    public function getDurationMinutes(): int { return $this->durationMinutes; }
    public function setDurationMinutes(int $m): static { $this->durationMinutes = $m; return $this; }
    public function getPlaceName(): string { return $this->placeName; }
    public function setPlaceName(string $n): static { $this->placeName = trim($n); return $this; }
    public function getAddress(): string { return $this->address; }
    public function setAddress(string $a): static { $this->address = trim($a); return $this; }
    public function getCapacity(): int { return $this->capacity; }
    public function setCapacity(int $c): static { $this->capacity = $c; return $this; }
    public function getBooked(): int { return $this->booked; }
    public function getSeatsLeft(): int { return max(0, $this->capacity - $this->booked); }
    public function getPriceCents(): int { return $this->priceCents; }
    public function setPriceCents(int $c): static { $this->priceCents = $c; return $this; }
    public function getChildPriceCents(): ?int { return $this->childPriceCents; }
    public function setChildPriceCents(?int $c): static { $this->childPriceCents = $c; return $this; }
    public function getChildNote(): ?string { return $this->childNote; }
    public function setChildNote(?string $n): static { $n = $n === null ? null : trim($n); $this->childNote = $n === '' ? null : $n; return $this; }
    public function isPublished(): bool { return $this->published; }
    public function setPublished(bool $p): static { $this->published = $p; return $this; }
    public function getCancelledAt(): ?\DateTimeImmutable { return $this->cancelledAt; }
    public function cancel(): static { $this->cancelledAt ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC')); $this->published = false; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** Réservable : publiée, pas annulée, pas encore commencée */
    public function isBookable(?\DateTimeImmutable $now = null): bool
    {
        return $this->published && $this->cancelledAt === null && $this->getStartsAt() > ($now ?? new \DateTimeImmutable());
    }

    /** Date limite d'annulation par le client */
    public function getCancellableUntil(): \DateTimeImmutable
    {
        return $this->getStartsAt()->modify('-'.self::CANCEL_HOURS.' hours');
    }

    /** « samedi 10 janvier 2027 à 14:00 » / « Saturday 10 January 2027 at 14:00 » (heure de Paris) */
    public function whenLabel(string $lang = 'fr'): string
    {
        $paris = $this->getStartsAt();
        if ($lang === 'en') {
            return $paris->format('l j F Y \a\t H:i');
        }
        $days = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
        $months = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

        return $days[(int) $paris->format('N') - 1].' '.$paris->format('j').' '.$months[(int) $paris->format('n') - 1].' '.$paris->format('Y').' à '.$paris->format('H:i');
    }

    /** Forme exposée au React (site public) */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'startsAt' => $this->getStartsAt()->format(\DATE_ATOM),
            'endsAt' => $this->getEndsAt()->format(\DATE_ATOM),
            'durationMinutes' => $this->durationMinutes,
            'place' => ['name' => $this->placeName, 'address' => $this->address],
            'price' => Money::fromCents($this->priceCents),
            'childPrice' => $this->childPriceCents === null ? null : Money::fromCents($this->childPriceCents),
            'childNote' => $this->childNote,
            'capacity' => $this->capacity,
            'seatsLeft' => $this->getSeatsLeft(),
            'bookable' => $this->isBookable(),
            'cancelled' => $this->cancelledAt !== null,
        ];
    }

    /** Back-office : + publication et places prises */
    public function toAdminArray(): array
    {
        return $this->toArray() + ['published' => $this->published, 'booked' => $this->booked, 'createdAt' => $this->createdAt->format(\DATE_ATOM)];
    }
}
