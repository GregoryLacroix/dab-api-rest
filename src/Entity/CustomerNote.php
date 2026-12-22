<?php

namespace App\Entity;

use App\Repository\CustomerNoteRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// Note privée du back-office sur un client (« préfère le bleu », « a déjà commandé un prénom »…), rattachée à son adresse
// e-mail : elle suit le client sur toutes ses commandes, qu'il ait un compte ou non. Jamais montrée au client.
#[ORM\Entity(repositoryClass: CustomerNoteRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_customer_note_email', columns: ['email'])]
class CustomerNote
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email;

    #[ORM\Column(type: Types::TEXT)]
    private string $note = '';

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $email)
    {
        $this->email = self::normalize($email);
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function getEmail(): string { return $this->email; }
    public function getNote(): string { return $this->note; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    public function setNote(string $note): static
    {
        $this->note = mb_substr(trim($note), 0, 2000);
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $this;
    }
}
