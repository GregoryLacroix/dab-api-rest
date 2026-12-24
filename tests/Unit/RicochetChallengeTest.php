<?php

namespace App\Tests\Unit;

use App\Entity\RicochetScore;
use App\Service\RicochetChallengeService;
use PHPUnit\Framework\TestCase;

// Défi ricochets : calcul d'un lancer, mois de jeu (heure de Paris), nom affiché au classement
final class RicochetChallengeTest extends TestCase
{
    public function testSkipsRewardPrecisionUpToTwenty(): void
    {
        self::assertSame(20, RicochetChallengeService::skipsFor(0.8, 1.0), 'lâcher parfait et meilleure chance');
        self::assertSame(19, RicochetChallengeService::skipsFor(0.8, 0.5), 'lâcher parfait, chance moyenne');
        self::assertSame(18, RicochetChallengeService::skipsFor(0.788, 0.5), 'à 0,012 du trait : bonus de 2');
        self::assertSame(17, RicochetChallengeService::skipsFor(0.825, 0.5), 'à 0,025 : bonus de 1');
        self::assertSame(15, RicochetChallengeService::skipsFor(0.75, 0.5), 'à 0,05 : plus de bonus');
        self::assertSame(9, RicochetChallengeService::skipsFor(0.6, 0.5));
        self::assertSame(0, RicochetChallengeService::skipsFor(0.99, 1.0), 'trop fort : plouf');
        self::assertSame(0, RicochetChallengeService::skipsFor(-0.1, 1.0));
        self::assertLessThanOrEqual(1, RicochetChallengeService::skipsFor(0.05, 0.5), 'un lancer mou ne ricoche presque pas');
        for ($i = 0; $i <= 100; ++$i) {
            self::assertLessThanOrEqual(RicochetChallengeService::MAX_SKIPS, RicochetChallengeService::skipsFor($i / 100, 1.0));
        }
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
