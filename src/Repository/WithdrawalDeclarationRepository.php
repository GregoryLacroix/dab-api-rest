<?php

namespace App\Repository;

use App\Entity\WithdrawalDeclaration;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<WithdrawalDeclaration> */
class WithdrawalDeclarationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WithdrawalDeclaration::class);
    }

    /** Back-office : ?status=new|handled, plus récentes d'abord */
    public function search(?string $status): QueryBuilder
    {
        $qb = $this->createQueryBuilder('w')->orderBy('w.submittedAt', 'DESC');
        if ($status === WithdrawalDeclaration::NEW || $status === WithdrawalDeclaration::HANDLED) {
            $qb->andWhere('w.status = :s')->setParameter('s', $status);
        }

        return $qb;
    }

    public function countNew(): int
    {
        return $this->count(['status' => WithdrawalDeclaration::NEW]);
    }
}
