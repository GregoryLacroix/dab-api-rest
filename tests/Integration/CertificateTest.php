<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Service\CertificateService;
use App\Service\SiteContent;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Certificats d'authenticité : un par pièce, numérotés dans l'année, créés une seule fois, seulement si l'option est activée.
final class CertificateTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    public function testOneCertificatePerPiece(): void
    {
        $service = static::getContainer()->get(CertificateService::class);
        $renard = $this->product('Galet renard', 2500, 5, 200);
        $order = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setTotalCents(7500)
            ->setItems([['productId' => $renard->getId(), 'name' => 'Galet renard', 'price' => 25, 'qty' => 2], ['productId' => $renard->getId(), 'name' => 'Galet renard', 'price' => 25, 'qty' => 1, 'custom' => ['summary' => 'Texte : Léa']]])
            ->setStripeSessionId('cs_cert')->setPaymentIntentId('pi_cert')->setPaidAt(new \DateTimeImmutable('2026-12-18 10:00', new \DateTimeZone('UTC')))->setStatus(OrderStatus::Paid);
        $this->em->persist($order);
        $this->em->flush();

        self::assertSame([], $service->issueForOrder($order), 'option désactivée : rien');

        static::getContainer()->get(SiteContent::class)->update(['features' => ['certificates' => true]]);
        $certs = $service->issueForOrder($order);
        self::assertCount(3, $certs);
        self::assertSame(['2026-0001', '2026-0002', '2026-0003'], array_map(static fn ($c) => $c->getNumber(), $certs));
        self::assertSame('Marie D.', $certs[0]->toPublicArray()['owner']);
        self::assertSame('Texte : Léa', $certs[2]->toPublicArray()['custom']);
        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', $certs[0]->getCode());

        self::assertCount(3, $service->issueForOrder($order), 'déjà créés : pas de doublon');
    }
}
