<?php

namespace App\Tests\Unit;

use App\Service\Totp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Double authentification : codes à 6 chiffres compatibles avec les applications (RFC 6238).
final class TotpTest extends TestCase
{
    // Secret des vecteurs de test officiels de la RFC 6238 (« 12345678901234567890 » en ASCII), écrit en base 32
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    /** Vecteurs SHA-1 de la RFC 6238, annexe B (les 6 derniers des 8 chiffres). */
    public static function rfcVectors(): iterable
    {
        yield [59, '287082'];
        yield [1111111109, '081804'];
        yield [1111111111, '050471'];
        yield [1234567890, '005924'];
        yield [2000000000, '279037'];
        yield [20000000000, '353130'];
    }

    #[DataProvider('rfcVectors')]
    public function testMatchesRfcVectors(int $time, string $expected): void
    {
        self::assertSame($expected, (new Totp())->codeAt(self::RFC_SECRET, intdiv($time, Totp::PERIOD)));
    }

    public function testAcceptsOnePeriodOfClockDrift(): void
    {
        $totp = new Totp();
        $now = 1_700_000_000;
        $step = intdiv($now, Totp::PERIOD);

        self::assertSame($step, $totp->verify(self::RFC_SECRET, $totp->codeAt(self::RFC_SECRET, $step), null, $now));
        self::assertSame($step - 1, $totp->verify(self::RFC_SECRET, $totp->codeAt(self::RFC_SECRET, $step - 1), null, $now));
        self::assertSame($step + 1, $totp->verify(self::RFC_SECRET, $totp->codeAt(self::RFC_SECRET, $step + 1), null, $now));
        self::assertNull($totp->verify(self::RFC_SECRET, $totp->codeAt(self::RFC_SECRET, $step - 2), null, $now));
    }

    public function testRefusesACodeAlreadyUsed(): void
    {
        $totp = new Totp();
        $now = 1_700_000_000;
        $step = intdiv($now, Totp::PERIOD);
        $code = $totp->codeAt(self::RFC_SECRET, $step);

        self::assertNull($totp->verify(self::RFC_SECRET, $code, $step, $now), 'un code ne doit pas servir deux fois');
    }

    public function testRefusesMalformedCodes(): void
    {
        $totp = new Totp();
        foreach (['', '12345', '1234567', 'abcdef', '12 345'] as $code) {
            self::assertNull($totp->verify(self::RFC_SECRET, $code), $code);
        }
    }

    public function testNewSecretWorksWithItsOwnCodes(): void
    {
        $secret = Totp::newSecret();
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);

        $totp = new Totp();
        $now = time();
        self::assertNotNull($totp->verify($secret, $totp->codeAt($secret, intdiv($now, Totp::PERIOD)), null, $now));
    }

    public function testOtpauthUrlForAuthenticatorApps(): void
    {
        $url = Totp::otpauthUrl('Les galets d’Ambre', 'marie@example.test', self::RFC_SECRET);

        self::assertStringStartsWith('otpauth://totp/', $url);
        self::assertStringContainsString('secret='.self::RFC_SECRET, $url);
        self::assertStringContainsString('digits=6', $url);
        self::assertStringContainsString('period=30', $url);
    }
}
