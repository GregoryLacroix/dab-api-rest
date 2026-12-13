<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\Workshop;
use App\Service\StockService;
use App\Service\StripeGateway;
use App\Service\ValidationFailedException;
use App\Service\WorkshopService;
use App\Tests\Support\FakeStripeGateway;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

// Ateliers : réservation (places décomptées, paiement Stripe simulé), liste d'attente, annulation 48 h, annulation de session.
final class WorkshopTest extends KernelTestCase
{
    use DatabaseHelpers;

    private FakeStripeGateway $stripe;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
        $this->stripe = new FakeStripeGateway();
        static::getContainer()->set(StripeGateway::class, $this->stripe);
    }

    public function testBookingTakesSeatsAndOpensPayment(): void
    {
        $w = $this->workshop(capacity: 8, childPriceCents: 2000);

        $placed = $this->service()->book($w, $this->booking(adults: 2, children: 1), null, 'fr');

        self::assertSame('https://checkout.stripe.test/'.$placed->order->getReference(), $placed->checkoutUrl);
        $order = $this->reload($placed->order);
        self::assertSame(3500 * 2 + 2000, $order->getTotalCents());
        self::assertTrue($order->isWorkshop());
        self::assertSame($w->getId(), $order->getWorkshop()?->getId());
        self::assertSame('06 12 34 56 78', $order->getPhone());
        self::assertSame(3, $this->booked($w));
        self::assertSame('adult', $order->getItems()[0]['kind']);
        self::assertStringContainsString('Café des Arts', $order->getItems()[0]['custom']['summary']);
    }

    public function testNotEnoughSeats(): void
    {
        $w = $this->workshop(capacity: 2);

        try {
            $this->service()->book($w, $this->booking(adults: 3), null, 'fr');
            self::fail('La réservation aurait dû être refusée.');
        } catch (ConflictHttpException) {
        }
        self::assertSame(0, $this->booked($w));
        self::assertSame(0, $this->orderCount(), 'rien n’est enregistré');
    }

    public function testNoChildRate(): void
    {
        $w = $this->workshop(childPriceCents: null);

        $this->expectException(ValidationFailedException::class);
        $this->service()->book($w, $this->booking(adults: 1, children: 1), null, 'fr');
    }

    public function testPastSessionCannotBeBooked(): void
    {
        $w = $this->workshop(startsIn: '-1 hour');

        $this->expectException(ConflictHttpException::class);
        $this->service()->book($w, $this->booking(), null, 'fr');
    }

    public function testFreedSeatsNotifyTheWaitingList(): void
    {
        $w = $this->workshop(capacity: 2);
        $placed = $this->service()->book($w, $this->booking(adults: 2), null, 'fr');
        $this->service()->joinWaitlist($w, ['name' => 'Paul', 'email' => 'paul@example.test', 'seats' => 1], 'fr');

        // Paiement abandonné (page Stripe expirée) : les places sont rendues et Paul est prévenu
        static::getContainer()->get(StockService::class)->release($this->reload($placed->order));

        self::assertSame(0, $this->booked($w));
        self::assertEmailCount(1);
        self::assertStringStartsWith('Une place s’est libérée', (string) self::getMailerMessage(0)?->getSubject());
    }

    public function testCustomerCanCancelUpTo48HoursBefore(): void
    {
        $w = $this->workshop(capacity: 4, startsIn: '+5 days');
        $order = $this->paid($this->service()->book($w, $this->booking(adults: 2), null, 'fr')->order);

        $this->service()->cancelByCustomer($order, 'fr');

        $order = $this->reload($order);
        self::assertSame(OrderStatus::Cancelled, $order->getStatus());
        self::assertNotNull($order->getRefundedAt());
        self::assertSame(0, $this->booked($w));
        self::assertNull($this->stripe->refunds[0]['amount'], 'remboursement total');
    }

    public function testTooLateToCancelOnline(): void
    {
        $w = $this->workshop(startsIn: '+30 hours');
        $order = $this->paid($this->service()->book($w, $this->booking(), null, 'fr')->order);

        $this->expectException(ConflictHttpException::class);
        $this->service()->cancelByCustomer($order, 'fr');
    }

    public function testCancellingTheSessionRefundsEveryone(): void
    {
        $w = $this->workshop(capacity: 6);
        $this->paid($this->service()->book($w, $this->booking(adults: 2), null, 'fr')->order);
        $this->paid($this->service()->book($this->fresh($w), $this->booking(email: 'paul@example.test'), null, 'fr')->order);
        $pending = $this->service()->book($this->fresh($w), $this->booking(email: 'lea@example.test'), null, 'fr')->order;

        $result = $this->service()->cancelSession($this->em->find(Workshop::class, $w->getId()));

        self::assertSame(2, $result['refunded']);
        self::assertSame([], $result['failed']);
        self::assertSame(OrderStatus::Cancelled, $this->reload($pending)->getStatus());
        self::assertSame(0, $this->booked($w));
        self::assertNotNull($this->em->find(Workshop::class, $w->getId())->getCancelledAt());
    }

    public function testCapacityCannotGoBelowBookedSeats(): void
    {
        $w = $this->workshop(capacity: 4);
        $this->service()->book($w, $this->booking(adults: 3), null, 'fr');
        $w = $this->em->find(Workshop::class, $w->getId());
        $this->em->refresh($w);

        try {
            $this->service()->save($w, $this->form(capacity: 2));
            self::fail('La capacité ne doit pas descendre sous les places réservées.');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('capacity', $e->violations);
        }
    }

    public function testStartTimeIsParisTime(): void
    {
        $w = $this->service()->save(new Workshop(), $this->form(startsAt: '2030-07-06T14:00'));
        $this->em->clear();

        $w = $this->em->find(Workshop::class, $w->getId());
        self::assertSame('2030-07-06T14:00:00+02:00', $w->getStartsAt()->format(\DATE_ATOM)); // heure d'été à Paris
        self::assertSame('samedi 6 juillet 2030 à 14:00', $w->whenLabel('fr'));
    }

    // -----------------------------------------------------------------------------------------------------------------

    private function service(): WorkshopService
    {
        return static::getContainer()->get(WorkshopService::class);
    }

    private function workshop(int $capacity = 8, ?int $childPriceCents = 2000, string $startsIn = '+10 days'): Workshop
    {
        $w = (new Workshop())->setTitle('Galets de la mer')->setDescription('Peinture de galets.')
            ->setStartsAt(new \DateTimeImmutable($startsIn))->setDurationMinutes(120)
            ->setPlaceName('Café des Arts')->setAddress('12 rue des Galets, 69001 Lyon')
            ->setCapacity($capacity)->setPriceCents(3500)->setChildPriceCents($childPriceCents);
        $this->em->persist($w);
        $this->em->flush();

        return $w;
    }

    private function booking(int $adults = 1, int $children = 0, string $email = 'marie@example.test'): array
    {
        return ['customer' => ['name' => 'Marie Durand', 'email' => $email, 'phone' => '06 12 34 56 78'], 'adults' => $adults, 'children' => $children, 'acceptTerms' => true];
    }

    private function form(int $capacity = 8, string $startsAt = '2030-01-10T14:00'): array
    {
        return ['title' => 'Galets de la mer', 'description' => '', 'startsAt' => $startsAt, 'durationMinutes' => 120,
            'placeName' => 'Café des Arts', 'address' => '12 rue des Galets', 'capacity' => $capacity, 'price' => '35', 'childPrice' => '', 'published' => true];
    }

    /** Paiement confirmé (comme après le webhook Stripe) */
    private function paid(Order $order): Order
    {
        $order = $this->reload($order);
        $order->setStatus(OrderStatus::Paid)->setPaidAt(new \DateTimeImmutable())->setPaymentIntentId('pi_'.$order->getId());
        $this->em->flush();

        return $order;
    }

    /** La session rechargée (après un reload(), les objets chargés avant ne sont plus suivis par Doctrine) */
    private function fresh(Workshop $w): Workshop
    {
        return $this->em->find(Workshop::class, $w->getId());
    }

    private function booked(Workshop $w): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT booked FROM workshop WHERE id = ?', [$w->getId()]);
    }
}
