<?php

namespace App\Repository;

use App\Entity\Poll;
use App\Entity\PollVote;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Poll> */
class PollRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Poll::class);
    }

    /** Vote à mettre en avant : celui en cours, sinon le dernier terminé depuis moins de 45 jours (résultat) */
    public function featured(\DateTimeImmutable $now): ?Poll
    {
        $open = $this->createQueryBuilder('p')->where('p.startsAt <= :now')->andWhere('p.endsAt > :now')->setParameter('now', $now)
            ->orderBy('p.endsAt', 'ASC')->setMaxResults(1)->getQuery()->getOneOrNullResult();

        return $open ?? $this->createQueryBuilder('p')->where('p.endsAt <= :now')->andWhere('p.endsAt > :since')
            ->setParameter('now', $now)->setParameter('since', $now->modify('-45 days'))
            ->orderBy('p.endsAt', 'DESC')->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }

    /** @return Poll[] votes terminés, les plus récents d'abord */
    public function closed(\DateTimeImmutable $now, int $limit = 12): array
    {
        return $this->createQueryBuilder('p')->where('p.endsAt <= :now')->setParameter('now', $now)
            ->orderBy('p.endsAt', 'DESC')->setMaxResults($limit)->getQuery()->getResult();
    }

    /** @return Poll[] back-office : tous, les plus récents d'abord */
    public function latest(): array
    {
        return $this->findBy([], ['startsAt' => 'DESC', 'id' => 'DESC'], 50);
    }

    public function voteOf(Poll $poll, string $voterKey): ?PollVote
    {
        return $this->getEntityManager()->getRepository(PollVote::class)->findOneBy(['poll' => $poll, 'voterKey' => $voterKey]);
    }

    public function votesFromIp(Poll $poll, string $ipHash): int
    {
        return $this->getEntityManager()->getRepository(PollVote::class)->count(['poll' => $poll, 'ipHash' => $ipHash]);
    }

    /** @return PollVote[] votants qui ont demandé à être prévenus */
    public function subscribers(Poll $poll): array
    {
        return $this->getEntityManager()->createQueryBuilder()->select('v')->from(PollVote::class, 'v')
            ->where('v.poll = :p')->andWhere('v.email IS NOT NULL')->setParameter('p', $poll)->getQuery()->getResult();
    }
}
