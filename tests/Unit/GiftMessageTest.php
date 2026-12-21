<?php

namespace App\Tests\Unit;

use App\Entity\GiftMessage;
use App\Entity\Order;
use PHPUnit\Framework\TestCase;

// Galet message : ouvertures comptées après l'expédition seulement, contenu jamais montré au back-office
final class GiftMessageTest extends TestCase
{
    private static function message(): GiftMessage
    {
        $order = (new Order())->setCustomer('Marie Durand', 'marie@example.test');

        return (new GiftMessage($order))->write('Marie', '  Léo ', "  Joyeux anniversaire !\n");
    }

    public function testWriteTrimsAndEmptiesBecomeNull(): void
    {
        $m = self::message();
        self::assertSame('Léo', $m->getToName());
        self::assertSame('Joyeux anniversaire !', $m->getText());
        $m->write('Marie', '   ', '');
        self::assertNull($m->getToName());
        self::assertNull($m->getText());
        self::assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $m->getToken());
    }

    public function testOpensBeforeShippingAreTests(): void
    {
        $m = self::message();
        $m->markOpened();
        self::assertNull($m->getOpenedAt(), 'avant l’expédition : un essai, pas une ouverture');
        self::assertSame(0, $m->getOpenCount());

        $m->getOrder()->setShippedAt(new \DateTimeImmutable('-1 day'));
        $m->markOpened();
        $first = $m->getOpenedAt();
        $m->markOpened();
        self::assertNotNull($first);
        self::assertSame($first, $m->getOpenedAt(), 'la date de première ouverture ne bouge plus');
        self::assertSame(2, $m->getOpenCount());
    }

    public function testAudioIsClearedWithItsDetails(): void
    {
        $m = self::message()->setAudio('abc.webm', 'audio/webm', 42);
        self::assertTrue($m->hasAudio());
        self::assertSame(['seconds' => 42, 'mime' => 'audio/webm'], $m->toPublicArray()['audio']);
        $m->setAudio(null, 'audio/webm', 42);
        self::assertFalse($m->hasAudio());
        self::assertNull($m->getAudioMime());
        self::assertNull($m->toPublicArray()['audio']);
    }

    public function testAdminNeverSeesTheText(): void
    {
        $a = self::message()->toAdminArray();
        self::assertTrue($a['hasText']);
        self::assertArrayNotHasKey('text', $a);
        self::assertStringNotContainsString('anniversaire', (string) json_encode($a));
    }

    public function testThanksAreLimited(): void
    {
        $m = self::message();
        self::assertTrue($m->toPublicArray()['canThank']);
        $m->addThanks();
        $m->addThanks();
        $m->addThanks();
        self::assertFalse($m->toPublicArray()['canThank']);
    }
}
