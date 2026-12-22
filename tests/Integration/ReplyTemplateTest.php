<?php

namespace App\Tests\Integration;

use App\Entity\User;
use App\Service\ApiTokenService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

// Réponses toutes faites : modèles proposés au départ, enregistrement, validation, accès réservé
final class ReplyTemplateTest extends WebTestCase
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

    public function testDefaultsThenSave(): void
    {
        self::assertNotEmpty($this->list(), 'modèles de départ');

        $this->client->request('PUT', '/api/admin/reply-templates', server: $this->auth, content: json_encode(['items' => [
            ['title' => 'Merci', 'body' => "Merci {prenom} !\r\nÀ bientôt", 'kinds' => ['reviews', 'inconnu']],
        ]]));
        self::assertResponseIsSuccessful();
        self::assertSame([['id' => 1, 'title' => 'Merci', 'body' => "Merci {prenom} !\nÀ bientôt", 'kinds' => ['reviews']]], $this->list());

        $this->client->request('PUT', '/api/admin/reply-templates', server: $this->auth, content: json_encode(['items' => [['title' => '', 'body' => 'x', 'kinds' => []]]]));
        self::assertResponseStatusCodeSame(422);

        $this->client->request('PUT', '/api/admin/reply-templates', server: $this->auth, content: json_encode(['items' => []]));
        self::assertSame([], $this->list(), 'liste vidée : plus de modèles de départ');
    }

    public function testCustomersCannotRead(): void
    {
        $this->client->request('GET', '/api/admin/reply-templates');
        self::assertResponseStatusCodeSame(401);
    }

    private function list(): array
    {
        $this->client->request('GET', '/api/admin/reply-templates', server: $this->auth);

        return json_decode((string) $this->client->getResponse()->getContent(), true)['data'];
    }
}
