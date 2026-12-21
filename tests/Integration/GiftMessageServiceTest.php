<?php

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Repository\GiftMessageRepository;
use App\Service\GiftMessageService;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Galet message : lien signé de l'acheteur, rédaction jusqu'à l'expédition, page du destinataire, purge
final class GiftMessageServiceTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    private function paidOrder(): Order
    {
        $order = (new Order())->setCustomer('Marie Durand', 'marie@example.test')->setTotalCents(2500)
            ->setItems([['productId' => 1, 'name' => 'Galet renard', 'price' => 25, 'qty' => 1]])
            ->setStripeSessionId('cs_gift')->setPaymentIntentId('pi_gift')->setPaidAt(new \DateTimeImmutable())->setStatus(OrderStatus::Paid);
        $this->em->persist($order);
        $this->em->flush();

        return $order;
    }

    public function testComposeLifecycle(): void
    {
        $service = static::getContainer()->get(GiftMessageService::class);
        $order = $this->paidOrder();
        $ref = $order->getReference();
        $key = $service->editKey($order);

        self::assertNull($service->composePath($order), 'option désactivée : pas de lien');
        static::getContainer()->get(SiteContent::class)->update(['features' => ['giftMessages' => true]]);

        self::assertSame($order->getId(), $service->orderFor($ref, $key)?->getId());
        self::assertNull($service->orderFor($ref, str_repeat('0', 32)), 'mauvaise clé : refusée');
        self::assertSame('/message/ecrire/'.$ref.'/'.$key, $service->composePath($order));
        self::assertSame('Marie', $service->composeView($order)['defaultFromName']);

        try {
            $service->save($order, ['fromName' => 'Marie', 'text' => '   '], null);
            self::fail('un message vide est refusé');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('text', $e->violations);
        }

        $message = $service->save($order, ['fromName' => 'Marie', 'toName' => 'Léo', 'text' => 'Joyeux anniversaire !'], null);
        $service->save($order, ['fromName' => 'Marie', 'text' => 'Joyeux anniversaire, Léo !'], null);
        self::assertCount(1, static::getContainer()->get(GiftMessageRepository::class)->findAll(), 'un seul message par commande');

        self::assertSame('Joyeux anniversaire, Léo !', $service->open($message->getToken())?->getText());
        self::assertNull($message->getOpenedAt(), 'ouverture avant l’expédition : un essai, non comptée');

        $order->setShippedAt(new \DateTimeImmutable());
        $this->em->flush();
        self::assertSame('locked', $service->state($order));
        self::assertNull($service->composePath($order), 'colis parti : plus d’invitation');
        try {
            $service->save($order, ['fromName' => 'Marie', 'text' => 'Trop tard'], null);
            self::fail('colis parti : le message ne change plus');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('message', $e->violations);
        }

        static::getContainer()->get(SiteContent::class)->update(['features' => ['giftMessages' => false]]);
        self::assertNotNull($service->open($message->getToken())?->getOpenedAt(), 'option coupée : la carte déjà livrée fonctionne toujours');

        self::assertSame(0, $service->purge(new \DateTimeImmutable('-1 day')));
        self::assertSame(1, $service->purge(new \DateTimeImmutable('+1 day')));
        self::assertNull($service->byToken($message->getToken()), 'fin de conservation : message supprimé');
    }

    public function testWorkshopAndUnpaidOrdersAreNotEligible(): void
    {
        static::getContainer()->get(SiteContent::class)->update(['features' => ['giftMessages' => true]]);
        $service = static::getContainer()->get(GiftMessageService::class);
        $order = $this->paidOrder()->setPaidAt(null);
        self::assertSame('closed', $service->state($order));
        self::assertNull($service->composePath($order));
    }
}
