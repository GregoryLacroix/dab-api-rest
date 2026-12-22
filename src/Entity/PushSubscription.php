<?php

namespace App\Entity;

use App\Repository\PushSubscriptionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// Un appareil (téléphone, ordinateur) d'un administrateur qui a accepté les notifications du back-office.
// L'adresse d'envoi (endpoint) est fournie par le navigateur ; elle est longue, d'où son empreinte SHA-256 pour l'unicité.
#[ORM\Entity(repositoryClass: PushSubscriptionRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_push_endpoint', columns: ['endpoint_hash'])]
class PushSubscription
{
    /** Sujets proposés : clé => libellé (case à cocher par appareil) */
    public const TOPICS = [
        'orders' => 'Commandes payées et acomptes ou soldes de fresques',
        'quotes' => 'Demandes de devis',
        'messages' => 'Messages du formulaire de contact',
        'reviews' => 'Avis à modérer',
        'returns' => 'Retours et rétractations',
        'community' => 'Photos de clients et galets voyageurs',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(type: Types::TEXT)]
    private string $endpoint;

    #[ORM\Column(length: 64)]
    private string $endpointHash;

    #[ORM\Column(length: 120)]
    private string $p256dh;

    #[ORM\Column(length: 60)]
    private string $auth;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $topics = [];

    // Description de l'appareil (« iPhone – Safari ») pour s'y retrouver
    #[ORM\Column(length: 120)]
    private string $label = '';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSentAt = null;

    public function __construct(User $user, string $endpoint)
    {
        $this->user = $user;
        $this->endpoint = $endpoint;
        $this->endpointHash = self::hash($endpoint);
        $this->topics = array_keys(self::TOPICS);
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function hash(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getEndpoint(): string { return $this->endpoint; }
    public function getP256dh(): string { return $this->p256dh; }
    public function getAuth(): string { return $this->auth; }
    public function getLabel(): string { return $this->label; }
    /** @return list<string> */
    public function getTopics(): array { return $this->topics; }

    public function setUser(User $user): static { $this->user = $user; return $this; }

    public function setKeys(string $p256dh, string $auth): static
    {
        $this->p256dh = $p256dh;
        $this->auth = $auth;

        return $this;
    }

    /** @param list<string> $topics sujets inconnus ignorés */
    public function setTopics(array $topics): static
    {
        $this->topics = array_values(array_intersect(array_keys(self::TOPICS), $topics));

        return $this;
    }

    public function wants(string $topic): bool
    {
        return \in_array($topic, $this->topics, true);
    }

    public function setLabel(string $label): static
    {
        $this->label = mb_substr(trim($label), 0, 120);

        return $this;
    }

    public function markSent(): static
    {
        $this->lastSentAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $this;
    }

    public function toArray(): array
    {
        return ['id' => $this->id, 'label' => $this->label, 'topics' => $this->topics,
            'createdAt' => $this->createdAt->format(DATE_ATOM), 'lastSentAt' => $this->lastSentAt?->format(DATE_ATOM)];
    }
}
