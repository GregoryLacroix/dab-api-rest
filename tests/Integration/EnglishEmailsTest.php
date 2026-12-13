<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\User;
use App\Service\AppMailer;
use App\Service\InvoiceService;
use App\Service\Totp;
use App\Service\TwoFactorService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email;

// Clients de la version anglaise du site : e-mails en anglais, facture bilingue. Les autres restent en français.
final class EnglishEmailsTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    public function testOrderConfirmationInEnglish(): void
    {
        $order = $this->order('en');
        $this->mailer()->sendOrderConfirmation($order);

        $email = $this->lastEmail();
        self::assertSame('Your order '.$order->getReference(), $email->getSubject());
        $text = (string) $email->getTextBody();
        self::assertStringContainsString('Thank you for your order', $text);
        self::assertStringContainsString('1 × Calm sea pebble', $text); // nom anglais du produit
        self::assertStringContainsString('€25.00', $text);
    }

    public function testFrenchOrderStaysInFrench(): void
    {
        $order = $this->order('fr');
        $this->mailer()->sendOrderConfirmation($order);

        $email = $this->lastEmail();
        self::assertSame('Votre commande '.$order->getReference(), $email->getSubject());
        self::assertStringContainsString('1 × Galet mer calme', (string) $email->getTextBody());
        self::assertStringContainsString('25,00 €', (string) $email->getTextBody());
    }

    public function testShippedAndRefundInEnglish(): void
    {
        $order = $this->order('en');
        $order->setStatus(OrderStatus::Shipped);

        $this->mailer()->sendShipped($order);
        self::assertSame('Your order '.$order->getReference().' has shipped', $this->lastEmail()->getSubject());

        $this->mailer()->sendRefund($order);
        self::assertSame('Refund of your order '.$order->getReference(), $this->lastEmail()->getSubject());
    }

    public function testInvoiceForEnglishCustomer(): void
    {
        $order = $this->order('en');
        $invoices = static::getContainer()->get(InvoiceService::class);

        $pdf = $invoices->render($order);

        self::assertStringStartsWith('%PDF', $pdf);
        self::assertMatchesRegularExpression('/^invoice-FA-\d{4}-0001\.pdf$/', $invoices->fileName($order));
    }

    public function testSecurityAlertFollowsTheSiteLanguage(): void
    {
        $user = (new User())->setEmail('mary@example.test')->setName('Mary')->setRoles([])->setVerified(true)->setPassword('hash');
        $this->em->persist($user);
        $this->em->flush();

        // Le visiteur navigue sur la version anglaise : le React envoie Accept-Language: en
        $request = Request::create('/api/account/2fa/confirm');
        $request->headers->set('Accept-Language', 'en');
        static::getContainer()->get('request_stack')->push($request);

        $twoFactor = static::getContainer()->get(TwoFactorService::class);
        $secret = $twoFactor->beginSetup($user)['secret'];
        $twoFactor->confirmSetup($user, (new Totp())->codeAt($secret, intdiv(time(), Totp::PERIOD)));

        self::assertSame('Two-factor authentication turned on', $this->lastEmail()->getSubject());
        self::assertStringContainsString('/en/forgot-password', (string) $this->lastEmail()->getTextBody());
    }

    // -----------------------------------------------------------------------------------------------------------------

    private function order(string $locale): Order
    {
        $order = (new Order())->setCustomer('Mary Smith', 'mary@example.test')->setTotalCents(2500)
            ->setItems([['productId' => 1, 'name' => 'Galet mer calme', 'nameEn' => 'Calm sea pebble', 'price' => 25, 'qty' => 1]])
            ->setReminderConsent(false, $locale)
            ->setStatus(OrderStatus::Paid)->setPaidAt(new \DateTimeImmutable());
        $this->em->persist($order);
        $this->em->flush();

        return $order;
    }

    private function mailer(): AppMailer
    {
        return static::getContainer()->get(AppMailer::class);
    }

    private function lastEmail(): Email
    {
        $events = self::getMailerEvents();
        self::assertNotEmpty($events, 'aucun e-mail envoyé');
        $message = end($events)->getMessage();
        \assert($message instanceof Email);

        return $message;
    }
}
