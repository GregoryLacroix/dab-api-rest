<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\User;
use App\Service\ApiTokenService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

// Tableau de production : commandes payées à fabriquer, étape par défaut selon la personnalisation, déplacement
final class ProductionTest extends WebTestCase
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

    public function testBoardAndMove(): void
    {
        $custom = $this->order([['productId' => 1, 'name' => 'Galet prénom', 'price' => 20, 'qty' => 1, 'custom' => ['name' => 'Léa', 'color' => null]]], OrderStatus::Paid);
        $this->order([['productId' => 2, 'name' => 'Galet renard', 'price' => 25, 'qty' => 1]], OrderStatus::Paid);
        $this->order([['productId' => 2, 'name' => 'Galet renard', 'price' => 25, 'qty' => 1]], OrderStatus::Shipped); // déjà partie : absente

        $board = $this->board();
        self::assertCount(2, $board);
        self::assertSame(['ready', 'todo'], array_column($board, 'stage'), 'plus ancienne d’abord ; personnalisé : à peindre ; déjà peint : prêt');

        $this->client->request('PATCH', '/api/admin/production/'.$custom->getReference(), server: $this->auth, content: json_encode(['stage' => 'varnish']));
        self::assertResponseIsSuccessful();
        self::assertSame('varnish', $this->board()[1]['stage']);

        $this->client->request('PATCH', '/api/admin/production/'.$custom->getReference(), server: $this->auth, content: json_encode(['stage' => 'autre']));
        self::assertResponseStatusCodeSame(422);
    }

    private function order(array $items, OrderStatus $status): Order
    {
        static $n = 0;
        ++$n;
        $o = (new Order())->setCustomer('Client '.$n, "c$n@example.test")->setTotalCents(2500)->setItems($items)
            ->setStripeSessionId("cs_prod$n")->setPaymentIntentId("pi_prod$n")->setPaidAt(new \DateTimeImmutable("-$n days"))->setStatus($status);
        $this->em->persist($o);
        $this->em->flush();

        return $o;
    }

    private function board(): array
    {
        $this->client->request('GET', '/api/admin/production', server: $this->auth);

        return json_decode((string) $this->client->getResponse()->getContent(), true)['data'];
    }
}
