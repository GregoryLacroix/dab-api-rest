<?php

namespace App\Tests\Unit;

use App\Entity\Product;
use App\Entity\Setting;
use App\Service\ShippingService;
use App\Service\ValidationFailedException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

// Frais de port : zone selon le pays, tranche selon le poids, livraison offerte au-delà d'un seuil.
final class ShippingServiceTest extends TestCase
{
    private function service(?array $saved): ShippingService
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('find')->willReturn($saved === null ? null : new Setting('shipping', $saved));

        return new ShippingService($em);
    }

    private function enabled(?float $freeFrom = null): ShippingService
    {
        $zones = ShippingService::DEFAULTS['zones'];
        $zones[0]['freeFrom'] = $freeFrom;

        return $this->service(['enabled' => true, 'zones' => $zones]);
    }

    public function testDisabledByDefault(): void
    {
        self::assertSame(['cents' => 0, 'country' => null, 'zone' => null], $this->service(null)->quote(400, 5000, 'FR'));
    }

    public function testPicksTheWeightBracket(): void
    {
        $s = $this->enabled();

        self::assertSame(495, $s->quote(250, 2000, 'FR')['cents']);  // limite incluse
        self::assertSame(650, $s->quote(251, 2000, 'FR')['cents']);
        self::assertSame(1000, $s->quote(400, 2000, 'be')['cents']); // pays en minuscules accepté, zone Europe
        self::assertSame('Europe', $s->quote(400, 2000, 'BE')['zone']);
    }

    public function testFreeShippingThresholdUsesItemsAfterDiscounts(): void
    {
        $s = $this->enabled(50.0);

        self::assertSame(0, $s->quote(400, 5000, 'FR')['cents']);
        self::assertSame(650, $s->quote(400, 4999, 'FR')['cents']);
    }

    public function testUnknownCountryIsRefused(): void
    {
        $this->expectException(ValidationFailedException::class);
        $this->enabled()->quote(400, 2000, 'US');
    }

    public function testTooHeavyParcelIsRefused(): void
    {
        try {
            $this->enabled()->quote(5001, 2000, 'FR');
            self::fail('Un colis au-delà de la dernière tranche doit être refusé.');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('country', $e->violations);
        }
    }

    public function testParcelWeightUsesDefaultWeightAndPackaging(): void
    {
        $light = (new Product())->setWeightG(120);
        $unknown = new Product(); // poids non renseigné : 150 g par défaut

        // 50 g d'emballage + 2 × 120 g + 1 × 150 g
        self::assertSame(440, $this->service(null)->weightOf([1 => 2, 2 => 1], [1 => $light, 2 => $unknown]));
    }

    public function testUpdateRejectsACountryInTwoZones(): void
    {
        try {
            $this->service(null)->update(['enabled' => true, 'zones' => [
                ['name' => 'A', 'countries' => 'FR', 'brackets' => [['upToG' => 500, 'price' => 5]]],
                ['name' => 'B', 'countries' => 'FR, BE', 'brackets' => [['upToG' => 500, 'price' => 8]]],
            ]]);
            self::fail('Un pays dans deux zones doit être refusé.');
        } catch (ValidationFailedException $e) {
            self::assertSame('Le pays FR figure dans deux zones.', $e->violations['zones.1.countries']);
        }
    }

    public function testUpdateRejectsDecreasingBrackets(): void
    {
        try {
            $this->service(null)->update(['enabled' => true, 'zones' => [
                ['name' => 'France', 'countries' => ['FR'], 'brackets' => [['upToG' => 500, 'price' => 5], ['upToG' => 250, 'price' => 4]]],
            ]]);
            self::fail('Des tranches de poids décroissantes doivent être refusées.');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('zones.0.brackets.1.upToG', $e->violations);
        }
    }

    public function testRelayAndLetterAreOffByDefault(): void
    {
        $s = $this->enabled();

        self::assertSame(['colissimo'], array_column($s->quoteAll(400, 2000, 'FR'), 'id'));
        $this->expectException(ValidationFailedException::class);
        $s->quote(400, 2000, 'FR', 'relay');
    }

    public function testEachMethodHasItsOwnPrices(): void
    {
        $s = $this->service(['enabled' => true, 'zones' => ShippingService::DEFAULTS['zones'], 'methods' => [
            'relay' => ['enabled' => true], 'letter' => ['enabled' => true],
        ]]);

        // 400 g : Colissimo 6,50 €, relais 4,50 € ; la lettre suivie s'arrête à 250 g
        self::assertSame([['colissimo', 650], ['relay', 450]], array_map(static fn ($m) => [$m['id'], $m['cents']], $s->quoteAll(400, 2000, 'FR')));
        self::assertSame(290, $s->quote(80, 2000, 'FR', 'letter')['cents']);
        // Belgique : Colissimo seulement (relais et lettre limités à la France par défaut)
        self::assertSame(['colissimo'], array_column($s->quoteAll(400, 2000, 'BE'), 'id'));
    }
}
