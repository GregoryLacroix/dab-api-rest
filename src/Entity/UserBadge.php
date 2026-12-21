<?php

namespace App\Entity;

use App\Repository\UserBadgeRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Badge de collectionneur obtenu par un client (« Ma collection »). Les badges se calculent à partir des commandes
 * et de l'activité ; on les enregistre pour garder la date d'obtention, l'éventuel bon d'achat offert et l'affichage « Nouveau ! ».
 */
#[ORM\Entity(repositoryClass: UserBadgeRepository::class)]
#[ORM\Table(name: 'user_badge')]
#[ORM\UniqueConstraint(name: 'uniq_user_badge', columns: ['user_id', 'badge'])]
class UserBadge
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 30)]
    private string $badge;

    #[ORM\Column]
    private \DateTimeImmutable $earnedAt;

    /** Vu par le client dans « Ma collection » (sinon affiché « Nouveau ! ») */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $seenAt = null;

    /** Bon d'achat offert avec ce badge (code de carte cadeau) */
    #[ORM\Column(length: 24, nullable: true)]
    private ?string $rewardCode = null;

    public function __construct(User $user, string $badge)
    {
        $this->user = $user;
        $this->badge = $badge;
        $this->earnedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getBadge(): string { return $this->badge; }
    public function getEarnedAt(): \DateTimeImmutable { return $this->earnedAt; }
    public function getSeenAt(): ?\DateTimeImmutable { return $this->seenAt; }
    public function markSeen(): void { $this->seenAt ??= new \DateTimeImmutable(); }
    public function getRewardCode(): ?string { return $this->rewardCode; }
    public function setRewardCode(?string $code): static { $this->rewardCode = $code; return $this; }
}
