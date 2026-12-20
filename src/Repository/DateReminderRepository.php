<?php

namespace App\Repository;

use App\Entity\DateReminder;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<DateReminder> */
class DateReminderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DateReminder::class);
    }

    /** @return DateReminder[] dans l'ordre du calendrier */
    public function forUser(User $user): array
    {
        return $this->findBy(['user' => $user], ['month' => 'ASC', 'day' => 'ASC', 'id' => 'ASC']);
    }

    public function countForUser(User $user): int
    {
        return $this->count(['user' => $user]);
    }

    /** @return array{total: int, users: int} */
    public function stats(): array
    {
        $row = $this->createQueryBuilder('r')->select('COUNT(r.id) AS total, COUNT(DISTINCT IDENTITY(r.user)) AS users')->getQuery()->getSingleResult();

        return ['total' => (int) $row['total'], 'users' => (int) $row['users']];
    }
}
