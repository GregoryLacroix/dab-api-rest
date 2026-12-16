<?php

namespace App\Entity;

use App\Repository\MarketEventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Agenda : un marché, une foire ou un salon où l'atelier expose (dates en jours, heure de Paris).
 * Affiché sur la page /agenda et dans l'encart « Prochain marché » de l'accueil, si l'agenda est activé (Contenu du site).
 */
#[ORM\Entity(repositoryClass: MarketEventRepository::class)]
#[ORM\Table(name: 'market_event')]
#[ORM\Index(columns: ['starts_on'], name: 'idx_market_event_starts')]
class MarketEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    private string $name = '';

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $nameEn = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $startsOn;

    // Dernier jour (inclus) pour un événement sur plusieurs jours ; null = un seul jour
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endsOn = null;

    // Horaires en texte libre : « 9 h – 18 h », « samedi 10 h – 19 h, dimanche 10 h – 18 h »
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $hours = null;

    #[ORM\Column(length: 120)]
    private string $placeName = '';

    #[ORM\Column(length: 255)]
    private string $address = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $descriptionEn = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $image = null;

    // Site ou page Facebook de l'événement
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $url = null;

    #[ORM\Column]
    private bool $published = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->startsOn = new \DateTimeImmutable('today');
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getStartsOn(): \DateTimeImmutable { return $this->startsOn; }
    public function getEndsOn(): ?\DateTimeImmutable { return $this->endsOn; }
    public function lastDay(): \DateTimeImmutable { return $this->endsOn ?? $this->startsOn; }
    public function isPublished(): bool { return $this->published; }

    public function fill(string $name, ?string $nameEn, \DateTimeImmutable $startsOn, ?\DateTimeImmutable $endsOn, ?string $hours, string $placeName,
        string $address, ?string $description, ?string $descriptionEn, ?string $image, ?string $url, bool $published): static
    {
        $this->name = $name;
        $this->nameEn = $nameEn;
        $this->startsOn = $startsOn;
        $this->endsOn = $endsOn !== null && $endsOn->format('Y-m-d') !== $startsOn->format('Y-m-d') ? $endsOn : null;
        $this->hours = $hours;
        $this->placeName = $placeName;
        $this->address = $address;
        $this->description = $description;
        $this->descriptionEn = $descriptionEn;
        $this->image = $image;
        $this->url = $url;
        $this->published = $published;

        return $this;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'nameEn' => $this->nameEn,
            'startsOn' => $this->startsOn->format('Y-m-d'),
            'endsOn' => $this->endsOn?->format('Y-m-d'),
            'hours' => $this->hours,
            'placeName' => $this->placeName,
            'address' => $this->address,
            'mapUrl' => 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($this->placeName.', '.$this->address),
            'description' => $this->description,
            'descriptionEn' => $this->descriptionEn,
            'image' => $this->image,
            'url' => $this->url,
            'published' => $this->published,
        ];
    }
}
