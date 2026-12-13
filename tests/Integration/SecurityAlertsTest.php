<?php

namespace App\Tests\Integration;

use App\Entity\User;
use App\Service\OAuthService;
use App\Service\PasswordResetService;
use App\Service\Totp;
use App\Service\TwoFactorService;
use App\Service\VerificationResult;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\Email;

// Alertes de sécurité : le titulaire d'un compte est prévenu par e-mail de chaque changement sensible.
final class SecurityAlertsTest extends KernelTestCase
{
    use DatabaseHelpers;

    private User $user;
    private string $secret = '';

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
        $this->user = (new User())->setEmail('marie@example.test')->setName('Marie Durand')->setRoles([])->setVerified(true)->setPassword('hash');
        $this->em->persist($this->user);
        $this->em->flush();
    }

    public function testPasswordResetSendsAnAlert(): void
    {
        $token = str_repeat('ab', 32);
        $this->user->setResetHash(hash('sha256', $token))->setResetExpiresAt(new \DateTimeImmutable('+1 hour'));
        $this->em->flush();

        self::assertSame(VerificationResult::Ok, $this->service(PasswordResetService::class)->reset($token, 'un-nouveau-mot-de-passe'));

        self::assertEmailCount(1);
        $email = $this->lastEmail();
        self::assertSame('Votre mot de passe a été modifié', $email->getSubject());
        self::assertSame('marie@example.test', $email->getTo()[0]->getAddress());
        self::assertStringContainsString('/mot-de-passe-oublie', (string) $email->getTextBody());
    }

    public function testEnablingTwoFactorSendsAnAlert(): void
    {
        $this->enableTwoFactor();

        self::assertEmailCount(1);
        self::assertSame('Double authentification activée', $this->lastEmail()->getSubject());
    }

    public function testDisablingTwoFactorSendsAnAlert(): void
    {
        $this->enableTwoFactor();
        $this->service(TwoFactorService::class)->disable($this->user);

        self::assertEmailCount(2);
        self::assertSame('Double authentification désactivée', $this->lastEmail()->getSubject());
    }

    public function testNewRecoveryCodesSendAnAlert(): void
    {
        $this->enableTwoFactor();
        $this->service(TwoFactorService::class)->regenerateRecoveryCodes($this->user);

        self::assertEmailCount(2);
        self::assertSame('Nouveaux codes de secours', $this->lastEmail()->getSubject());
    }

    public function testUsingARecoveryCodeSendsAnAlertWithTheCodesLeft(): void
    {
        $codes = $this->enableTwoFactor();

        self::assertTrue($this->service(TwoFactorService::class)->verifyLogin($this->user, $codes[0]));

        self::assertEmailCount(2);
        $email = $this->lastEmail();
        self::assertSame('Un code de secours a été utilisé', $email->getSubject());
        self::assertStringContainsString('Il vous reste '.(\count($codes) - 1).' codes de secours.', (string) $email->getTextBody());
    }

    public function testAnAppCodeAtLoginSendsNoAlert(): void
    {
        $this->enableTwoFactor();
        // Code de la période suivante (celui de la période en cours a déjà servi à l'activation)
        $code = (new Totp())->codeAt($this->secret, intdiv(time(), Totp::PERIOD) + 1);

        self::assertTrue($this->service(TwoFactorService::class)->verifyLogin($this->user, $code));
        self::assertEmailCount(1); // seulement l'activation : une connexion normale ne déclenche pas d'alerte
    }

    public function testLinkingGoogleToAnExistingAccountSendsAnAlert(): void
    {
        $this->service(OAuthService::class)->resolveUser('google', ['subject' => 'g-123', 'email' => 'marie@example.test', 'emailVerified' => true, 'name' => 'Marie']);

        self::assertEmailCount(1);
        $email = $this->lastEmail();
        self::assertSame('Nouvelle façon de vous connecter', $email->getSubject());
        self::assertStringContainsString('avec Google', (string) $email->getTextBody());
    }

    public function testNewAccountCreatedWithGoogleSendsNoAlert(): void
    {
        $this->service(OAuthService::class)->resolveUser('google', ['subject' => 'g-456', 'email' => 'paul@example.test', 'emailVerified' => true, 'name' => 'Paul']);

        self::assertEmailCount(0);
    }

    // -----------------------------------------------------------------------------------------------------------------

    /** @return string[] codes de secours */
    private function enableTwoFactor(): array
    {
        $twoFactor = $this->service(TwoFactorService::class);
        $this->secret = $twoFactor->beginSetup($this->user)['secret'];

        return $twoFactor->confirmSetup($this->user, (new Totp())->codeAt($this->secret, intdiv(time(), Totp::PERIOD)));
    }

    /** @template T of object @param class-string<T> $class @return T */
    private function service(string $class): object
    {
        return static::getContainer()->get($class);
    }

    private function lastEmail(): Email
    {
        $events = self::getMailerEvents();
        $message = end($events)->getMessage();
        \assert($message instanceof Email);

        return $message;
    }
}
