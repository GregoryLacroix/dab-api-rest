<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Une esquisse proposée au vote (photo + nom) ; le nombre de voix est tenu à jour à chaque vote */
#[ORM\Entity]
#[ORM\Table(name: 'poll_option')]
class PollOption
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'options')]
    #[ORM\JoinColumn(name: 'poll_id', nullable: false, onDelete: 'CASCADE')]
    private Poll $poll;

    #[ORM\Column(length: 80)]
    private string $label = '';

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $labelEn = null;

    #[ORM\Column(length: 500)]
    private string $image = '';

    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    private int $position = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $votes = 0;

    public function __construct(Poll $poll)
    {
        $this->poll = $poll;
    }

    public function getId(): ?int { return $this->id; }
    public function getPoll(): Poll { return $this->poll; }
    public function getLabel(): string { return $this->label; }
    public function getLabelEn(): ?string { return $this->labelEn; }
    public function getImage(): string { return $this->image; }
    public function getPosition(): int { return $this->position; }
    public function getVotes(): int { return $this->votes; }
    public function addVote(): void { ++$this->votes; }

    public function edit(string $label, ?string $labelEn, string $image, int $position): static
    {
        $this->label = $label;
        $this->labelEn = $labelEn ?: null;
        $this->image = $image;
        $this->position = $position;

        return $this;
    }
}
