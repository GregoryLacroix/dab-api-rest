<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Service\AdminTodoService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Tableau de bord « À faire aujourd'hui »
final class AdminTodoTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    public function testOrdersToShipAndLegalReminder(): void
    {
        $service = static::getContainer()->get(AdminTodoService::class);
        $ids = array_column($service->today()['items'], 'id');
        self::assertNotContains('orders', $ids, 'aucune commande : rien à expédier');
        self::assertContains('legal', $ids, 'mentions légales vides : rappel');

        $order = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setTotalCents(2500)
            ->setItems([['productId' => 1, 'name' => 'Galet renard', 'price' => 25, 'qty' => 1]])
            ->setStripeSessionId('cs_todo')->setPaymentIntentId('pi_todo')->setPaidAt(new \DateTimeImmutable('-4 days'))->setStatus(OrderStatus::Paid);
        $this->em->persist($order);
        $this->em->flush();

        $orders = array_column($service->today()['items'], null, 'id')['orders'];
        self::assertSame(1, $orders['count']);
        self::assertSame('urgent', $orders['tone'], 'attend depuis plus de 3 jours');
        self::assertStringContainsString('4 jours', (string) $orders['detail']);
    }
}
