<?php

namespace App\Service;

use App\Dto\PlacedOrder;
use App\Entity\Money;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\User;
use App\Entity\Workshop;
use App\Entity\WorkshopWaitlist;
use App\Repository\OrderRepository;
use App\Repository\WorkshopRepository;
use App\Repository\WorkshopWaitlistRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

// Ateliers de peinture : réservation (une commande rattachée à la session, payée par Stripe), annulation par le client jusqu'à
// 48 h avant, liste d'attente, et gestion des sessions dans le back-office (création, modification, annulation avec remboursement).
final class WorkshopService
{
    public const MAX_SEATS = 10; // par réservation

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly WorkshopRepository $workshops,
        private readonly WorkshopWaitlistRepository $waitlist,
        private readonly OrderRepository $orders,
        private readonly StripeGateway $stripe,
        private readonly StockService $stock,
        private readonly PaymentService $payments,
        private readonly AppMailer $mailer,
        private readonly WorkshopWaitlistNotifier $notifier,
        private readonly LoggerInterface $logger,
    ) {
    }

    // ---- Réservation (site public) ----------------------------------------------------------------------------------------

    /**
     * $d = { customer: { name, email, phone? }, adults, children, acceptTerms }.
     * Les places sont prises tout de suite (rendues si le paiement n'aboutit pas, comme le stock des pièces uniques).
     */
    public function book(Workshop $workshop, array $d, ?User $user, string $lang): PlacedOrder
    {
        $en = $lang === 'en';
        $c = \is_array($d['customer'] ?? null) ? $d['customer'] : [];
        $name = \is_string($c['name'] ?? null) ? trim($c['name']) : '';
        $email = \is_string($c['email'] ?? null) ? mb_strtolower(trim($c['email'])) : '';
        $phone = \is_string($c['phone'] ?? null) ? trim($c['phone']) : '';
        $adults = is_numeric($d['adults'] ?? null) ? (int) $d['adults'] : 0;
        $children = is_numeric($d['children'] ?? null) ? (int) $d['children'] : 0;

        $errors = [];
        if ($name === '' || mb_strlen($name) > 120) {
            $errors['customer.name'] = $en ? 'Please enter your first and last name.' : 'Saisissez votre prénom et votre nom.';
        }
        if (!filter_var($email, \FILTER_VALIDATE_EMAIL) || \strlen($email) > 180) {
            $errors['customer.email'] = $en ? 'Please enter a valid e-mail address.' : 'Saisissez une adresse e-mail valide.';
        }
        if (mb_strlen($phone) > 30) {
            $errors['customer.phone'] = $en ? 'Phone number too long.' : 'Numéro de téléphone trop long.';
        }
        if ($adults < 0 || $children < 0 || $adults + $children < 1) {
            $errors['adults'] = $en ? 'Choose at least one seat.' : 'Choisissez au moins une place.';
        } elseif ($adults + $children > self::MAX_SEATS) {
            $errors['adults'] = $en ? 'At most '.self::MAX_SEATS.' seats per booking: for a group, contact us.' : 'Au plus '.self::MAX_SEATS.' places par réservation : pour un groupe, contactez-nous.';
        }
        if ($children > 0 && $workshop->getChildPriceCents() === null) {
            $errors['children'] = $en ? 'This session has no child rate.' : 'Cette session n’a pas de tarif enfant.';
        }
        if (!filter_var($d['acceptTerms'] ?? false, \FILTER_VALIDATE_BOOLEAN)) {
            $errors['acceptTerms'] = $en ? 'Please accept the terms and conditions.' : 'Veuillez accepter les conditions générales de vente.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        if (!$workshop->isBookable()) {
            throw new ConflictHttpException($en ? 'This session can no longer be booked.' : 'Cette session n’est plus réservable.');
        }

        $summary = ucfirst($workshop->whenLabel($lang)).' – '.$workshop->getPlaceName().', '.$workshop->getAddress();
        $items = [];
        $title = $workshop->getTitle();
        if ($adults > 0) {
            $items[] = ['workshopId' => $workshop->getId(), 'kind' => 'adult', 'name' => 'Atelier « '.$title.' » – adulte', 'nameEn' => 'Workshop “'.$title.'” – adult',
                'price' => Money::fromCents($workshop->getPriceCents()), 'qty' => $adults, 'custom' => ['summary' => $summary]];
        }
        if ($children > 0) {
            $items[] = ['workshopId' => $workshop->getId(), 'kind' => 'child', 'name' => 'Atelier « '.$title.' » – enfant', 'nameEn' => 'Workshop “'.$title.'” – child',
                'price' => Money::fromCents((int) $workshop->getChildPriceCents()), 'qty' => $children, 'custom' => ['summary' => $summary]];
        }
        $total = $adults * $workshop->getPriceCents() + $children * (int) $workshop->getChildPriceCents();
        $order = (new Order())->setCustomer($name, $email)->setItems($items)->setTotalCents($total)->setUser($user)
            ->setWorkshop($workshop)->setReminderConsent(false, $lang)->setPhone($phone !== '' ? $phone : null);

        // Places + commande dans UNE transaction : tout ou rien
        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            if (!$this->workshops->reserveSeats($workshop, $adults + $children)) {
                throw new ConflictHttpException($en
                    ? 'Sorry, there are not enough seats left for this session. You can join the waiting list.'
                    : 'Désolé, il ne reste plus assez de places pour cette session. Vous pouvez vous inscrire sur la liste d’attente.');
            }
            $this->em->persist($order);
            $this->em->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        if (!$this->stripe->isEnabled()) {
            $this->mailer->sendOrderConfirmation($order);

            return new PlacedOrder($order);
        }
        try {
            $session = $this->stripe->createCheckoutSession($order, $lang);
        } catch (\Throwable $e) {
            $this->logger->error('Stripe : page de paiement impossible à créer ('.$e->getMessage().')', ['order' => $order->getReference()]);
            $order->setStatus(OrderStatus::Cancelled);
            $this->em->flush();
            $this->stock->release($order); // les places redeviennent libres
            throw new ServiceUnavailableHttpException(30, $en
                ? 'Online payment is temporarily unavailable. Please try again in a few moments.'
                : 'Le paiement en ligne est momentanément indisponible. Réessayez dans quelques instants.');
        }
        $order->setStripeSessionId($session['id']);
        $this->em->flush();

        return new PlacedOrder($order, $session['url']);
    }

    /** Liste d'attente d'une session complète : { name, email, seats } */
    public function joinWaitlist(Workshop $workshop, array $d, string $lang): void
    {
        $en = $lang === 'en';
        $name = \is_string($d['name'] ?? null) ? trim($d['name']) : '';
        $email = \is_string($d['email'] ?? null) ? mb_strtolower(trim($d['email'])) : '';
        $seats = is_numeric($d['seats'] ?? null) ? (int) $d['seats'] : 1;
        $errors = [];
        if ($name === '' || mb_strlen($name) > 120) {
            $errors['name'] = $en ? 'Please enter your first and last name.' : 'Saisissez votre prénom et votre nom.';
        }
        if (!filter_var($email, \FILTER_VALIDATE_EMAIL) || \strlen($email) > 180) {
            $errors['email'] = $en ? 'Please enter a valid e-mail address.' : 'Saisissez une adresse e-mail valide.';
        }
        if ($seats < 1 || $seats > self::MAX_SEATS) {
            $errors['seats'] = $en ? 'Between 1 and '.self::MAX_SEATS.' seats.' : 'Entre 1 et '.self::MAX_SEATS.' places.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        if (!$workshop->isBookable()) {
            throw new ConflictHttpException($en ? 'This session can no longer be booked.' : 'Cette session n’est plus réservable.');
        }
        // Déjà inscrit(e) : on met simplement à jour le nombre de places (et on remet en attente)
        $existing = $this->waitlist->findOneBy(['workshop' => $workshop, 'email' => $email]);
        if ($existing !== null) {
            $this->em->remove($existing);
            $this->em->flush();
        }
        $this->em->persist(new WorkshopWaitlist($workshop, $name, $email, $seats, $lang));
        $this->em->flush();
    }

    /** Annulation par le client, jusqu'à 48 h avant : remboursement total, places rendues (et liste d'attente prévenue). */
    public function cancelByCustomer(Order $order, string $lang): void
    {
        if (!$order->isCancellableByCustomer()) {
            throw new ConflictHttpException($lang === 'en'
                ? 'This booking can no longer be cancelled online (less than '.Workshop::CANCEL_HOURS.' hours before the workshop). Please contact us.'
                : 'Cette réservation ne peut plus être annulée en ligne (moins de '.Workshop::CANCEL_HOURS.' h avant l’atelier). Contactez-nous.');
        }
        $this->payments->refund($order);
    }

    // ---- Back-office --------------------------------------------------------------------------------------------------

    /** Création / modification d'une session : valeurs vérifiées ici (dates en heure de Paris) */
    public function save(Workshop $w, array $d): Workshop
    {
        $errors = [];
        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 120) {
            $errors['title'] = 'Titre obligatoire (120 caractères au maximum).';
        }
        $description = trim((string) ($d['description'] ?? ''));
        if (mb_strlen($description) > 5000) {
            $errors['description'] = '5 000 caractères au maximum.';
        }
        $startsAt = null;
        $raw = (string) ($d['startsAt'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $raw)) {
            // « 2027-01-10T14:00 » (champ date et heure du navigateur) = heure de Paris
            $startsAt = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', substr($raw, 0, 16), new \DateTimeZone(Workshop::TZ)) ?: null;
        }
        if ($startsAt === null) {
            $errors['startsAt'] = 'Date et heure obligatoires.';
        }
        $duration = (int) ($d['durationMinutes'] ?? 0);
        if ($duration < 15 || $duration > 600) {
            $errors['durationMinutes'] = 'Entre 15 minutes et 10 heures.';
        }
        $placeName = trim((string) ($d['placeName'] ?? ''));
        if ($placeName === '' || mb_strlen($placeName) > 120) {
            $errors['placeName'] = 'Nom du lieu obligatoire.';
        }
        $address = trim((string) ($d['address'] ?? ''));
        if ($address === '' || mb_strlen($address) > 255) {
            $errors['address'] = 'Adresse obligatoire.';
        }
        $capacity = (int) ($d['capacity'] ?? 0);
        if ($capacity < 1 || $capacity > 200) {
            $errors['capacity'] = 'Entre 1 et 200 places.';
        } elseif ($capacity < $w->getBooked()) {
            $errors['capacity'] = $w->getBooked().' places sont déjà réservées : impossible de descendre en dessous.';
        }
        $price = is_numeric($d['price'] ?? null) ? Money::toCents($d['price']) : -1;
        if ($price < 100) {
            $errors['price'] = 'Prix adulte : 1 € au minimum.';
        }
        $childPrice = null;
        if (($d['childPrice'] ?? null) !== null && $d['childPrice'] !== '') {
            $childPrice = is_numeric($d['childPrice']) ? Money::toCents($d['childPrice']) : -1;
            if ($childPrice < 100) {
                $errors['childPrice'] = 'Prix enfant : 1 € au minimum (laissez vide s’il n’y a pas de tarif enfant).';
            }
        }
        $childNote = trim((string) ($d['childNote'] ?? ''));
        if (mb_strlen($childNote) > 160) {
            $errors['childNote'] = '160 caractères au maximum.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        $w->setTitle($title)->setDescription($description)->setStartsAt($startsAt)->setDurationMinutes($duration)
            ->setPlaceName($placeName)->setAddress($address)->setCapacity($capacity)->setPriceCents($price)
            ->setChildPriceCents($childPrice)->setChildNote($childNote)
            ->setPublished(filter_var($d['published'] ?? true, \FILTER_VALIDATE_BOOLEAN) && $w->getCancelledAt() === null);
        $this->em->persist($w);
        $this->em->flush();
        $this->notifyWaitlistIfRoom($w); // capacité augmentée : la liste d'attente est prévenue

        return $w;
    }

    public function delete(Workshop $w): void
    {
        if ($this->orders->count(['workshop' => $w]) > 0) {
            throw new ConflictHttpException('Cette session a des réservations : annulez-la plutôt (les participants sont remboursés).');
        }
        $this->em->remove($w);
        $this->em->flush();
    }

    /**
     * Annulation de la session par l'atelier : chaque réservation payée est remboursée (avec son avoir et l'e-mail),
     * les réservations en attente de paiement sont annulées.
     *
     * @return array{refunded: int, failed: list<string>}
     */
    public function cancelSession(Workshop $w): array
    {
        $w->cancel();
        $this->em->flush();
        $refunded = 0;
        $failed = [];
        foreach ($this->orders->findBy(['workshop' => $w]) as $order) {
            if ($order->getStatus() === OrderStatus::Pending && $order->getPaidAt() === null) {
                if ($this->orders->transition($order, OrderStatus::Pending, OrderStatus::Cancelled)) {
                    $this->em->refresh($order);
                    $this->stock->release($order);
                }
                continue;
            }
            if ($order->getPaidAt() === null || $order->getRefundableCents() === 0) {
                continue;
            }
            try {
                $this->payments->refund($order);
                ++$refunded;
            } catch (\Throwable $e) {
                $this->logger->error('Annulation d’atelier : remboursement impossible ('.$e->getMessage().')', ['order' => $order->getReference()]);
                $failed[] = $order->getReference();
            }
        }

        return ['refunded' => $refunded, 'failed' => $failed];
    }

    /** Participants d'une session (réservations non annulées) et liste d'attente */
    public function participants(Workshop $w): array
    {
        $rows = [];
        foreach ($this->orders->findBy(['workshop' => $w], ['id' => 'ASC']) as $o) {
            $seats = ['adult' => 0, 'child' => 0];
            foreach ($o->getItems() as $i) {
                $seats[$i['kind'] ?? 'adult'] = ($seats[$i['kind'] ?? 'adult'] ?? 0) + (int) $i['qty'];
            }
            $rows[] = [
                'order' => $o->getReference(), 'name' => $o->getCustomerName(), 'email' => $o->getCustomerEmail(), 'phone' => $o->getPhone(),
                'adults' => $seats['adult'], 'children' => $seats['child'], 'status' => $o->getStatus()->value,
                'paid' => $o->getPaidAt() !== null, 'refunded' => $o->getRefundedAt() !== null, 'total' => Money::fromCents($o->getTotalCents()),
            ];
        }

        return ['bookings' => $rows, 'waitlist' => array_map(fn (WorkshopWaitlist $l) => $l->toArray(), $this->waitlist->forWorkshop($w))];
    }

    private function notifyWaitlistIfRoom(Workshop $w): void
    {
        if ($w->getSeatsLeft() > 0 && $this->waitlist->countWaiting($w) > 0) {
            $this->notifier->notify($w);
        }
    }
}
