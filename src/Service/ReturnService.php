<?php

namespace App\Service;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\ReturnRequest;
use App\Repository\ReturnRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

// Droit de rétractation : le client demande le retour d'articles depuis « Mon compte » (14 jours après la livraison),
// l'atelier accepte (le client reçoit l'adresse de retour) ou refuse, puis rembourse à la réception du colis
// (remboursement partiel ou total, avec avoir, et remise en vente des pièces si on le souhaite).
// Exclus par la loi : les articles personnalisés et les ateliers (prestation de loisirs à date fixée).
final class ReturnService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReturnRequestRepository $returns,
        private readonly PaymentService $payments,
        private readonly StockService $stock,
        private readonly AppMailer $mailer,
        private readonly SiteContent $content,
        private readonly ImageOptimizer $optimizer,
        #[Autowire('%env(CONTACT_EMAIL)%')] private readonly string $shopEmail,
        #[Autowire('%env(API_PUBLIC_URL)%')] private readonly string $apiUrl,
        #[Autowire('%kernel.project_dir%/public/uploads/returns')] private readonly string $dir,
    ) {
    }

    private const MAX_PHOTOS = 3;
    private const MAX_BYTES = 8 * 1024 * 1024;
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /**
     * Ce que le client peut encore signaler, ou null si rien :
     * { until, lines } pour la rétractation (14 jours, articles non personnalisés) et
     * { damageUntil, damageLines } pour un article abîmé (30 jours, tous les articles). Quantités déjà remboursées ou demandées déduites.
     */
    public function returnable(Order $order, ?\DateTimeImmutable $now = null): ?array
    {
        $now ??= new \DateTimeImmutable();
        if ($order->isWorkshop() || $order->getPaidAt() === null || $order->getRefundedAt() !== null
            || !\in_array($order->getStatus(), [OrderStatus::Shipped, OrderStatus::Delivered], true)) {
            return null;
        }
        $taken = $order->getRefundedQtyByIndex();
        foreach ($this->returns->forOrder($order) as $r) {
            if ($r->isOpen()) {
                foreach ($r->getItems() as $i) {
                    $taken[$i['index']] = ($taken[$i['index']] ?? 0) + $i['qty'];
                }
            }
        }
        $withdrawal = $order->getWithdrawalDeadline();
        $damage = $order->getDamageDeadline();
        $lines = [];
        $damageLines = [];
        foreach ($order->getItems() as $index => $item) {
            $left = (int) $item['qty'] - ($taken[$index] ?? 0);
            if ($left <= 0) {
                continue;
            }
            $line = ['index' => $index, 'name' => (string) $item['name'], 'qty' => $left];
            if ($withdrawal !== null && $now <= $withdrawal && !Order::isPersonalized($item)) {
                $lines[] = $line;
            }
            if ($damage !== null && $now <= $damage) {
                $damageLines[] = $line;
            }
        }
        if ($lines === [] && $damageLines === []) {
            return null;
        }

        return [
            'until' => $lines === [] ? null : $withdrawal->format(\DATE_ATOM), 'lines' => $lines,
            'damageUntil' => $damageLines === [] ? null : $damage->format(\DATE_ATOM), 'damageLines' => $damageLines,
        ];
    }

    /**
     * Demande du client : { kind: withdrawal | damage, items: [{ index, qty }], reason } + photos (article abîmé, 3 au maximum).
     *
     * @param UploadedFile[] $photos
     */
    public function request(Order $order, array $d, string $lang, array $photos = []): ReturnRequest
    {
        $en = $lang === 'en';
        $kind = ($d['kind'] ?? null) === ReturnRequest::DAMAGE ? ReturnRequest::DAMAGE : ReturnRequest::WITHDRAWAL;
        $returnable = $this->returnable($order);
        $eligible = $returnable === null ? [] : ($kind === ReturnRequest::DAMAGE ? $returnable['damageLines'] : $returnable['lines']);
        if ($eligible === []) {
            throw new ConflictHttpException($kind === ReturnRequest::DAMAGE
                ? ($en ? 'The '.Order::DAMAGE_REPORT_DAYS.'-day period to report a damaged item online has ended. Please contact us.'
                    : 'Le délai de '.Order::DAMAGE_REPORT_DAYS.' jours pour signaler un article abîmé en ligne est dépassé. Contactez-nous.')
                : ($en ? 'This order can no longer be returned online (the '.Order::WITHDRAWAL_DAYS.'-day period has ended, or the items are not eligible). Please contact us.'
                    : 'Cette commande ne peut plus être retournée en ligne (délai de '.Order::WITHDRAWAL_DAYS.' jours dépassé, ou articles non concernés). Contactez-nous.'));
        }
        $allowed = array_column($eligible, 'qty', 'index');
        $lines = $order->getItems();
        $items = [];
        $errors = [];
        foreach (\is_array($d['items'] ?? null) ? $d['items'] : [] as $k => $line) {
            $index = \is_array($line) && is_numeric($line['index'] ?? null) ? (int) $line['index'] : -1;
            $qty = \is_array($line) && is_numeric($line['qty'] ?? null) ? (int) $line['qty'] : 0;
            if ($qty === 0) {
                continue;
            }
            if (!isset($allowed[$index]) || $qty < 0 || $qty > $allowed[$index]) {
                $errors["items.$k"] = $en ? 'This item cannot be returned in this quantity.' : 'Cet article ne peut pas être retourné dans cette quantité.';
                continue;
            }
            $items[] = ['index' => $index, 'qty' => $qty, 'name' => (string) $lines[$index]['name']];
        }
        if ($errors === [] && $items === []) {
            $errors['items'] = $en ? 'Choose at least one item.' : 'Choisissez au moins un article.';
        }
        $reason = trim((string) ($d['reason'] ?? ''));
        if (mb_strlen($reason) > 1000) {
            $errors['reason'] = $en ? '1,000 characters at most.' : '1 000 caractères au maximum.';
        } elseif ($kind === ReturnRequest::DAMAGE && $reason === '') {
            $errors['reason'] = $en ? 'Please describe the damage.' : 'Décrivez le dommage constaté.';
        }
        if ($kind === ReturnRequest::WITHDRAWAL) {
            $photos = []; // rétractation : aucune justification à fournir
        }
        $photoError = $this->checkPhotos($photos, $en);
        if ($photoError !== null) {
            $errors['photos'] = $photoError;
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        $request = new ReturnRequest($order, $items, $reason, $kind, $this->storePhotos($photos));
        $this->em->persist($request);
        $this->em->flush();
        $this->mailer->sendReturnRequested($request, $this->shopEmail);

        return $request;
    }

    /**
     * Article abîmé, dommage évident sur les photos : remboursement tout de suite, sans retour du colis
     * (renvoyer des morceaux de galet ne sert à personne). Les pièces ne sont pas remises en vente.
     */
    public function refundWithoutReturn(ReturnRequest $r, ?string $note, float|int|string $other = 0): void
    {
        $this->open($r);
        $r->decide(ReturnRequest::ACCEPTED, $note);
        $this->em->flush();
        $this->refund($r, false, $other);
    }

    private function checkPhotos(array $files, bool $en): ?string
    {
        if (\count($files) > self::MAX_PHOTOS) {
            return $en ? 'Three photos at most.' : 'Trois photos au maximum.';
        }
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                return $en ? 'A photo could not be sent. Try a lighter file.' : 'Une photo n’a pas pu être envoyée. Réessayez avec un fichier plus léger.';
            }
            if ($file->getSize() > self::MAX_BYTES) {
                return $en ? 'A photo is larger than 8 MB.' : 'Une photo dépasse 8 Mo.';
            }
            if (!isset(self::TYPES[(string) $file->getMimeType()])) {
                return $en ? 'Accepted formats: JPEG, PNG or WebP.' : 'Formats acceptés : JPEG, PNG ou WebP.';
            }
        }

        return null;
    }

    /**
     * Photos réenregistrées et réduites quand l'optimisation d'image est disponible (ce qui retire aussi les données de
     * localisation GPS), sinon copiées telles quelles. Noms aléatoires : adresses impossibles à deviner.
     *
     * @param UploadedFile[] $files
     * @return string[]
     */
    private function storePhotos(array $files): array
    {
        if ($files !== [] && !is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        $base = rtrim($this->apiUrl, '/').'/uploads/returns/';
        $urls = [];
        foreach ($files as $file) {
            $ext = self::TYPES[(string) $file->getMimeType()] ?? 'jpg';
            if ($this->optimizer->isAvailable()) {
                try {
                    $urls[] = $base.$this->optimizer->process($file->getPathname(), $this->dir, false)['name'];
                    continue;
                } catch (\Throwable) {
                }
            }
            $name = bin2hex(random_bytes(16)).'.'.$ext;
            $file->move($this->dir, $name);
            $urls[] = $base.$name;
        }

        return $urls;
    }

    /** Acceptée : le client reçoit l'adresse de retour (adresse légale du back-office) et le message éventuel */
    public function accept(ReturnRequest $r, ?string $note): void
    {
        $this->open($r);
        $r->decide(ReturnRequest::ACCEPTED, $note);
        $this->em->flush();
        $this->mailer->sendReturnDecision($r, $this->returnAddress());
    }

    public function refuse(ReturnRequest $r, ?string $note): void
    {
        $this->open($r);
        if (trim((string) $note) === '') {
            throw new ValidationFailedException(['note' => 'Expliquez au client pourquoi le retour est refusé.']);
        }
        $r->decide(ReturnRequest::REFUSED, $note);
        $this->em->flush();
        $this->mailer->sendReturnDecision($r, null);
    }

    /**
     * Colis reçu : remboursement des articles retournés (remboursement partiel, ou total si c'est tout ce qui reste),
     * avec l'avoir et l'e-mail habituels. $other : frais de port aller remboursés en plus (euros), si vous le souhaitez.
     */
    public function refund(ReturnRequest $r, bool $restock, float|int|string $other = 0): void
    {
        if ($r->getStatus() !== ReturnRequest::ACCEPTED) {
            throw new ConflictHttpException('Acceptez d’abord la demande, puis remboursez à la réception du colis.');
        }
        $order = $r->getOrder();
        $before = \count($order->getRefunds());
        $this->payments->refund($order, [
            'items' => array_map(static fn (array $i) => ['index' => $i['index'], 'qty' => $i['qty']], $r->getItems()),
            'other' => $other, 'reason' => $r->isDamage() ? 'Article abîmé' : 'Rétractation', 'restock' => $restock,
        ]);
        $refunds = $order->getRefunds();
        $r->markRefunded(\count($refunds) > $before ? (int) end($refunds)['id'] : 0);
        $this->em->flush();
        // Tout ce qui restait a été remboursé (remboursement total) : pour une commande déjà livrée, les pièces ne sont pas
        // remises en vente automatiquement ; ici elles sont revenues, donc on les remet en vente si demandé
        if ($restock && $order->getRefundedAt() !== null) {
            $this->stock->release($order);
        }
    }

    private function open(ReturnRequest $r): void
    {
        if ($r->getStatus() !== ReturnRequest::REQUESTED) {
            throw new ConflictHttpException('Cette demande a déjà été traitée.');
        }
    }

    /** Adresse de retour : nom et adresse de la rubrique « Mentions légales » du back-office */
    private function returnAddress(): ?string
    {
        $legal = $this->content->get()['legal'] ?? [];
        $address = trim((string) ($legal['address'] ?? ''));
        if ($address === '') {
            return null;
        }

        return trim(($legal['company'] ?? '') !== '' ? $legal['company']."\n".$address : $address);
    }
}
