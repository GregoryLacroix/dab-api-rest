<?php

namespace App\Entity;

use App\Repository\DateReminderRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Rappel de date importante : le client note une date qui revient chaque année (anniversaire, fête…)
 * et reçoit un e-mail quelques jours avant, avec des idées de cadeaux.
 */
#[ORM\Entity(repositoryClass: DateReminderRepository::class)]
#[ORM\Table(name: 'date_reminder')]
class DateReminder
{
    /** Combien de jours avant la date l'e-mail part */
    public const DAYS_BEFORE = [3, 7, 14, 21, 30];
    public const MAX_PER_USER = 20;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 60)]
    private string $label;

    #[ORM\Column(type: 'smallint')]
    private int $day;

    #[ORM\Column(type: 'smallint')]
    private int $month;

    #[ORM\Column(type: 'smallint')]
    private int $daysBefore;

    #[ORM\Column(length: 2)]
    private string $lang;

    /** Année de la dernière occurrence pour laquelle l'e-mail est parti (un seul e-mail par an) */
    #[ORM\Column(nullable: true)]
    private ?int $lastSentYear = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(User $user, string $label, int $day, int $month, int $daysBefore, string $lang)
    {
        $this->user = $user;
        $this->createdAt = new \DateTimeImmutable();
        $this->edit($label, $day, $month, $daysBefore);
        $this->lang = $lang === 'en' ? 'en' : 'fr';
    }

    public function edit(string $label, int $day, int $month, int $daysBefore): void
    {
        $this->label = $label;
        $this->day = $day;
        $this->month = $month;
        $this->daysBefore = $daysBefore;
        $this->lastSentYear = null; // date modifiée : le prochain rappel peut repartir
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getLabel(): string { return $this->label; }
    public function getDay(): int { return $this->day; }
    public function getMonth(): int { return $this->month; }
    public function getDaysBefore(): int { return $this->daysBefore; }
    public function getLang(): string { return $this->lang; }
    public function getLastSentYear(): ?int { return $this->lastSentYear; }
    public function markSent(int $year): void { $this->lastSentYear = $year; }

    public function toArray(?\DateTimeImmutable $next = null): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'day' => $this->day,
            'month' => $this->month,
            'daysBefore' => $this->daysBefore,
            'next' => $next?->format('Y-m-d'),
        ];
    }
}
