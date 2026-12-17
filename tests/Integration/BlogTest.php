<?php

namespace App\Tests\Integration;

use App\Entity\User;
use App\Service\ApiTokenService;
use App\Service\SiteContent;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

// Blog : visible seulement s'il est activé ; brouillons et articles programmés invisibles ; adresses uniques.
final class BlogTest extends WebTestCase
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

    public function testOnlyPublishedPostsWhenTheBlogIsOn(): void
    {
        $a = $this->create(['title' => 'Peindre un galet au Posca', 'body' => 'Premier article.', 'published' => true]);
        $b = $this->create(['title' => 'Peindre un galet au Posca', 'body' => 'Même titre.', 'published' => true]);
        $this->create(['title' => 'Brouillon', 'body' => 'Pas encore prêt.']);
        $this->create(['title' => 'Programmé', 'body' => 'Plus tard.', 'published' => true, 'publishedAt' => (new \DateTimeImmutable('+3 days'))->format('Y-m-d\TH:i')]);
        self::assertSame('peindre-un-galet-au-posca', $a['slug']);
        self::assertSame('peindre-un-galet-au-posca-2', $b['slug']);

        self::assertFalse($this->get('/api/blog')['enabled'], 'blog désactivé par défaut');
        $this->client->request('GET', '/api/blog/'.$a['slug']);
        self::assertResponseStatusCodeSame(404);

        static::getContainer()->get(SiteContent::class)->update(['features' => ['quotes' => true, 'agenda' => false, 'blog' => true]]);
        self::assertCount(2, $this->get('/api/blog')['data']);
        self::assertSame('Premier article.', $this->get('/api/blog/'.$a['slug'])['body']);
    }

    private function create(array $post): array
    {
        $this->client->request('POST', '/api/admin/blog', server: $this->auth, content: json_encode($post));
        self::assertResponseStatusCodeSame(201);

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function get(string $url): array
    {
        $this->client->request('GET', $url);

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
