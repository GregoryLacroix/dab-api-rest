<?php

namespace App\Tests\Integration;

use App\Entity\User;
use App\Service\DateReminderService;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Rappel des dates : l'e-mail part dans la fenêtre « N jours avant », une seule fois par an ; dates impossibles refusées
final class DateReminderTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    public function testReminderIsSentOncePerYear(): void
    {
        static::getContainer()->get(SiteContent::class)->update(['features' => ['reminders' => true]]);
        $service = static::getContainer()->get(DateReminderService::class);
        $user = (new User())->setEmail('marie@example.test')->setName('Marie Durand')->setVerified(true)->setPassword('hash');
        $this->em->persist($user);
        $this->em->flush();
        $service->create($user, ['label' => 'Anniversaire de Julie', 'day' => 12, 'month' => 3, 'daysBefore' => 14], 'fr');

        self::assertSame(0, $service->run(new \DateTimeImmutable('2027-02-20'), false)['sent'], 'trop tôt (20 jours avant)');
        self::assertSame(1, $service->run(new \DateTimeImmutable('2027-02-27'), false)['sent'], '13 jours avant : envoyé');
        self::assertEmailCount(1);
        self::assertSame(0, $service->run(new \DateTimeImmutable('2027-03-01'), false)['sent'], 'déjà envoyé cette année');
        self::assertSame(1, $service->run(new \DateTimeImmutable('2028-03-01'), false)['sent'], 'l’année suivante : à nouveau');
    }

    public function testImpossibleDateIsRefused(): void
    {
        $service = static::getContainer()->get(DateReminderService::class);
        $user = (new User())->setEmail('marie@example.test')->setName('Marie')->setVerified(true)->setPassword('hash');
        $this->em->persist($user);
        $this->em->flush();
        $this->expectException(ValidationFailedException::class);
        $service->create($user, ['label' => 'Test', 'day' => 31, 'month' => 4, 'daysBefore' => 7], 'fr');
    }

    public function testNothingIsSentWhenDisabled(): void
    {
        self::assertSame(0, static::getContainer()->get(DateReminderService::class)->run(new \DateTimeImmutable(), false)['sent']);
    }
}
