<?php

namespace App\Repository;

use App\Entity\MarketEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MarketEvent> */
class MarketEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MarketEvent::class);
    }

    /**
     * Événements à venir ou en cours (dernier jour >= aujourd'hui, heure de Paris), du plus proche au plus lointain.
     *
     * @return MarketEvent[]
     */
    public function upcoming(bool $publishedOnly = true, ?int $limit = null): array
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Paris'));
        $qb = $this->createQueryBuilder('e')
            ->where('(e.endsOn IS NULL AND e.startsOn >= :today) OR e.endsOn >= :today')
            ->setParameter('today', $today, Types::DATE_IMMUTABLE)
            ->orderBy('e.startsOn', 'ASC')->addOrderBy('e.id', 'ASC');
        if ($publishedOnly) {
            $qb->andWhere('e.published = true');
        }
        if ($limit !== null) {
            $qb->setMaxResults($limit);
        }

        return $qb->getQuery()->getResult();
    }

    /** @return MarketEvent[] événements terminés, du plus récent au plus ancien (back-office) */
    public function past(int $limit = 100): array
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Paris'));

        return $this->createQueryBuilder('e')
            ->where('(e.endsOn IS NULL AND e.startsOn < :today) OR e.endsOn < :today')
            ->setParameter('today', $today, Types::DATE_IMMUTABLE)
            ->orderBy('e.startsOn', 'DESC')->setMaxResults($limit)->getQuery()->getResult();
    }
}
