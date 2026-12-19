<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Repository\ProgressBookRepository;
use App\Service\ProgressService;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Carnet de suivi : créé à la première étape, une étape sans photo a besoin d'un mot, le carnet vide disparaît
final class ProgressTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    public function testBookLifecycle(): void
    {
        static::getContainer()->get(SiteContent::class)->update(['features' => ['progress' => true]]);
        $service = static::getContainer()->get(ProgressService::class);
        $order = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setTotalCents(2500)
            ->setItems([['productId' => 1, 'name' => 'Galet renard', 'price' => 25, 'qty' => 1]])
            ->setStripeSessionId('cs_prog')->setPaymentIntentId('pi_prog')->setPaidAt(new \DateTimeImmutable())->setStatus(OrderStatus::Paid);
        $this->em->persist($order);
        $this->em->flush();
        $ref = $order->getReference();

        self::assertNull($service->find($ref), 'pas de carnet avant la première étape');
        try {
            $service->addEntry($ref, ['step' => 'sketch', 'message' => ''], null, false);
            self::fail('une étape sans photo ni mot est refusée');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('message', $e->violations);
        }

        $entry = $service->addEntry($ref, ['step' => 'sketch', 'message' => 'Premier croquis du renard !'], null, false);
        $book = $entry->getBook();
        self::assertSame('Galet renard', $book->displayTitle());
        self::assertCount(1, $book->toPublicArray()['entries']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $book->getToken());

        $service->addEntry(strtolower($ref), ['step' => 'paint', 'message' => 'Les couleurs sont posées.'], null, false);
        self::assertCount(2, $service->find($ref)->getEntries(), 'même carnet pour la même commande');

        foreach ($service->find($ref)->getEntries() as $e) {
            $service->deleteEntry($e);
        }
        self::assertSame([], static::getContainer()->get(ProgressBookRepository::class)->findAll(), 'carnet vide : supprimé');
    }

    public function testUnknownReferenceIsRejected(): void
    {
        $this->expectException(ValidationFailedException::class);
        static::getContainer()->get(ProgressService::class)->resolve('CMD-999999');
    }
}
