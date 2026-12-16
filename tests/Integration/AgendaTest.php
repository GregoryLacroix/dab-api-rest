<?php

namespace App\Tests\Integration;

use App\Entity\User;
use App\Service\ApiTokenService;
use App\Service\SiteContent;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

// Agenda : visible seulement s'il est activé ; on n'y voit que les événements publiés, à venir ou en cours.
final class AgendaTest extends WebTestCase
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

    public function testOnlyUpcomingPublishedEventsWhenEnabled(): void
    {
        $day = static fn (string $rel) => (new \DateTimeImmutable($rel, new \DateTimeZone('Europe/Paris')))->format('Y-m-d');
        $this->create(['name' => 'Marché de Noël', 'startsOn' => $day('+10 days'), 'endsOn' => $day('+11 days'), 'placeName' => 'Place du Martroi', 'address' => 'Orléans']);
        $this->create(['name' => 'Salon en cours', 'startsOn' => $day('-1 day'), 'endsOn' => $day('+1 day'), 'placeName' => 'Parc expo', 'address' => 'Tours']);
        $this->create(['name' => 'Marché passé', 'startsOn' => $day('-5 days'), 'placeName' => 'Halles', 'address' => 'Blois']);
        $this->create(['name' => 'Brouillon', 'startsOn' => $day('+20 days'), 'placeName' => 'Halles', 'address' => 'Blois', 'published' => false]);

        self::assertSame(['enabled' => false, 'data' => []], $this->publicAgenda(), 'agenda désactivé par défaut');

        $content = static::getContainer()->get(SiteContent::class);
        $content->update(['features' => ['quotes' => true, 'agenda' => true]]);
        self::assertSame(['Salon en cours', 'Marché de Noël'], array_column($this->publicAgenda()['data'], 'name'));
    }

    public function testValidation(): void
    {
        $this->client->request('POST', '/api/admin/agenda', server: $this->auth, content: json_encode(['name' => '', 'startsOn' => '2027-05-10', 'endsOn' => '2027-05-01']));
        self::assertResponseStatusCodeSame(422);
        $errors = json_decode((string) $this->client->getResponse()->getContent(), true)['violations'] ?? [];
        self::assertArrayHasKey('name', $errors);
        self::assertArrayHasKey('endsOn', $errors);
    }

    private function create(array $event): void
    {
        $this->client->request('POST', '/api/admin/agenda', server: $this->auth, content: json_encode($event));
        self::assertResponseStatusCodeSame(201);
    }

    private function publicAgenda(): array
    {
        $this->client->request('GET', '/api/agenda');

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
