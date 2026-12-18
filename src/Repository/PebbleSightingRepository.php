<?php

namespace App\Repository;

use App\Entity\PebbleSighting;
use App\Entity\TravelPebble;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PebbleSighting> */
class PebbleSightingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PebbleSighting::class);
    }

    /**
     * Découvertes visibles, de la plus ancienne à la plus récente, rangées par galet.
     *
     * @param TravelPebble[] $pebbles
     * @return array<int, PebbleSighting[]> id du galet => découvertes
     */
    public function visibleFor(array $pebbles): array
    {
        $out = array_fill_keys(array_map(static fn (TravelPebble $p) => $p->getId(), $pebbles), []);
        if ($out === []) {
            return [];
        }
        $rows = $this->createQueryBuilder('s')->where('s.pebble IN (:p)')->andWhere('s.hidden = false')
            ->setParameter('p', $pebbles)->orderBy('s.createdAt', 'ASC')->addOrderBy('s.id', 'ASC')->getQuery()->getResult();
        foreach ($rows as $s) {
            $out[$s->getPebble()->getId()][] = $s;
        }

        return $out;
    }

    /** @return PebbleSighting[] back-office : photos à valider d'abord, puis les plus récentes */
    public function forAdmin(bool $pendingOnly): array
    {
        $qb = $this->createQueryBuilder('s')->innerJoin('s.pebble', 'p')->addSelect('p')->orderBy('s.createdAt', 'DESC')->setMaxResults(200);
        if ($pendingOnly) {
            $qb->where('s.photoStatus = :st')->setParameter('st', PebbleSighting::PHOTO_PENDING);
        }

        return $qb->getQuery()->getResult();
    }

    public function countPendingPhotos(): int
    {
        return $this->count(['photoStatus' => PebbleSighting::PHOTO_PENDING]);
    }
}
