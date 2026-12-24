<?php

namespace App\Tests\Unit;

use App\Service\HiddenPebbleService;
use PHPUnit\Framework\TestCase;

// Galet caché : semaine de jeu, tirage stable, page imposée, position dans la zone, indice
final class HiddenPebbleTest extends TestCase
{
    public function testWeekFollowsParisTime(): void
    {
        // Dimanche 23 h 30 UTC = lundi 0 h 30 à Paris (hiver) : nouvelle semaine
        $sunday = new \DateTimeImmutable('2026-12-27 23:30:00', new \DateTimeZone('UTC'));
        self::assertSame('2026-W53', HiddenPebbleService::weekKey($sunday));
        self::assertSame('2026-W52', HiddenPebbleService::weekKey(new \DateTimeImmutable('2026-12-27 22:30:00', new \DateTimeZone('UTC'))));
        self::assertSame('2026-12-28T00:00:00+01:00', HiddenPebbleService::weekEnds(new \DateTimeImmutable('2026-12-24 13:00:00+01:00'))->format(\DATE_ATOM));
    }

    public function testDrawIsStableForAWeekAndChangesNextWeek(): void
    {
        $pages = HiddenPebbleService::PAGES;
        $a = HiddenPebbleService::pick(HiddenPebbleService::seeds('s3cr3t', '2026-W52'), $pages, 20);
        self::assertSame($a, HiddenPebbleService::pick(HiddenPebbleService::seeds('s3cr3t', '2026-W52'), $pages, 20));
        $weeks = [];
        for ($w = 1; $w <= 30; ++$w) {
            $weeks[] = HiddenPebbleService::pick(HiddenPebbleService::seeds('s3cr3t', sprintf('2027-W%02d', $w)), $pages, 20)['page'];
        }
        self::assertGreaterThan(4, \count(array_unique($weeks)), 'la cachette varie d’une semaine à l’autre');
        self::assertNotSame(HiddenPebbleService::seeds('s3cr3t', '2026-W52'), HiddenPebbleService::seeds('autre', '2026-W52'), 'dépend du secret');
    }

    public function testPositionStaysInsideTheContentArea(): void
    {
        for ($w = 1; $w <= 52; ++$w) {
            $p = HiddenPebbleService::pick(HiddenPebbleService::seeds('x', "2027-W$w"), ['home', 'shop'], 0);
            self::assertGreaterThanOrEqual(6, $p['x']);
            self::assertLessThanOrEqual(90, $p['x']);
            self::assertGreaterThanOrEqual(14, $p['y']);
            self::assertLessThanOrEqual(86, $p['y']);
            self::assertNotSame('product', $p['page'], 'pas de fiche produit sans produit');
        }
    }

    public function testForcedPageWinsWhenItExists(): void
    {
        $seeds = HiddenPebbleService::seeds('x', '2026-W52');
        self::assertSame('faq', HiddenPebbleService::pick($seeds, ['home', 'faq'], 3, 'faq')['page']);
        self::assertNotSame('blog', HiddenPebbleService::pick($seeds, ['home', 'faq'], 3, 'blog')['page'], 'page désactivée : tirage normal');
        self::assertNotSame('product', HiddenPebbleService::pick($seeds, ['home', 'product'], 0, 'product')['page']);
    }

    public function testInitialSkipsTheWordGaletAndAccents(): void
    {
        self::assertSame('E', HiddenPebbleService::initial('Galet « Étoile de mer »'));
        self::assertSame('T', HiddenPebbleService::initial('Tortue en galets'));
        self::assertSame('R', HiddenPebbleService::initial('Galet renard'));
        self::assertSame('C', HiddenPebbleService::initial('Lot de 3 galets côtiers'));
    }
}
