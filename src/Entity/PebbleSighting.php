<?php

namespace App\Entity;

use App\Repository\PebbleSightingRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Découverte d'un galet voyageur : qui (prénom), où (ville, et position approximative si la personne l'a partagée,
 * arrondie à ~1 km), un petit mot, une photo facultative (visible après validation). Masquable dans le back-office.
 */
#[ORM\Entity(repositoryClass: PebbleSightingRepository::class)]
#[ORM\Table(name: 'pebble_sighting')]
#[ORM\Index(columns: ['photo_status'], name: 'idx_pebble_sighting_photo')]
class PebbleSighting
{
    public const PHOTO_NONE = 'none';
    public const PHOTO_PENDING = 'pending';
    public const PHOTO_APPROVED = 'approved';
    public const PHOTO_REJECTED = 'rejected';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private TravelPebble $pebble;

    #[ORM\Column(length: 40)]
    private string $finderName = '';

    #[ORM\Column(length: 120)]
    private string $city = '';

    #[ORM\Column(nullable: true)]
    private ?float $lat = null;

    #[ORM\Column(nullable: true)]
    private ?float $lng = null;

    // Prochaine étape annoncée par la personne (« En vacances à Biarritz ») et sa position approximative
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $nextPlace = null;

    #[ORM\Column(nullable: true)]
    private ?float $nextLat = null;

    #[ORM\Column(nullable: true)]
    private ?float $nextLng = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $message = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $photo = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $photoFile = null;

    #[ORM\Column(length: 10)]
    private string $photoStatus = self::PHOTO_NONE;

    #[ORM\Column]
    private bool $hidden = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(TravelPebble $pebble, string $finderName, string $city, ?float $lat, ?float $lng, ?string $message)
    {
        $this->pebble = $pebble;
        $this->finderName = $finderName;
        $this->city = $city;
        // Position arrondie (2 décimales ≈ 1 km) : on montre le voyage, pas l'adresse de la personne
        $this->lat = $lat === null ? null : round($lat, 2);
        $this->lng = $lng === null ? null : round($lng, 2);
        $this->message = $message;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getPebble(): TravelPebble { return $this->pebble; }
    public function getFinderName(): string { return $this->finderName; }
    public function getCity(): string { return $this->city; }
    public function getLat(): ?float { return $this->lat; }
    public function getLng(): ?float { return $this->lng; }
    public function getMessage(): ?string { return $this->message; }
    public function getPhoto(): ?string { return $this->photo; }
    public function getPhotoFile(): ?string { return $this->photoFile; }
    public function getPhotoStatus(): string { return $this->photoStatus; }
    public function isHidden(): bool { return $this->hidden; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function setPhoto(string $url, string $file): static { $this->photo = $url; $this->photoFile = $file; $this->photoStatus = self::PHOTO_PENDING; return $this; }
    public function setPhotoStatus(string $s): static { $this->photoStatus = $s; return $this; }
    public function setHidden(bool $h): static { $this->hidden = $h; return $this; }
    public function getNextPlace(): ?string { return $this->nextPlace; }

    /** Prochaine étape annoncée (position arrondie à ~1 km, si le lieu a été retrouvé) */
    public function setNext(?string $place, ?float $lat, ?float $lng): static
    {
        $this->nextPlace = $place;
        $this->nextLat = $place !== null && $lat !== null ? round($lat, 2) : null;
        $this->nextLng = $place !== null && $lng !== null ? round($lng, 2) : null;

        return $this;
    }

    /** @return array{place: string, lat: ?float, lng: ?float}|null */
    public function nextStop(): ?array
    {
        return $this->nextPlace === null ? null : ['place' => $this->nextPlace, 'lat' => $this->nextLat, 'lng' => $this->nextLng];
    }

    /** Position approximative (arrondie à ~1 km), ex. retrouvée d'après la ville */
    public function setPosition(float $lat, float $lng): static { $this->lat = round($lat, 2); $this->lng = round($lng, 2); return $this; }

    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->finderName,
            'city' => $this->city,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'message' => $this->message,
            'nextPlace' => $this->nextPlace,
            'photo' => $this->photoStatus === self::PHOTO_APPROVED ? $this->photo : null,
            'date' => $this->createdAt->format(\DATE_ATOM),
        ];
    }

    public function toAdminArray(): array
    {
        return ['photo' => $this->photo, 'photoStatus' => $this->photoStatus, 'hidden' => $this->hidden,
            'pebble' => ['id' => $this->pebble->getId(), 'code' => $this->pebble->getCode(), 'name' => $this->pebble->getName()]] + $this->toPublicArray();
    }
}
