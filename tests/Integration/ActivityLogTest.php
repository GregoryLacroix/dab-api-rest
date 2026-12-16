<?php

namespace App\Tests\Integration;

use App\Entity\ActivityLog;
use App\Entity\User;
use App\Service\ApiTokenService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

// Journal d'activité : les actions réussies des administrateurs sont notées ; ni les échecs, ni les clients.
final class ActivityLogTest extends WebTestCase
{
    use DatabaseHelpers;

    private KernelBrowser $client;
    private User $admin;
    private User $client2;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
        $this->admin = $this->user('atelier@example.test', true);
        $this->client2 = $this->user('marie@example.test', false);
    }

    public function testAdminActionIsLoggedWithTheProductName(): void
    {
        $product = $this->product('Galet mandala bleu');
        $this->client->request('PATCH', '/api/products/'.$product->getId(), server: $this->auth($this->admin) + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['price' => 32, 'description' => 'Un galet peint à la main, aux tons bleus.']));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/api/admin/activity', server: $this->auth($this->admin));
        $rows = json_decode((string) $this->client->getResponse()->getContent(), true)['data'];
        self::assertSame('api_products_update', $rows[0]['action']);
        self::assertSame('atelier@example.test', $rows[0]['user']);
        self::assertStringContainsString('Galet mandala bleu', $rows[0]['target']);
        self::assertSame(['price' => 32], $rows[0]['details'], 'seules quelques valeurs utiles sont gardées, pas les textes');
    }

    public function testFailedActionsAndCustomersAreNotLogged(): void
    {
        $this->client->request('PATCH', '/api/products/999999', server: $this->auth($this->admin) + ['CONTENT_TYPE' => 'application/json'], content: '{"price": 1}');
        $this->client->request('PUT', '/api/auth/me/favorites/1', server: $this->auth($this->client2));

        self::assertSame(0, $this->em->getRepository(ActivityLog::class)->count([]));
    }

    public function testWrongAdminPasswordIsLogged(): void
    {
        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => 'atelier@example.test', 'password' => 'mauvais']));
        self::assertResponseStatusCodeSame(401);

        $this->client->request('GET', '/api/admin/activity?category=security', server: $this->auth($this->admin));
        $rows = json_decode((string) $this->client->getResponse()->getContent(), true)['data'];
        self::assertSame('admin_login_failed', $rows[0]['action']);
    }

    public function testJournalIsForAdminsOnly(): void
    {
        $this->client->request('GET', '/api/admin/activity', server: $this->auth($this->client2));
        self::assertResponseStatusCodeSame(403);
    }

    private function auth(User $user): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.static::getContainer()->get(ApiTokenService::class)->issue($user)['token']];
    }

    private function user(string $email, bool $admin): User
    {
        $user = (new User())->setEmail($email)->setName('Test')->setRoles($admin ? ['ROLE_ADMIN'] : [])->setVerified(true)->setPassword('hash');
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
