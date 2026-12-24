<?php

namespace App\Entity;

use App\Repository\RicochetScoreRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Défi ricochets : meilleur score d'un client pour un mois (AAAA-MM, heure de Paris), et compteur de lancers du jour.
 * Les ricochets sont calculés par le serveur à partir de la force envoyée : le navigateur ne fournit jamais le score.
 */
#[ORM\Entity(repositoryClass: RicochetScoreRepository::class)]
#[ORM\Table(name: 'ricochet_score')]
#[ORM\UniqueConstraint(name: 'uniq_ricochet_user_month', columns: ['user_id', 'month'])]
#[ORM\Index(name: 'idx_ricochet_month_best', columns: ['month', 'best'])]
class RicochetScore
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

    #[ORM\Column(type: 'smallint')]
    private int $best = 0;

    /** Moment du meilleur score (départage : le premier arrivé gagne) */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $bestAt = null;

    /** Jour (AAAA-MM-JJ, Paris) du compteur de lancers */
    #[ORM\Column(length: 10)]
    private string $day = '';

    #[ORM\Column(type: 'smallint')]
    private int $throwsToday = 0;

    #[ORM\Column(type: 'integer')]
    private int $throwsTotal = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastThrowAt = null;

    public function __construct(User $user, string $month)
    {
        $this->user = $user;
        $this->month = $month;
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getMonth(): string { return $this->month; }
    public function getBest(): int { return $this->best; }
    public function getBestAt(): ?\DateTimeImmutable { return $this->bestAt; }
    public function getDay(): string { return $this->day; }
    public function getThrowsToday(): int { return $this->throwsToday; }
    public function getThrowsTotal(): int { return $this->throwsTotal; }
    public function getLastThrowAt(): ?\DateTimeImmutable { return $this->lastThrowAt; }

    /** Compte un lancer (remise à zéro du compteur quotidien si le jour a changé) ; garde le meilleur score */
    public function record(int $skips, string $day, \DateTimeImmutable $at): void
    {
        if ($this->day !== $day) {
            $this->day = $day;
            $this->throwsToday = 0;
        }
        ++$this->throwsToday;
        ++$this->throwsTotal;
        $this->lastThrowAt = $at;
        if ($skips > $this->best) {
            $this->best = $skips;
            $this->bestAt = $at;
        }
    }

    public function throwsOn(string $day): int
    {
        return $this->day === $day ? $this->throwsToday : 0;
    }
}
