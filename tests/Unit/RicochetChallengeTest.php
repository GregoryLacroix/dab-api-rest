<?php

namespace App\Tests\Unit;

use App\Entity\RicochetScore;
use App\Service\RicochetChallengeService;
use PHPUnit\Framework\TestCase;

// Défi ricochets : calcul d'un lancer, mois de jeu (heure de Paris), nom affiché au classement
final class RicochetChallengeTest extends TestCase
{
    public function testSkipsPeakAroundIdealPowerAndSinkWhenTooStrong(): void
    {
        self::assertSame(11, RicochetChallengeService::skipsFor(0.8, 0.5));
        self::assertSame(12, RicochetChallengeService::skipsFor(0.8, 1.0), 'la chance ajoute au plus 1');
        self::assertSame(0, RicochetChallengeService::skipsFor(0.99, 1.0), 'trop fort : plouf');
        self::assertSame(0, RicochetChallengeService::skipsFor(-0.1, 1.0));
        self::assertLessThan(RicochetChallengeService::skipsFor(0.8, 0.5), RicochetChallengeService::skipsFor(0.4, 0.5));
        self::assertLessThanOrEqual(1, RicochetChallengeService::skipsFor(0.05, 0.5), 'un lancer mou ne ricoche presque pas');
    }

    public function testMonthFollowsParisTime(): void
    {
        $utc = new \DateTimeZone('UTC');
        self::assertSame('2027-01', RicochetChallengeService::monthKey(new \DateTimeImmutable('2026-12-31 23:30:00', $utc)));
        self::assertSame('2026-12', RicochetChallengeService::previousMonth(new \DateTimeImmutable('2026-12-31 23:30:00', $utc)));
        self::assertSame('2027-02', RicochetChallengeService::previousMonth(new \DateTimeImmutable('2027-03-31 10:00:00', $utc)), 'pas de saut de février');
        self::assertSame('2027-01-01T00:00:00+01:00', RicochetChallengeService::monthEnds(new \DateTimeImmutable('2026-12-24 16:00:00+01:00'))->format(\DATE_ATOM));
    }

    public function testDisplayNameHidesTheSurname(): void
    {
        self::assertSame('Julie M.', RicochetChallengeService::displayName('julie martin'));
        self::assertSame('Élodie D.', RicochetChallengeService::displayName('ÉLODIE de la Fontaine Dupré'));
        self::assertSame('Paul', RicochetChallengeService::displayName('  Paul '));
        self::assertSame('Anonyme', RicochetChallengeService::displayName(''));
    }
}
