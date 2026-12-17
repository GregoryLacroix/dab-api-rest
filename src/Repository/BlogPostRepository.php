<?php

namespace App\Repository;

use App\Entity\BlogPost;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BlogPost> */
class BlogPostRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BlogPost::class);
    }

    /** Articles visibles (publiés, date atteinte), du plus récent au plus ancien. */
    public function visible(): QueryBuilder
    {
        return $this->createQueryBuilder('p')
            ->where('p.published = true')->andWhere('p.publishedAt <= :now')
            ->setParameter('now', new \DateTimeImmutable('now', new \DateTimeZone('UTC')), Types::DATETIME_IMMUTABLE)
            ->orderBy('p.publishedAt', 'DESC')->addOrderBy('p.id', 'DESC');
    }

    /** @return BlogPost[] tous les articles (back-office) : brouillons d'abord, puis du plus récent au plus ancien */
    public function forAdmin(): array
    {
        return $this->createQueryBuilder('p')
            ->addSelect('CASE WHEN p.published = true THEN 1 ELSE 0 END AS HIDDEN pub')
            ->orderBy('pub', 'ASC')->addOrderBy('p.publishedAt', 'DESC')->addOrderBy('p.id', 'DESC')
            ->getQuery()->getResult();
    }
}
