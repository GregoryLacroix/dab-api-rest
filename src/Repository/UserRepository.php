<?php

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<User> */
class UserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function findOneByEmail(string $email): ?User
    {
        return $this->findOneBy(['email' => mb_strtolower(trim($email))]);
    }

    public function findOneByResetHash(string $hash): ?User
    {
        return $this->findOneBy(['resetHash' => $hash]);
    }

    public function findOneByVerificationHash(string $hash): ?User
    {
        return $this->findOneBy(['verificationHash' => $hash]);
    }

    /** Back-office « Clients » : recherche par nom ou e-mail ; tri « recent » (défaut), « oldest » ou « name » */
    public function search(?string $q, string $sort = 'recent'): QueryBuilder
    {
        $qb = $this->createQueryBuilder('u');
        $q = $q === null ? '' : trim($q);
        if ($q !== '') {
            $qb->andWhere('LOWER(u.name) LIKE :q OR LOWER(u.email) LIKE :q')->setParameter('q', '%'.mb_strtolower($q).'%');
        }
        match ($sort) {
            'name' => $qb->orderBy('u.name', 'ASC')->addOrderBy('u.id', 'ASC'),
            'oldest' => $qb->orderBy('u.createdAt', 'ASC')->addOrderBy('u.id', 'ASC'),
            default => $qb->orderBy('u.createdAt', 'DESC')->addOrderBy('u.id', 'DESC'),
        };

        return $qb;
    }

    public function countSince(\DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('u')->select('COUNT(u.id)')->where('u.createdAt >= :s')->setParameter('s', $since)->getQuery()->getSingleScalarResult();
    }
}
