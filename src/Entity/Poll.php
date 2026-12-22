<?php

namespace App\Entity;

use App\Repository\PollRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Vote du prochain motif : 2 à 4 esquisses proposées aux visiteurs jusqu'à une date de fin.
 * Une fois le galet gagnant peint, il est relié à son produit et les votants qui l'ont demandé sont prévenus.
 */
#[ORM\Entity(repositoryClass: PollRepository::class)]
#[ORM\Table(name: 'poll')]
class Poll
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    private string $title = '';

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $titleEn = null;

    #[ORM\Column(length: 400, nullable: true)]
    private ?string $intro = null;

    #[ORM\Column(length: 400, nullable: true)]
    private ?string $introEn = null;

    #[ORM\Column]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column]
    private \DateTimeImmutable $endsAt;

    /** Galet gagnant mis en vente (produit) */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'product_id', nullable: true, onDelete: 'SET NULL')]
    private ?Product $product = null;

    /** Votants prévenus de la mise en vente */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $notifiedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, PollOption> */
    #[ORM\OneToMany(mappedBy: 'poll', targetEntity: PollOption::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    private Collection $options;

    public function __construct()
    {
        $this->createdAt = $this->startsAt = new \DateTimeImmutable();
        $this->endsAt = new \DateTimeImmutable('+14 days');
        $this->options = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }
    public function getTitle(): string { return $this->title; }
    public function getTitleEn(): ?string { return $this->titleEn; }
    public function getIntro(): ?string { return $this->intro; }
    public function getIntroEn(): ?string { return $this->introEn; }
    public function getStartsAt(): \DateTimeImmutable { return $this->startsAt; }
    public function getEndsAt(): \DateTimeImmutable { return $this->endsAt; }
    public function getProduct(): ?Product { return $this->product; }
    public function setProduct(?Product $product): static { $this->product = $product; return $this; }
    public function getNotifiedAt(): ?\DateTimeImmutable { return $this->notifiedAt; }
    public function markNotified(): void { $this->notifiedAt = new \DateTimeImmutable(); }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function edit(string $title, ?string $titleEn, ?string $intro, ?string $introEn, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): static
    {
        $this->title = $title;
        $this->titleEn = $titleEn ?: null;
        $this->intro = $intro ?: null;
        $this->introEn = $introEn ?: null;
        $this->startsAt = $startsAt;
        $this->endsAt = $endsAt;

        return $this;
    }

    /** @return PollOption[] */
    public function getOptions(): array { return $this->options->toArray(); }
    public function addOption(PollOption $option): void { $this->options->add($option); }
    public function removeOption(PollOption $option): void { $this->options->removeElement($option); }

    /** upcoming (pas encore ouvert), open, closed */
    public function state(?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable();

        return $now < $this->startsAt ? 'upcoming' : ($now < $this->endsAt ? 'open' : 'closed');
    }
}
