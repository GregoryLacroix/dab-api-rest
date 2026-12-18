<?php

namespace App\Repository;

use App\Entity\Certificate;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Certificate> */
class CertificateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Certificate::class);
    }

    /** @return Certificate[] */
    public function forOrder(string $ref): array
    {
        return $this->findBy(['orderRef' => $ref], ['itemIndex' => 'ASC', 'id' => 'ASC']);
    }

    /** @param string[] $refs @return Certificate[] */
    public function forOrders(array $refs): array
    {
        return $refs === [] ? [] : $this->findBy(['orderRef' => $refs], ['id' => 'DESC']);
    }

    /** Back-office : recherche par numéro, code, commande ou nom de pièce. */
    public function search(string $q): QueryBuilder
    {
        $qb = $this->createQueryBuilder('c')->orderBy('c.id', 'DESC');
        if (trim($q) !== '') {
            $qb->where('c.number LIKE :q OR c.code LIKE :q OR c.orderRef LIKE :q OR c.pieceName LIKE :q OR c.ownerName LIKE :q')
                ->setParameter('q', '%'.addcslashes(trim($q), '%_').'%');
        }

        return $qb;
    }

    /** Dernier numéro attribué pour l'année (« 2026-0042 » -> 42). */
    public function lastSequence(string $year): int
    {
        $last = $this->createQueryBuilder('c')->select('c.number')->where('c.number LIKE :y')->setParameter('y', $year.'-%')
            ->orderBy('c.number', 'DESC')->setMaxResults(1)->getQuery()->getOneOrNullResult();

        return $last === null ? 0 : (int) substr($last['number'], 5);
    }
}
