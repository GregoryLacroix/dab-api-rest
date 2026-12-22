<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Un vote. Un par navigateur (clé aléatoire gardée par le navigateur) et quelques-uns au plus par connexion internet
 * (empreinte de l'adresse IP, chiffrée et irréversible : l'adresse elle-même n'est pas conservée).
 * L'e-mail n'est gardé que si la personne demande à être prévenue de la mise en vente.
 */
#[ORM\Entity]
#[ORM\Table(name: 'poll_vote')]
#[ORM\UniqueConstraint(name: 'uniq_poll_voter', columns: ['poll_id', 'voter_key'])]
#[ORM\Index(name: 'idx_poll_ip', columns: ['poll_id', 'ip_hash'])]
class PollVote
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'poll_id', nullable: false, onDelete: 'CASCADE')]
    private Poll $poll;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'option_id', nullable: false, onDelete: 'CASCADE')]
    private PollOption $option;

    #[ORM\Column(length: 64)]
    private string $voterKey;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $ipHash;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $user;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(length: 2, options: ['default' => 'fr'])]
    private string $lang = 'fr';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(PollOption $option, string $voterKey, ?string $ipHash, ?User $user, string $lang)
    {
        $this->poll = $option->getPoll();
        $this->option = $option;
        $this->voterKey = $voterKey;
        $this->ipHash = $ipHash;
        $this->user = $user;
        $this->lang = $lang === 'en' ? 'en' : 'fr';
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getPoll(): Poll { return $this->poll; }
    public function getOption(): PollOption { return $this->option; }
    public function getUser(): ?User { return $this->user; }
    public function getEmail(): ?string { return $this->email; }
    public function setEmail(?string $email): static { $this->email = $email; return $this; }
    public function getLang(): string { return $this->lang; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    /** Fin de conservation : l'empreinte de connexion et l'e-mail sont effacés, le vote reste compté */
    public function anonymize(): void { $this->ipHash = null; $this->email = null; }
}
