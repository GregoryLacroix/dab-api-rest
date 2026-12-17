<?php

namespace App\Repository;

use App\Entity\CustomerPhoto;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CustomerPhoto> */
class CustomerPhotoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CustomerPhoto::class);
    }

    /** Photos validées (les plus récentes d'abord), éventuellement d'un seul produit. */
    public function approved(?int $productId = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')->leftJoin('p.product', 'pr')->addSelect('pr')
            ->where('p.status = :s')->setParameter('s', CustomerPhoto::APPROVED)
            ->orderBy('p.createdAt', 'DESC')->addOrderBy('p.id', 'DESC');
        if ($productId !== null) {
            $qb->andWhere('pr.id = :pid')->setParameter('pid', $productId);
        }

        return $qb;
    }

    /** Back-office : par statut (à valider d'abord). */
    public function forAdmin(?string $status): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')->leftJoin('p.product', 'pr')->addSelect('pr')->leftJoin('p.user', 'u')->addSelect('u')
            ->orderBy('p.createdAt', 'DESC')->addOrderBy('p.id', 'DESC');
        if (\in_array($status, [CustomerPhoto::PENDING, CustomerPhoto::APPROVED, CustomerPhoto::REJECTED], true)) {
            $qb->where('p.status = :s')->setParameter('s', $status);
        }

        return $qb;
    }

    public function countPending(): int
    {
        return $this->count(['status' => CustomerPhoto::PENDING]);
    }

    /** @return CustomerPhoto[] */
    public function forUser(User $user): array
    {
        return $this->findBy(['user' => $user], ['createdAt' => 'DESC']);
    }
}
