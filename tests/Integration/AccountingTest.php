<?php

namespace App\Tests\Integration;

use App\Entity\GiftCard;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\User;
use App\Service\ApiTokenService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

// Récapitulatif comptable : encaissements par mois (heure de Paris), remboursements déduits à leur date, cartes cadeaux, export CSV
final class AccountingTest extends WebTestCase
{
    use DatabaseHelpers;

    private KernelBrowser $client;
    private array $auth;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
        $admin = (new User())->setEmail('atelier@example.test')->setName('Ambre')->setRoles(['ROLE_ADMIN'])->setVerified(true)->setPassword('hash');
        $this->em->persist($admin);
        $utc = new \DateTimeZone('UTC');
        // payée le 31 mars à 23 h 30 heure de Paris (= 21 h 30 UTC) : compte en mars, pas en avril
        $order = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setTotalCents(5000)
            ->setItems([['productId' => 1, 'name' => 'Galet renard', 'price' => 45, 'qty' => 1]])->setShippingCents(500)
            ->setStripeSessionId('cs_acc')->setPaymentIntentId('pi_acc')->setPaidAt(new \DateTimeImmutable('2026-03-31 21:30:00', $utc))->setStatus(OrderStatus::Paid);
        $order->addRefund(['amountCents' => 1500, 'at' => '2026-04-10T10:00:00+00:00', 'items' => [], 'otherCents' => 1500, 'reason' => 'geste', 'restocked' => false, 'status' => 'done', 'source' => 'admin']);
        $this->em->persist($order);
        $card = (new GiftCard())->setCode('CADEAU-TEST')->setInitialCents(3000)->setBuyer('Paul', 'paul@example.test')
            ->setStatus(GiftCard::ACTIVE)->setPaidAt(new \DateTimeImmutable('2026-04-02 09:00:00', $utc));
        $this->em->persist($card);
        $this->em->flush();
        $this->auth = ['HTTP_AUTHORIZATION' => 'Bearer '.static::getContainer()->get(ApiTokenService::class)->issue($admin)['token']];
    }

    public function testYearSummary(): void
    {
        $this->client->request('GET', '/api/admin/accounting?year=2026', server: $this->auth);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertEquals(50, $data['months'][2]['sales'], 'mars : la commande');
        self::assertEquals(15, $data['months'][3]['sales'], 'avril : carte cadeau 30 € moins le remboursement de 15 €');
        self::assertEquals(15, $data['months'][3]['refunds']);
        self::assertEquals(50, $data['quarters'][0]['total']);
        self::assertEquals(65, $data['total']['total']);
        self::assertEquals(0, $data['total']['services']);
    }

    public function testCsvExportForAQuarter(): void
    {
        $this->client->request('GET', '/api/admin/accounting.csv?quarter=2026-T2', server: $this->auth);
        self::assertResponseIsSuccessful();
        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Carte cadeau vendue', $csv);
        self::assertStringContainsString('Avoir partiel', $csv);
        self::assertStringContainsString('"Total vente de marchandises";"";"";"";"";"";"";"";"";"";"";"15,00"', $csv);
        self::assertStringNotContainsString('"Facture"', $csv, 'la commande de mars n’est pas dans le 2e trimestre');

        $this->client->request('GET', '/api/admin/accounting.csv?quarter=2026-T5', server: $this->auth);
        self::assertResponseStatusCodeSame(400);
    }
}
