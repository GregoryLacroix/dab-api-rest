<?php

namespace App\Tests\Integration;

use App\Entity\User;
use App\Repository\PushSubscriptionRepository;
use App\Service\ApiTokenService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

// Notifications du back-office : abonnement d'un appareil, sujets, désabonnement, accès réservé aux administrateurs
final class AdminPushTest extends WebTestCase
{
    use DatabaseHelpers;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/appareil-de-test';
    private const KEYS = ['p256dh' => 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', 'auth' => 'BTBZMqHH6r4Tts7J_aSIgg'];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testSubscribeUpdateTopicsAndUnsubscribe(): void
    {
        $auth = $this->login(['ROLE_ADMIN']);
        $this->client->request('GET', '/api/admin/push', server: $auth);
        self::assertResponseIsSuccessful();
        self::assertContains('orders', array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['topics'], 'key'));

        $this->client->request('POST', '/api/admin/push/subscriptions', server: $auth, content: json_encode(['endpoint' => self::ENDPOINT, 'keys' => self::KEYS, 'label' => 'iPhone – Safari']));
        self::assertResponseStatusCodeSame(201);
        $this->client->request('POST', '/api/admin/push/subscriptions', server: $auth, content: json_encode(['endpoint' => self::ENDPOINT, 'keys' => self::KEYS, 'topics' => ['orders', 'inconnu']]));
        self::assertResponseStatusCodeSame(200, 'même appareil : mise à jour, pas de doublon');

        $repo = static::getContainer()->get(PushSubscriptionRepository::class);
        self::assertCount(1, $repo->findAll());
        self::assertSame(['orders'], $repo->findByEndpoint(self::ENDPOINT)->getTopics());

        $this->client->request('POST', '/api/admin/push/subscriptions/lookup', server: $auth, content: json_encode(['endpoint' => self::ENDPOINT]));
        self::assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['subscribed']);

        $this->client->request('DELETE', '/api/admin/push/subscriptions', server: $auth, content: json_encode(['endpoint' => self::ENDPOINT]));
        self::assertResponseStatusCodeSame(204);
        $this->em->clear();
        self::assertCount(0, $repo->findAll());
    }

    public function testUnknownPushServiceAndCustomersAreRefused(): void
    {
        $auth = $this->login(['ROLE_ADMIN']);
        $this->client->request('POST', '/api/admin/push/subscriptions', server: $auth, content: json_encode(['endpoint' => 'https://evil.example/x', 'keys' => self::KEYS]));
        self::assertResponseStatusCodeSame(400);

        $customer = $this->login([], 'client@example.test');
        $this->client->request('POST', '/api/admin/push/subscriptions', server: $customer, content: json_encode(['endpoint' => self::ENDPOINT, 'keys' => self::KEYS]));
        self::assertResponseStatusCodeSame(403);
    }

    private function login(array $roles, string $email = 'atelier@example.test'): array
    {
        $user = (new User())->setEmail($email)->setName('Ambre')->setRoles($roles)->setVerified(true)->setPassword('hash');
        $this->em->persist($user);
        $this->em->flush();

        return ['HTTP_AUTHORIZATION' => 'Bearer '.static::getContainer()->get(ApiTokenService::class)->issue($user)['token'], 'CONTENT_TYPE' => 'application/json'];
    }
}
