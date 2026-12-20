<?php

namespace App\Service;

use App\Entity\CustomerPhoto;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\Review;
use App\Entity\User;
use App\Repository\CustomerPhotoRepository;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

// « Vos galets chez vous » : envoi des photos par les clients (acheteurs vérifiés), modération, suppression des fichiers
final class CustomerPhotoService
{
    private const MAX_BYTES = 8 * 1024 * 1024;
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const MAX_PENDING = 5; // photos en attente de validation par client

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CustomerPhotoRepository $photos,
        private readonly OrderRepository $orders,
        private readonly ProductRepository $products,
        private readonly ImageOptimizer $optimizer,
        private readonly AppMailer $mailer,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(CONTACT_EMAIL)%')] private readonly string $shopEmail,
        #[Autowire('%env(API_PUBLIC_URL)%')] private readonly string $apiUrl,
        #[Autowire('%kernel.project_dir%/public/uploads/customer-photos')] private readonly string $dir,
    ) {
    }

    /**
     * Produits achetés par ce client (commandes payées), pour le choix « quel galet est sur la photo ? ».
     *
     * @return list<array{id: int, name: string}>
     */
    public function purchasedProducts(User $user): array
    {
        $out = [];
        foreach ($this->orders->findForPerson($user) as $order) {
            /** @var Order $order */
            if (!\in_array($order->getStatus(), [OrderStatus::Paid, OrderStatus::Shipped, OrderStatus::Delivered], true)) {
                continue;
            }
            foreach ($order->getItems() as $item) {
                $id = (int) ($item['productId'] ?? 0);
                if ($id > 0) {
                    $out[$id] ??= ['id' => $id, 'name' => (string) $item['name']];
                }
            }
        }

        return array_values($out);
    }

    /** Envoi d'une photo : { caption?, productId? } + fichier ; « consent » obligatoire (accord de publication). */
    public function submit(User $user, array $d, ?UploadedFile $file, string $lang): CustomerPhoto
    {
        $en = $lang === 'en';
        $bought = $this->purchasedProducts($user);
        if ($bought === []) {
            throw new AccessDeniedHttpException($en ? 'Photos can be shared by customers who have placed an order.' : 'Les photos peuvent être partagées par les clients ayant passé commande.');
        }
        $pending = \count(array_filter($this->photos->forUser($user), static fn (CustomerPhoto $p) => $p->getStatus() === CustomerPhoto::PENDING));
        if ($pending >= self::MAX_PENDING) {
            throw new ConflictHttpException($en ? 'You already have photos waiting for approval: please wait a little.' : 'Vous avez déjà des photos en attente de validation : patientez un peu.');
        }
        $errors = [];
        $caption = trim(\is_string($d['caption'] ?? null) ? $d['caption'] : '');
        if (mb_strlen($caption) > 300) {
            $errors['caption'] = $en ? '300 characters at most.' : '300 caractères au maximum.';
        }
        $product = null;
        if (is_numeric($d['productId'] ?? null) && (int) $d['productId'] > 0) {
            if (!\in_array((int) $d['productId'], array_column($bought, 'id'), true) || ($product = $this->products->find((int) $d['productId'])) === null) {
                $errors['productId'] = $en ? 'Choose one of the pebbles you bought.' : 'Choisissez l’un des galets que vous avez achetés.';
            }
        }
        if (!\in_array($d['consent'] ?? null, [true, 'true', '1', 1, 'on'], true)) {
            $errors['consent'] = $en ? 'Please agree to the publication of your photo.' : 'Merci d’accepter la publication de votre photo.';
        }
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            $errors['photo'] = $en ? 'Choose a photo (a lighter file if it failed).' : 'Choisissez une photo (un fichier plus léger si l’envoi a échoué).';
        } elseif ($file->getSize() > self::MAX_BYTES) {
            $errors['photo'] = $en ? 'The photo is larger than 8 MB.' : 'La photo dépasse 8 Mo.';
        } elseif (!isset(self::TYPES[(string) $file->getMimeType()])) {
            $errors['photo'] = $en ? 'Accepted formats: JPEG, PNG or WebP.' : 'Formats acceptés : JPEG, PNG ou WebP.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        $name = $this->store($file);
        $photo = new CustomerPhoto($user, $product, Review::displayName($user->getName()), $caption === '' ? null : $caption,
            rtrim($this->apiUrl, '/').'/uploads/customer-photos/'.$name, $name, $lang);
        $this->em->persist($photo);
        $this->em->flush();
        $this->mailer->sendCustomerPhotoNotification($photo, $this->shopEmail);

        return $photo;
    }

    /** Validation ou refus (back-office) ; le client est remercié quand sa photo est mise en ligne. */
    public function moderate(CustomerPhoto $photo, string $status): void
    {
        $first = $status === CustomerPhoto::APPROVED && $photo->getStatus() !== CustomerPhoto::APPROVED && $photo->getModeratedAtForMail() === null;
        $photo->moderate($status);
        $this->em->flush();
        if ($first && $photo->getUser() !== null) {
            $this->mailer->sendCustomerPhotoApproved($photo);
        }
    }

    /** Réponse de l'artiste (vide = effacée) ; le client est prévenu par e-mail à la première réponse sur une photo en ligne */
    public function reply(CustomerPhoto $photo, mixed $text): void
    {
        $text = \is_string($text) ? trim($text) : '';
        if (mb_strlen($text) > 500) {
            throw new ValidationFailedException(['reply' => '500 caractères au maximum.']);
        }
        $first = $text !== '' && $photo->getRepliedAt() === null;
        $photo->setReply($text === '' ? null : $text);
        $this->em->flush();
        if ($first && $photo->getStatus() === CustomerPhoto::APPROVED && $photo->getUser() !== null) {
            $this->mailer->sendCustomerPhotoReply($photo);
        }
    }

    public function delete(CustomerPhoto $photo): void
    {
        $path = $this->dir.'/'.basename($photo->getFile());
        $this->em->remove($photo);
        $this->em->flush();
        if ($photo->getFile() !== '' && is_file($path)) {
            @unlink($path);
        }
    }

    /** Suppression du compte : ses photos disparaissent aussi (RGPD). */
    public function deleteForUser(User $user): void
    {
        foreach ($this->photos->forUser($user) as $photo) {
            $this->delete($photo);
        }
    }

    /**
     * Photo réenregistrée et réduite si possible (ce qui retire aussi la position GPS), sinon copiée. Nom aléatoire.
     */
    private function store(UploadedFile $file): string
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        if ($this->optimizer->isAvailable()) {
            try {
                return $this->optimizer->process($file->getPathname(), $this->dir, false)['name'];
            } catch (\Throwable $e) {
                $this->logger->warning('Photo client : optimisation impossible ('.$e->getMessage().'), copie telle quelle.');
            }
        }
        $name = bin2hex(random_bytes(16)).'.'.(self::TYPES[(string) $file->getMimeType()] ?? 'jpg');
        $file->move($this->dir, $name);

        return $name;
    }
}
