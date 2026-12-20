<?php

namespace App\Tests\Unit;

use App\Service\DateReminderService;
use PHPUnit\Framework\TestCase;

// Rappel des dates : calcul de la prochaine occurrence annuelle (sans base de données)
final class DateReminderServiceTest extends TestCase
{
    private static function next(int $day, int $month, string $today): string
    {
        return DateReminderService::nextOccurrence($day, $month, new \DateTimeImmutable($today))->format('Y-m-d');
    }

    public function testLaterThisYear(): void
    {
        self::assertSame('2026-12-25', self::next(25, 12, '2026-12-19'));
    }

    public function testTodayCountsAsNextOccurrence(): void
    {
        self::assertSame('2026-12-19', self::next(19, 12, '2026-12-19 15:30'));
    }

    public function testPassedDateMovesToNextYear(): void
    {
        self::assertSame('2027-03-12', self::next(12, 3, '2026-12-19'));
        self::assertSame('2027-12-18', self::next(18, 12, '2026-12-19'));
    }

    public function testFebruary29OnNonLeapYears(): void
    {
        self::assertSame('2027-02-28', self::next(29, 2, '2026-12-19'));
        self::assertSame('2028-02-29', self::next(29, 2, '2028-01-10'));
    }
}
