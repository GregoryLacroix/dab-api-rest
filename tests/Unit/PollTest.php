<?php

namespace App\Tests\Unit;

use App\Entity\Poll;
use App\Entity\PollOption;
use PHPUnit\Framework\TestCase;

// Vote du prochain motif : état selon les dates, voix des esquisses
final class PollTest extends TestCase
{
    private static function poll(string $start, string $end): Poll
    {
        return (new Poll())->edit('Quel sera le galet de février ?', null, null, null, new \DateTimeImmutable($start), new \DateTimeImmutable($end));
    }

    public function testStateFollowsDates(): void
    {
        $now = new \DateTimeImmutable('2027-01-15 12:00');
        self::assertSame('upcoming', self::poll('2027-01-20', '2027-01-30')->state($now));
        self::assertSame('open', self::poll('2027-01-10', '2027-01-30')->state($now));
        self::assertSame('closed', self::poll('2027-01-01', '2027-01-15 12:00')->state($now), 'fin atteinte : terminé');
    }

    public function testOptionsAndVotes(): void
    {
        $poll = self::poll('2027-01-01', '2027-01-30');
        $a = (new PollOption($poll))->edit('Renard d’hiver', '', 'https://example.test/a.jpg', 0);
        $poll->addOption($a);
        $a->addVote();
        $a->addVote();
        self::assertSame(2, $a->getVotes());
        self::assertNull($a->getLabelEn(), 'libellé anglais vide : null');
        self::assertCount(1, $poll->getOptions());
        $poll->removeOption($a);
        self::assertCount(0, $poll->getOptions());
    }
}
