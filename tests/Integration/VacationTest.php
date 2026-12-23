<?php

namespace App\Tests\Integration;

use App\Service\SiteContent;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Mode vacances : annonce avant la fermeture, fermeture (dates incluses, heure de Paris), réouverture automatique, pause du panier
final class VacationTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    public function testStatesFollowTheDates(): void
    {
        $content = static::getContainer()->get(SiteContent::class);
        $content->update(['features' => ['vacation' => true], 'vacation' => ['from' => '2026-08-01', 'to' => '2026-08-15', 'mode' => 'pause', 'announceDays' => 7, 'message' => '', 'messageEn' => '']]);
        $at = static fn (string $d) => new \DateTimeImmutable($d, new \DateTimeZone('Europe/Paris'));

        self::assertSame('off', $content->vacation($at('2026-07-24 12:00'))['state'], 'avant l’annonce');
        self::assertSame('upcoming', $content->vacation($at('2026-07-25 08:00'))['state'], '7 jours avant');
        $closed = $content->vacation($at('2026-08-15 23:30'));
        self::assertSame('closed', $closed['state'], 'dernier jour inclus');
        self::assertTrue($closed['pause']);
        self::assertSame('2026-08-16', $closed['reopens']);
        self::assertSame('off', $content->vacation($at('2026-08-16 00:05'))['state'], 'réouverture automatique');

        $content->update(['vacation' => ['from' => '2026-08-01', 'to' => '2026-08-15', 'mode' => 'delay', 'announceDays' => 7, 'message' => '', 'messageEn' => '']]);
        self::assertFalse($content->vacation($at('2026-08-05 10:00'))['pause'], 'mode « délai » : commandes possibles');

        $content->update(['features' => ['vacation' => false]]);
        self::assertSame('off', $content->vacation($at('2026-08-05 10:00'))['state'], 'option désactivée');
    }
}
