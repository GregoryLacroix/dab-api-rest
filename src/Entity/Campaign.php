<?php

namespace App\Entity;

use App\Repository\CampaignRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// Envoi de newsletter. Les e-mails partent par lots (commande app:newsletter-send) : `lastSubscriberId` mémorise où l'on en est.
#[ORM\Entity(repositoryClass: CampaignRepository::class)]
#[ORM\Table(name: 'newsletter_campaign')]
class Campaign
{
    public const RUNNING = 'en cours';
    public const DONE = 'terminée';
    public const CANCELLED = 'annulée';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 200)]
    private string $subject = '';

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $subjectEn = null;

    #[ORM\Column(type: Types::TEXT)]
    private string $body = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $bodyEn = null;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $buttonLabel = null;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $buttonLabelEn = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $buttonUrl = null;

    #[ORM\Column(length: 12)]
    private string $status = self::RUNNING;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $lastSubscriberId = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $totalCount = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $sentCount = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $failedCount = 0;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function setContent(string $subject, ?string $subjectEn, string $body, ?string $bodyEn, ?string $buttonLabel, ?string $buttonLabelEn, ?string $buttonUrl): static
    {
        $this->subject = $subject; $this->subjectEn = $subjectEn; $this->body = $body; $this->bodyEn = $bodyEn;
        $this->buttonLabel = $buttonLabel; $this->buttonLabelEn = $buttonLabelEn; $this->buttonUrl = $buttonUrl;

        return $this;
    }
    /** Contenu dans la langue de l'abonné (français si la version anglaise est vide) */
    public function contentFor(string $lang): array
    {
        $en = $lang === 'en';

        return [
            'subject' => ($en && $this->subjectEn) ? $this->subjectEn : $this->subject,
            'body' => ($en && $this->bodyEn) ? $this->bodyEn : $this->body,
            'buttonLabel' => ($en && $this->buttonLabelEn) ? $this->buttonLabelEn : $this->buttonLabel,
            'buttonUrl' => $this->buttonUrl,
        ];
    }
    public function getStatus(): string { return $this->status; }
    public function isRunning(): bool { return $this->status === self::RUNNING; }
    public function getLastSubscriberId(): int { return $this->lastSubscriberId; }
    public function setTotalCount(int $n): static { $this->totalCount = $n; return $this; }
    public function advance(int $subscriberId, bool $ok): static
    {
        $this->lastSubscriberId = $subscriberId;
        $ok ? ++$this->sentCount : ++$this->failedCount;

        return $this;
    }
    public function finish(): static { $this->status = self::DONE; $this->finishedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC')); return $this; }
    public function cancel(): static { $this->status = self::CANCELLED; $this->finishedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC')); return $this; }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'subject' => $this->subject, 'subjectEn' => $this->subjectEn, 'status' => $this->status,
            'createdAt' => $this->createdAt->format(\DATE_ATOM), 'finishedAt' => $this->finishedAt?->format(\DATE_ATOM),
            'total' => $this->totalCount, 'sent' => $this->sentCount, 'failed' => $this->failedCount,
        ];
    }
}
