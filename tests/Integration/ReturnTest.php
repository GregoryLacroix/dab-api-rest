<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\Product;
use App\Entity\ReturnRequest;
use App\Service\ReturnService;
use App\Service\StripeGateway;
use App\Service\ValidationFailedException;
use App\Tests\Support\FakeStripeGateway;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

// Droit de rétractation : 14 jours après la livraison, articles non personnalisés, remboursement à la réception.
final class ReturnTest extends KernelTestCase
{
    use DatabaseHelpers;

    private FakeStripeGateway $stripe;
    private Product $plain;
    private Order $order;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
        $this->stripe = new FakeStripeGateway();
        static::getContainer()->set(StripeGateway::class, $this->stripe);

        // Livrée il y a 3 jours : 2 × galet simple (20 €) + 1 × galet personnalisé (prénom) à 30 €
        $this->plain = $this->product(name: 'Galet simple', priceCents: 2000, stock: 0);
        $custom = $this->product(name: 'Galet prénom', priceCents: 3000, stock: 0);
        $this->order = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setTotalCents(7000)
            ->setItems([
                ['productId' => $this->plain->getId(), 'name' => 'Galet simple', 'price' => 20, 'qty' => 2],
                ['productId' => $custom->getId(), 'name' => 'Galet prénom', 'price' => 30, 'qty' => 1, 'custom' => ['name' => 'Léa', 'color' => null, 'summary' => 'Texte : Léa']],
            ])
            ->setStripeSessionId('cs_1')->setPaymentIntentId('pi_1')->setPaidAt(new \DateTimeImmutable('-10 days'))
            ->setStatus(OrderStatus::Delivered)->setShippedAt(new \DateTimeImmutable('-5 days'))->setDeliveredAt(new \DateTimeImmutable('-3 days'));
        $this->em->persist($this->order);
        $this->em->flush();
    }

    public function testOnlyNonPersonalizedItemsCanBeReturned(): void
    {
        $returnable = $this->service()->returnable($this->order);

        self::assertSame([['index' => 0, 'name' => 'Galet simple', 'qty' => 2]], $returnable['lines']);
    }

    public function testFullFlowRequestAcceptRefund(): void
    {
        $r = $this->service()->request($this->order, ['items' => [['index' => 0, 'qty' => 1]], 'reason' => 'Couleur différente de la photo'], 'fr');
        self::assertSame(ReturnRequest::REQUESTED, $r->getStatus());
        self::assertSame(1, $this->em->getRepository(ReturnRequest::class)->countNew());
        self::assertEmailCount(2); // accusé de réception au client + alerte à l'atelier
        self::assertSame(1, $this->service()->returnable($this->order)['lines'][0]['qty'], 'la quantité demandée n’est plus proposée');

        $this->service()->accept($r, 'Merci de bien emballer le galet.');
        self::assertSame(ReturnRequest::ACCEPTED, $r->getStatus());
        self::assertSame('Retour accepté – commande '.$this->order->getReference(), self::getMailerMessage(\count(self::getMailerMessages()) - 1)?->getSubject());

        $this->service()->refund($r, true);
        self::assertSame(ReturnRequest::REFUNDED, $r->getStatus());
        self::assertSame(1, $r->getRefundId());
        self::assertSame(2000, $this->stripe->refunds[0]['amount']);
        self::assertSame(1, $this->stockOf($this->plain), 'pièce remise en vente');
        self::assertSame(OrderStatus::Delivered, $this->reload($this->order)->getStatus(), 'remboursement partiel : la commande reste livrée');
    }

    public function testPersonalizedItemIsRefused(): void
    {
        $this->expectException(ValidationFailedException::class);
        $this->service()->request($this->order, ['items' => [['index' => 1, 'qty' => 1]]], 'fr');
    }

    public function testTooLate(): void
    {
        $this->order->setDeliveredAt(new \DateTimeImmutable('-15 days'));
        $this->em->flush();

        $returnable = $this->service()->returnable($this->order);
        self::assertSame([], $returnable['lines'], 'rétractation terminée');
        self::assertCount(2, $returnable['damageLines'], 'un article abîmé peut encore être signalé');
        $this->expectException(ConflictHttpException::class);
        $this->service()->request($this->order, ['items' => [['index' => 0, 'qty' => 1]]], 'fr');
    }

    public function testDamageReportIncludesPersonalizedItemsAndNeedsADescription(): void
    {
        self::assertSame([0, 1], array_column($this->service()->returnable($this->order)['damageLines'], 'index'));

        $this->expectException(ValidationFailedException::class);
        $this->service()->request($this->order, ['kind' => 'damage', 'items' => [['index' => 1, 'qty' => 1]], 'reason' => ''], 'fr');
    }

    public function testDamageRefundWithoutReturn(): void
    {
        $r = $this->service()->request($this->order, ['kind' => 'damage', 'items' => [['index' => 1, 'qty' => 1]], 'reason' => 'Galet fendu en deux'], 'fr');
        self::assertTrue($r->isDamage());
        self::assertSame('Article abîmé – commande '.$this->order->getReference(), self::getMailerMessage(0)?->getSubject());

        $this->service()->refundWithoutReturn($r, 'Désolée !');
        self::assertSame(ReturnRequest::REFUNDED, $r->getStatus());
        self::assertSame(3000, $this->stripe->refunds[0]['amount']);
    }

    public function testDamageTooLate(): void
    {
        $this->order->setDeliveredAt(new \DateTimeImmutable('-31 days'));
        $this->em->flush();

        self::assertNull($this->service()->returnable($this->order));
    }

    public function testTooManyPhotos(): void
    {
        $file = static function (): \Symfony\Component\HttpFoundation\File\UploadedFile {
            $path = tempnam(sys_get_temp_dir(), 'ret');
            file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));

            return new \Symfony\Component\HttpFoundation\File\UploadedFile($path, 'photo.png', 'image/png', null, true);
        };

        $this->expectException(ValidationFailedException::class);
        $this->service()->request($this->order, ['kind' => 'damage', 'items' => [['index' => 0, 'qty' => 1]], 'reason' => 'Rayé'], 'fr',
            [$file(), $file(), $file(), $file()]);
    }

    public function testNotYetShipped(): void
    {
        $this->order->setStatus(OrderStatus::Paid)->setShippedAt(null)->setDeliveredAt(null);
        $this->em->flush();

        self::assertNull($this->service()->returnable($this->order));
    }

    public function testRefusalNeedsAReason(): void
    {
        $r = $this->service()->request($this->order, ['items' => [['index' => 0, 'qty' => 2]]], 'fr');

        $this->expectException(ValidationFailedException::class);
        $this->service()->refuse($r, '');
    }

    public function testCannotRefundBeforeAccepting(): void
    {
        $r = $this->service()->request($this->order, ['items' => [['index' => 0, 'qty' => 2]]], 'fr');

        $this->expectException(ConflictHttpException::class);
        $this->service()->refund($r, true);
    }

    private function service(): ReturnService
    {
        return static::getContainer()->get(ReturnService::class);
    }
}
