<?php

namespace App\Entity;

use App\Repository\HiddenPebbleFindRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Galet caché trouvé : qui, quelle semaine (AAAA-Wss, heure de Paris), à quel rang et le bon d'achat remis.
 * Un client gagne au plus une fois par semaine ; le rang est unique par semaine, ce qui borne le nombre de gagnants.
 */
#[ORM\Entity(repositoryClass: HiddenPebbleFindRepository::class)]
#[ORM\Table(name: 'hidden_pebble_find')]
#[ORM\UniqueConstraint(name: 'uniq_hidden_pebble_user_week', columns: ['user_id', 'week_key'])]
#[ORM\UniqueConstraint(name: 'uniq_hidden_pebble_week_rank', columns: ['week_key', 'week_rank'])]
class HiddenPebbleFind
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'week_key', length: 10)]
    private string $weekKey;

    #[ORM\Column(name: 'week_rank', type: 'smallint')]
    private int $rank;

    /** Page de la cachette (clé de route du site : shop, product…) */
    #[ORM\Column(length: 30)]
    private string $page;

    /** Code du bon d'achat (PromoCode) */
    #[ORM\Column(length: 40)]
    private string $promoCode;

    #[ORM\Column]
    private \DateTimeImmutable $foundAt;

    public function __construct(User $user, string $weekKey, int $rank, string $page, string $promoCode)
    {
        $this->user = $user;
        $this->weekKey = $weekKey;
        $this->rank = $rank;
        $this->page = $page;
        $this->promoCode = $promoCode;
        $this->foundAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getWeekKey(): string { return $this->weekKey; }
    public function getRank(): int { return $this->rank; }
    public function getPage(): string { return $this->page; }
    public function getPromoCode(): string { return $this->promoCode; }
    public function getFoundAt(): \DateTimeImmutable { return $this->foundAt; }
}
