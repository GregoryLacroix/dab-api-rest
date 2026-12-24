<?php

namespace App\Entity;

use App\Repository\RicochetWinnerRepository;
use Doctrine\ORM\Mapping as ORM;

/** Défi ricochets : gagnant d'un mois (rang, score) et bon d'achat remis. Rang unique par mois : pas de double attribution. */
#[ORM\Entity(repositoryClass: RicochetWinnerRepository::class)]
#[ORM\Table(name: 'ricochet_winner')]
#[ORM\UniqueConstraint(name: 'uniq_ricochet_winner_month_rank', columns: ['month', 'month_rank'])]
class RicochetWinner
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 7)]
    private string $month;

    #[ORM\Column(name: 'month_rank', type: 'smallint')]
    private int $rank;

    #[ORM\Column(type: 'smallint')]
    private int $score;

    #[ORM\Column(length: 40)]
    private string $promoCode;

    #[ORM\Column]
    private \DateTimeImmutable $awardedAt;

    public function __construct(User $user, string $month, int $rank, int $score, string $promoCode)
    {
        $this->user = $user;
        $this->month = $month;
        $this->rank = $rank;
        $this->score = $score;
        $this->promoCode = $promoCode;
        $this->awardedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getMonth(): string { return $this->month; }
    public function getRank(): int { return $this->rank; }
    public function getScore(): int { return $this->score; }
    public function getPromoCode(): string { return $this->promoCode; }
    public function getAwardedAt(): \DateTimeImmutable { return $this->awardedAt; }
}
