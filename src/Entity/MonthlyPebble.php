<?php

namespace App\Entity;

use App\Repository\MonthlyPebbleRepository;
use Doctrine\ORM\Mapping as ORM;

/** Galet du mois : une pièce mise en avant sur l'accueil pendant un mois (AAAA-MM), avec son histoire. Les mois peuvent être programmés à l'avance. */
#[ORM\Entity(repositoryClass: MonthlyPebbleRepository::class)]
#[ORM\Table(name: 'monthly_pebble')]
class MonthlyPebble
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** « 2026-12 » */
    #[ORM\Column(length: 7, unique: true)]
    private string $month;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $title = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $titleEn = null;

    #[ORM\Column(length: 2000, nullable: true)]
    private ?string $story = null;

    #[ORM\Column(length: 2000, nullable: true)]
    private ?string $storyEn = null;

    public function __construct(string $month, Product $product)
    {
        $this->month = $month;
        $this->product = $product;
    }

    public function getId(): ?int { return $this->id; }
    public function getMonth(): string { return $this->month; }
    public function getProduct(): Product { return $this->product; }

    public function edit(string $month, Product $product, ?string $title, ?string $titleEn, ?string $story, ?string $storyEn): void
    {
        $this->month = $month;
        $this->product = $product;
        $this->title = $title;
        $this->titleEn = $titleEn;
        $this->story = $story;
        $this->storyEn = $storyEn;
    }

    /** Dernier jour du mois (pour le compte à rebours) */
    public function endsOn(): string
    {
        return (new \DateTimeImmutable($this->month.'-01'))->format('Y-m-t');
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'month' => $this->month,
            'endsOn' => $this->endsOn(),
            'title' => $this->title,
            'titleEn' => $this->titleEn,
            'story' => $this->story,
            'storyEn' => $this->storyEn,
            'product' => $this->product->toArray(),
        ];
    }
}
