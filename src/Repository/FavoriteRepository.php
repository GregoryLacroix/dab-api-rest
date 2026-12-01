<?php

namespace App\Repository;

use App\Entity\Favorite;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Favorite> */
class FavoriteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Favorite::class);
    }

    /** @return int[] identifiants des produits, du plus récent au plus ancien */
    public function productIds(User $user): array
    {
        $rows = $this->createQueryBuilder('f')->select('f.productId')->where('f.userId = :u')->setParameter('u', $user->getId())
            ->orderBy('f.createdAt', 'DESC')->addOrderBy('f.id', 'DESC')->getQuery()->getScalarResult();

        return array_map(static fn (array $r) => (int) $r['productId'], $rows);
    }

    public function add(User $user, int $productId): void
    {
        if ($this->findOneBy(['userId' => $user->getId(), 'productId' => $productId]) === null) {
            $this->getEntityManager()->persist(new Favorite($user->getId(), $productId));
            try {
                $this->getEntityManager()->flush();
            } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
                // deux requêtes simultanées : le favori existe déjà, c'est le résultat voulu
            }
        }
    }

    public function remove(User $user, int $productId): void
    {
        $this->createQueryBuilder('f')->delete()->where('f.userId = :u')->andWhere('f.productId = :p')
            ->setParameter('u', $user->getId())->setParameter('p', $productId)->getQuery()->execute();
    }

    public function deleteForUser(User $user): void
    {
        $this->createQueryBuilder('f')->delete()->where('f.userId = :u')->setParameter('u', $user->getId())->getQuery()->execute();
    }
}
