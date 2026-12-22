<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\Subscriber;
use App\Entity\User;
use App\Service\ApiTokenService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

// Back-office « Clients » : réservé aux administrateurs ; total dépensé = commandes payées (compte ou même adresse e-mail).
final class CustomerControllerTest extends WebTestCase
{
    use DatabaseHelpers;

    private KernelBrowser $client;
    private User $admin;
    private User $marie;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();

        $this->admin = $this->user('atelier@example.test', 'Ambre', admin: true);
        $this->marie = $this->user('marie@example.test', 'Marie Durand');
        $this->user('paul@example.test', 'Paul Martin');

        // Marie : une commande payée sur son compte, une livrée passée sans compte avec son adresse, une en attente, une annulée
        $this->order($this->marie, 'marie@example.test', 2500, OrderStatus::Paid);
        $this->order(null, 'Marie@Example.test', 1800, OrderStatus::Delivered);
        $this->order($this->marie, 'marie@example.test', 9900, OrderStatus::Pending);
        $this->order($this->marie, 'marie@example.test', 4000, OrderStatus::Cancelled);
        $this->em->persist((new Subscriber('marie@example.test', 'fr'))->confirm());
        $this->em->flush();
    }

    public function testListIsForAdminsOnly(): void
    {
        $this->client->request('GET', '/api/admin/customers');
        self::assertResponseStatusCodeSame(401);

        $this->client->request('GET', '/api/admin/customers', server: $this->auth($this->marie));
        self::assertResponseStatusCodeSame(403);
    }

    public function testListShowsOrdersSpentAndNewsletter(): void
    {
        $data = $this->get('/api/admin/customers?q=marie');

        self::assertSame(1, $data['meta']['total']);
        $row = $data['data'][0];
        self::assertSame('marie@example.test', $row['email']);
        self::assertSame(2, $row['orders']);  // payée + livrée ; ni « en attente » ni « annulée »
        self::assertEquals(43, $row['spent']); // 25 € + 18 €
        self::assertSame('confirmé', $row['newsletter']['status']);
        self::assertFalse($row['isAdmin']);
    }

    public function testSortByName(): void
    {
        $names = array_column($this->get('/api/admin/customers?sort=name')['data'], 'name');

        self::assertSame(['Ambre', 'Marie Durand', 'Paul Martin'], $names);
    }

    public function testCustomerCardListsAllTheirOrders(): void
    {
        $card = $this->get('/api/admin/customers/'.$this->marie->getId());

        self::assertCount(4, $card['orders']); // la fiche montre tout, y compris en attente et annulée
        self::assertSame(2, $card['orders'] === [] ? 0 : \count(array_filter($card['orders'], fn (array $o) => \in_array($o['status'], ['payée', 'livrée'], true))));
        self::assertEquals(43, $card['spent']);
        // Fiche complète : rubriques toujours présentes (vides ici), panier moyen des commandes payées
        foreach (['workshops', 'waitlist', 'quotes', 'reviews', 'photos', 'messages', 'badges'] as $key) {
            self::assertIsArray($card['activity'][$key], $key);
        }
        self::assertEquals(21.5, $card['activity']['averageBasket']);
        self::assertNotNull($card['activity']['firstOrderAt']);
        self::assertNull($this->get('/api/admin/customers/'.$this->admin->getId())['newsletter']);
    }

    public function testSummary(): void
    {
        $summary = $this->get('/api/admin/customers/summary');

        self::assertSame(3, $summary['total']);
        self::assertSame(3, $summary['newThisMonth']);
        self::assertSame(1, $summary['withOrders']);
    }

    public function testUnknownCustomer(): void
    {
        $this->client->request('GET', '/api/admin/customers/999999', server: $this->auth($this->admin));
        self::assertResponseStatusCodeSame(404);
    }

    // -----------------------------------------------------------------------------------------------------------------

    private function get(string $url): array
    {
        $this->client->request('GET', $url, server: $this->auth($this->admin));
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function auth(User $user): array
    {
        $token = static::getContainer()->get(ApiTokenService::class)->issue($user)['token'];

        return ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
    }

    private function user(string $email, string $name, bool $admin = false): User
    {
        $user = (new User())->setEmail($email)->setName($name)->setRoles($admin ? ['ROLE_ADMIN'] : [])->setVerified(true)->setPassword('hash');
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function order(?User $user, string $email, int $cents, OrderStatus $status): void
    {
        $order = (new Order())->setCustomer('Marie Durand', $email)->setTotalCents($cents)->setStatus($status)->setUser($user)
            ->setItems([['productId' => 1, 'name' => 'Galet', 'price' => $cents / 100, 'qty' => 1]]);
        $this->em->persist($order);
        $this->em->flush();
    }
}
