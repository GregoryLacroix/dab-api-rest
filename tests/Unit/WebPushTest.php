<?php

namespace App\Tests\Unit;

use App\Entity\PushSubscription;
use App\Entity\User;
use App\Service\Push\PushSender;
use App\Service\Push\WebPushCrypto as C;
use PHPUnit\Framework\TestCase;

// Notifications du back-office : chiffrement (vecteur officiel de la RFC 8291), signature VAPID, adresses acceptées, sujets
final class WebPushTest extends TestCase
{
    public function testEncryptionMatchesRfc8291Example(): void
    {
        $body = C::encrypt('When I grow up, I want to be a watermelon',
            C::unb64('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'),
            C::unb64('BTBZMqHH6r4Tts7J_aSIgg'),
            [C::unb64('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8'), C::unb64('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw')],
            C::unb64('DGv6ra1nlYgDCS1FRnbzlw'));

        self::assertSame('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN', C::b64($body));
    }

    public function testVapidTokenIsSignedForThePushService(): void
    {
        [$public, $private] = C::createKeys();
        $header = C::vapidHeader('https://fcm.googleapis.com/fcm/send/abc', 'mailto:contact@example.test', $public, $private, 1_000_000);
        self::assertSame(1, preg_match('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $header, $m));
        self::assertSame(C::b64($public), $m[4]);
        $claims = json_decode(C::unb64($m[2]), true);
        self::assertSame('https://fcm.googleapis.com', $claims['aud']);
        self::assertSame(1_000_000 + 43200, $claims['exp']);

        $raw = C::unb64($m[3]);
        self::assertSame(64, \strlen($raw));
        $int = static function (string $i): string { $i = ltrim($i, "\0"); if (\ord($i[0]) & 0x80) { $i = "\0".$i; } return "\x02".\chr(\strlen($i)).$i; };
        $seq = $int(substr($raw, 0, 32)).$int(substr($raw, 32));
        self::assertSame(1, openssl_verify($m[1].'.'.$m[2], "\x30".\chr(\strlen($seq)).$seq, C::publicKeyPem($public), OPENSSL_ALGO_SHA256));
    }

    public function testOnlyKnownPushServicesAreAccepted(): void
    {
        self::assertTrue(PushSender::isAllowedEndpoint('https://fcm.googleapis.com/fcm/send/x'));
        self::assertTrue(PushSender::isAllowedEndpoint('https://web.push.apple.com/QK1'));
        self::assertTrue(PushSender::isAllowedEndpoint('https://updates.push.services.mozilla.com/wpush/v2/x'));
        self::assertTrue(PushSender::isAllowedEndpoint('https://wns2-par02p.notify.windows.com/w/?token=x'));
        self::assertFalse(PushSender::isAllowedEndpoint('http://fcm.googleapis.com/fcm/send/x'));
        self::assertFalse(PushSender::isAllowedEndpoint('https://evil.example/fcm.googleapis.com'));
        self::assertFalse(PushSender::isAllowedEndpoint('https://fcm.googleapis.com.evil.example/x'));
        self::assertFalse(PushSender::isAllowedEndpoint('https://127.0.0.1/x'));
    }

    public function testTopicsKeepOnlyKnownOnes(): void
    {
        $sub = new PushSubscription(new User(), 'https://fcm.googleapis.com/fcm/send/x');
        self::assertTrue($sub->wants('orders'));
        $sub->setTopics(['messages', 'hack', 'orders']);
        self::assertSame(['orders', 'messages'], $sub->getTopics());
        self::assertFalse($sub->wants('reviews'));
    }
}
