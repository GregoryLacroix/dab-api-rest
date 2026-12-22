<?php

namespace App\Repository;

use App\Entity\CustomerNote;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CustomerNote> */
class CustomerNoteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CustomerNote::class);
    }

    public function findByEmail(string $email): ?CustomerNote
    {
        return $this->findOneBy(['email' => CustomerNote::normalize($email)]);
    }

    /**
     * Notes des adresses données, en une requête (listes du back-office).
     *
     * @param string[] $emails
     *
     * @return array<string, string> e-mail (minuscules) => note
     */
    public function notesFor(array $emails): array
    {
        $emails = array_values(array_unique(array_map(CustomerNote::normalize(...), $emails)));
        if ($emails === []) {
            return [];
        }
        $out = [];
        foreach ($this->findBy(['email' => $emails]) as $n) {
            $out[$n->getEmail()] = $n->getNote();
        }

        return $out;
    }
}
