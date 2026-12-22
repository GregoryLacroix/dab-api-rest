<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\User;
use App\Service\ApiTokenService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

// Notes privées : sur une commande, sur un client (par e-mail), visibles dans le back-office, jamais côté client
final class PrivateNotesTest extends WebTestCase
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
        $this->em->flush();
        $this->auth = ['HTTP_AUTHORIZATION' => 'Bearer '.static::getContainer()->get(ApiTokenService::class)->issue($admin)['token'], 'CONTENT_TYPE' => 'application/json'];
    }

    public function testOrderAndCustomerNotes(): void
    {
        $order = (new Order())->setCustomer('Marie Durand', 'Marie@Example.test')->setTotalCents(2500)
            ->setItems([['productId' => 1, 'name' => 'Galet renard', 'price' => 25, 'qty' => 1]])
            ->setStripeSessionId('cs_note')->setPaymentIntentId('pi_note')->setPaidAt(new \DateTimeImmutable())->setStatus(OrderStatus::Paid);
        $this->em->persist($order);
        $this->em->flush();
        $ref = $order->getReference();

        $this->client->request('PUT', "/api/orders/$ref/note", server: $this->auth, content: json_encode(['note' => '  Emballer dans du papier bleu  ']));
        self::assertResponseIsSuccessful();
        $this->client->request('PUT', '/api/admin/customer-notes', server: $this->auth, content: json_encode(['email' => 'marie@example.test', 'note' => 'Préfère le bleu']));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/api/orders', server: $this->auth);
        $row = json_decode((string) $this->client->getResponse()->getContent(), true)['data'][0];
        self::assertSame('Emballer dans du papier bleu', $row['adminNote']);
        self::assertSame('Préfère le bleu', $row['customerNote'], 'retrouvée malgré les majuscules de l’e-mail de la commande');
        self::assertArrayNotHasKey('adminNote', $this->em->getRepository(Order::class)->find($order->getId())->toArray(), 'jamais dans la vue client');

        $this->client->request('PUT', '/api/admin/customer-notes', server: $this->auth, content: json_encode(['email' => 'marie@example.test', 'note' => '']));
        $this->client->request('GET', "/api/orders/$ref", server: $this->auth);
        self::assertNull(json_decode((string) $this->client->getResponse()->getContent(), true)['customerNote'], 'note vidée = supprimée');
    }

    public function testValidation(): void
    {
        $this->client->request('PUT', '/api/admin/customer-notes', server: $this->auth, content: json_encode(['email' => 'pas-un-email', 'note' => 'x']));
        self::assertResponseStatusCodeSame(422);
    }
}
