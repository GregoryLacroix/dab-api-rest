<?php

namespace App\Tests\Integration;

use App\Entity\CustomerPhoto;
use App\Entity\Order;
use App\Entity\Product;
use App\Entity\OrderStatus;
use App\Entity\User;
use App\Service\CustomerPhotoService;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

// « Vos galets chez vous » : réservé aux acheteurs, accord de publication obligatoire, visible seulement après validation.
final class CustomerPhotoTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
    }

    public function testOnlyBuyersCanShareAndPhotosWaitForApproval(): void
    {
        $service = static::getContainer()->get(CustomerPhotoService::class);
        $marie = $this->customer('marie@example.test');

        try {
            $service->submit($marie, ['consent' => '1'], $this->png(), 'fr');
            self::fail('Photo acceptée sans commande');
        } catch (AccessDeniedHttpException) {
        }

        $galet = $this->product('Galet renard', 2500, 3, 200);
        $order = $this->paidOrder($marie, $galet);
        self::assertSame(OrderStatus::Paid, $order->getStatus());

        try {
            $service->submit($marie, ['productId' => $galet->getId()], $this->png(), 'fr');
            self::fail('Photo acceptée sans accord de publication');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('consent', $e->violations);
        }

        $photo = $service->submit($marie, ['productId' => $galet->getId(), 'caption' => 'Sur ma cheminée !', 'consent' => '1'], $this->png(), 'fr');
        self::assertSame(CustomerPhoto::PENDING, $photo->getStatus());
        self::assertSame('Marie D.', $photo->getDisplayName());

        $content = static::getContainer()->get(SiteContent::class);
        $content->update(['features' => ['quotes' => true, 'agenda' => false, 'blog' => false, 'customerPhotos' => true]]);
        $repo = $this->em->getRepository(CustomerPhoto::class);
        self::assertCount(0, $repo->approved()->getQuery()->getResult(), 'pas visible avant validation');

        $service->moderate($photo, CustomerPhoto::APPROVED);
        self::assertCount(1, $repo->approved($galet->getId())->getQuery()->getResult());

        $service->deleteForUser($marie);
        self::assertSame(0, $repo->count([]));
    }

    private function customer(string $email): User
    {
        $user = (new User())->setEmail($email)->setName('Marie Durand')->setVerified(true)->setPassword('hash');
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function paidOrder(User $user, Product $product): Order
    {
        $order = (new Order())->setCustomer($user->getName(), $user->getEmail())->setTotalCents(2500)
            ->setItems([['productId' => $product->getId(), 'name' => $product->getName(), 'price' => 25, 'qty' => 1]])
            ->setStripeSessionId('cs_photo')->setPaymentIntentId('pi_photo')->setPaidAt(new \DateTimeImmutable('-2 days'))->setStatus(OrderStatus::Paid);
        $this->em->persist($order);
        $this->em->flush();

        return $order;
    }

    private function png(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'photo');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));

        return new UploadedFile($path, 'photo.png', 'image/png', null, true);
    }
}
