<?php

namespace App\Entity;

use App\Repository\TravelPebbleRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Galet voyageur : petit galet peint, caché par l'atelier avec un QR code au dos. Ceux qui le trouvent racontent où
 * (PebbleSighting) puis le cachent à nouveau ; son voyage s'affiche sur une carte. Page : /galet-voyageur/{code}.
 */
#[ORM\Entity(repositoryClass: TravelPebbleRepository::class)]
#[ORM\Table(name: 'travel_pebble')]
class TravelPebble
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // Code imprimé au dos et dans le QR code (6 caractères sans ambiguïté : pas de 0/O, 1/I)
    #[ORM\Column(length: 12, unique: true)]
    private string $code = '';

    #[ORM\Column(length: 80)]
    private string $name = '';

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $nameEn = null;

    // Son histoire / son message à ceux qui le trouvent
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $story = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $storyEn = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $image = null;

    // Point de départ (là où l'atelier l'a caché)
    #[ORM\Column(length: 120)]
    private string $startPlace = '';

    #[ORM\Column(nullable: true)]
    private ?float $startLat = null;

    #[ORM\Column(nullable: true)]
    private ?float $startLng = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $releasedAt = null;

    #[ORM\Column]
    private bool $published = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $code)
    {
        $this->code = $code;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getCode(): string { return $this->code; }
    public function getName(): string { return $this->name; }
    public function getStartPlace(): string { return $this->startPlace; }
    public function hasStartPosition(): bool { return $this->startLat !== null && $this->startLng !== null; }
    public function setStartPosition(float $lat, float $lng): static { $this->startLat = $lat; $this->startLng = $lng; return $this; }
    public function getStartLat(): ?float { return $this->startLat; }
    public function getStartLng(): ?float { return $this->startLng; }
    public function getReleasedAt(): ?\DateTimeImmutable { return $this->releasedAt; }
    public function isPublished(): bool { return $this->published; }

    public function fill(string $name, ?string $nameEn, ?string $story, ?string $storyEn, ?string $image, string $startPlace,
        ?float $startLat, ?float $startLng, ?\DateTimeImmutable $releasedAt, bool $published): static
    {
        $this->name = $name;
        $this->nameEn = $nameEn;
        $this->story = $story;
        $this->storyEn = $storyEn;
        $this->image = $image;
        $this->startPlace = $startPlace;
        $this->startLat = $startLat;
        $this->startLng = $startLng;
        $this->releasedAt = $releasedAt;
        $this->published = $published;

        return $this;
    }

    /** @param PebbleSighting[] $sightings découvertes visibles, de la plus ancienne à la plus récente */
    public function toArray(array $sightings = [], bool $admin = false): array
    {
        $points = array_values(array_filter(array_merge(
            [$this->startLat !== null && $this->startLng !== null ? [$this->startLat, $this->startLng] : null],
            array_map(static fn (PebbleSighting $s) => $s->getLat() !== null ? [$s->getLat(), $s->getLng()] : null, $sightings),
        )));
        $km = 0.0;
        for ($i = 1, $n = \count($points); $i < $n; ++$i) {
            $km += self::distanceKm($points[$i - 1], $points[$i]);
        }
        $last = $sightings === [] ? null : end($sightings);

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'nameEn' => $this->nameEn,
            'story' => $this->story,
            'storyEn' => $this->storyEn,
            'image' => $this->image,
            'start' => ['place' => $this->startPlace, 'lat' => $this->startLat, 'lng' => $this->startLng, 'date' => ($this->releasedAt ?? $this->createdAt)->format(\DATE_ATOM)],
            'sightingsCount' => \count($sightings),
            'lastSeen' => $last === null ? null : ['city' => $last->getCity(), 'date' => $last->getCreatedAt()->format(\DATE_ATOM)],
            // Prochaine étape annoncée lors de la dernière découverte (en pointillés sur la carte)
            'nextStop' => $last?->nextStop(),
            'km' => (int) round($km),
        ] + ($admin ? ['published' => $this->published, 'releasedAt' => $this->releasedAt?->format('Y-m-d')] : []);
    }

    /** Distance à vol d'oiseau entre deux points [lat, lng], en km (formule de haversine). */
    public static function distanceKm(array $a, array $b): float
    {
        $r = 6371.0;
        $dLat = deg2rad($b[0] - $a[0]);
        $dLng = deg2rad($b[1] - $a[1]);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($h)));
    }
}
