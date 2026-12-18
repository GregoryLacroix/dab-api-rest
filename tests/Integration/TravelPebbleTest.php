<?php

namespace App\Tests\Integration;

use App\Entity\TravelPebble;
use App\Service\SiteContent;
use App\Service\TravelPebbleService;
use App\Service\ValidationFailedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Galets voyageurs : découvertes, position arrondie, kilomètres parcourus, photo visible seulement après validation.
final class TravelPebbleTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
        static::getContainer()->get(SiteContent::class)->update(['features' => ['quotes' => true, 'travelers' => true]]);
    }

    public function testJourney(): void
    {
        $service = static::getContainer()->get(TravelPebbleService::class);
        $pebble = new TravelPebble($service->newCode());
        $service->fill($pebble, ['name' => 'Petit renard', 'startPlace' => 'Parc de la Tête d’Or, Lyon', 'startLat' => 45.777, 'startLng' => 4.855]);
        $this->em->persist($pebble);
        $this->em->flush();
        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6}$/', $pebble->getCode());

        try {
            $service->addSighting($pebble, ['name' => '', 'city' => ''], null, 'fr');
            self::fail('Découverte vide acceptée');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('name', $e->violations);
            self::assertArrayHasKey('city', $e->violations);
        }

        $s = $service->addSighting($pebble, ['name' => 'Léo', 'city' => 'Paris', 'lat' => '48.85661', 'lng' => '2.35222', 'message' => 'Trouvé au jardin !'], null, 'fr');
        self::assertSame(48.86, $s->getLat(), 'position arrondie à ~1 km');

        $data = $pebble->toArray([$s]);
        self::assertSame(1, $data['sightingsCount']);
        self::assertGreaterThan(380, $data['km']); // Lyon -> Paris, à vol d'oiseau
        self::assertNull($s->toPublicArray()['photo']);
    }
}
