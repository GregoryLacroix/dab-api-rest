<?php

namespace App\Service;

use App\Entity\GiftMessage;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\Poll;
use App\Entity\QuoteStatus;
use App\Repository\ContactMessageRepository;
use App\Repository\CustomerPhotoRepository;
use App\Repository\MonthlyPebbleRepository;
use App\Repository\PebbleSightingRepository;
use App\Repository\PollRepository;
use App\Repository\QuoteRequestRepository;
use App\Repository\ReturnRequestRepository;
use App\Repository\ReviewRepository;
use App\Repository\StockAlertRepository;
use App\Repository\WithdrawalDeclarationRepository;
use App\Repository\WorkshopRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Tableau de bord « À faire aujourd'hui » : tout ce qui attend une action dans le back-office, au même endroit.
 * Chaque tâche : { id, emoji, title, detail, count, to (page du back-office), tone (urgent | todo | info) }.
 */
final class AdminTodoService
{
    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    private const DAYS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SiteContent $content,
        private readonly ContactMessageRepository $messages,
        private readonly ReviewRepository $reviews,
        private readonly ReturnRequestRepository $returns,
        private readonly QuoteRequestRepository $quotes,
        private readonly StockAlertRepository $alerts,
        private readonly CustomerPhotoRepository $photos,
        private readonly PebbleSightingRepository $sightings,
        private readonly WithdrawalDeclarationRepository $withdrawals,
        private readonly MonthlyPebbleRepository $monthly,
        private readonly PollRepository $polls,
        private readonly WorkshopRepository $workshops,
    ) {
    }

    /** @return array{items: list<array<string, mixed>>, date: string} */
    public function today(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'));
        $on = fn (string $feature) => $this->content->isEnabled($feature);
        $items = [];
        $add = static function (array &$items, string $id, string $emoji, string $title, ?string $detail, int $count, string $to, string $tone): void {
            if ($count > 0) {
                $items[] = compact('id', 'emoji', 'title', 'detail', 'count', 'to', 'tone');
            }
        };

        // Rétractations : remboursement sous 14 jours (obligation légale) -> en premier
        $n = $this->withdrawals->countNew();
        $add($items, 'withdrawals', '↩️', $n > 1 ? "$n rétractations à traiter" : '1 rétractation à traiter', 'Remboursement sous 14 jours.', $n, '/admin/retractations', 'urgent');

        // Commandes payées à expédier (hors ateliers), avec la plus ancienne et les cartes de galet message à glisser
        $toShip = $this->em->createQueryBuilder()->select('o')->from(Order::class, 'o')
            ->where('o.status = :paid')->andWhere('o.workshop IS NULL')->setParameter('paid', OrderStatus::Paid->value)
            ->orderBy('o.paidAt', 'ASC')->getQuery()->getResult();
        if ($toShip !== []) {
            $oldest = $toShip[0]->getPaidAt() ?? $toShip[0]->getCreatedAt();
            $days = (int) $oldest->diff($now)->days;
            $gifts = $on('giftMessages') ? (int) $this->em->createQueryBuilder()->select('COUNT(m.id)')->from(GiftMessage::class, 'm')
                ->where('m.order IN (:o)')->setParameter('o', $toShip)->getQuery()->getSingleScalarResult() : 0;
            $detail = array_filter([
                $days >= 1 ? 'La plus ancienne attend depuis '.($days > 1 ? "$days jours" : '1 jour').'.' : null,
                $gifts > 0 ? ($gifts > 1 ? "$gifts cartes galet message à imprimer." : '1 carte galet message à imprimer.') : null,
            ]);
            $n = \count($toShip);
            $add($items, 'orders', '📦', $n > 1 ? "$n commandes à expédier" : '1 commande à expédier', $detail ? implode(' ', $detail) : null, $n, '/admin/commandes', $days >= 3 ? 'urgent' : 'todo');
        }

        $n = $this->quotes->count(['status' => QuoteStatus::New]);
        $add($items, 'quotes', '🖌️', $n > 1 ? "$n demandes de devis" : '1 demande de devis', 'À étudier et chiffrer.', $n, '/admin/devis', 'todo');
        $n = $this->returns->countNew();
        $add($items, 'returns', '📮', $n > 1 ? "$n demandes de retour" : '1 demande de retour', 'À accepter ou refuser.', $n, '/admin/retours', 'todo');
        $n = $this->messages->count(['isRead' => false]);
        $add($items, 'messages', '✉️', $n > 1 ? "$n messages non lus" : '1 message non lu', null, $n, '/admin/messages', 'todo');
        $n = $this->reviews->countPending();
        $add($items, 'reviews', '⭐', $n > 1 ? "$n avis à modérer" : '1 avis à modérer', null, $n, '/admin/avis', 'todo');
        $n = $this->photos->countPending();
        $add($items, 'photos', '📸', $n > 1 ? "$n photos de clients à valider" : '1 photo de client à valider', null, $n, '/admin/photos-clients', 'todo');
        $n = $this->sightings->countPendingPhotos();
        $add($items, 'travelers', '🧭', $n > 1 ? "$n photos de galets voyageurs à valider" : '1 photo de galet voyageur à valider', null, $n, '/admin/galets-voyageurs', 'todo');

        // Vote terminé dont le galet gagnant n'est pas encore relié à son produit (les votants attendent leur e-mail)
        if ($on('polls')) {
            foreach ($this->polls->closed($now, 3) as $poll) {
                if ($poll->getProduct() === null && $poll->getEndsAt() > $now->modify('-60 days')) {
                    $add($items, 'poll-'.$poll->getId(), '🗳️', 'Vote terminé : « '.$poll->getTitle().' »', 'Peignez le gagnant puis reliez-le à son produit pour prévenir les votants.', 1, '/admin/vote', 'todo');
                }
            }
        }

        // Galet du mois : mois en cours non programmé, ou mois prochain à préparer à partir du 20
        if ($on('monthlyPebble')) {
            $month = (int) $now->format('n');
            if ($this->monthly->forMonth($now->format('Y-m')) === null) {
                $add($items, 'monthly', '🌟', 'Pas de galet du mois en '.self::MONTHS[$month - 1], 'Programmez-en un pour animer l’accueil.', 1, '/admin/galet-du-mois', 'todo');
            } elseif ((int) $now->format('j') >= 20 && $this->monthly->forMonth($now->modify('first day of next month')->format('Y-m')) === null) {
                $add($items, 'monthly-next', '🌟', 'Galet du mois de '.self::MONTHS[$month % 12].' à programmer', 'Il prendra la place de l’actuel le 1er du mois.', 1, '/admin/galet-du-mois', 'info');
            }
        }

        // Ateliers dans les 7 jours (rappel, avec le nombre d'inscrits)
        if ($on('workshops')) {
            foreach ($this->workshops->upcoming() as $w) {
                $at = $w->getStartsAt()->setTimezone(new \DateTimeZone('Europe/Paris'));
                if ($at > $now && $at <= $now->modify('+7 days')) {
                    $when = self::DAYS[(int) $at->format('w')].' '.$at->format('j').' '.self::MONTHS[(int) $at->format('n') - 1].' à '.$at->format('G\hi');
                    $add($items, 'workshop-'.$w->getId(), '🎨', 'Atelier « '.$w->getTitle().' » '.$when, $w->getBooked().' inscrit'.($w->getBooked() > 1 ? 's' : '').' sur '.$w->getCapacity().'.', 1, '/admin/ateliers', 'info');
                }
            }
        }

        $n = $this->alerts->countProducts();
        $add($items, 'stock', '🔔', $n > 1 ? "$n produits épuisés attendus par des clients" : '1 produit épuisé attendu par des clients', 'Un réassort préviendra les personnes inscrites.', $n, '/admin/alertes-stock', 'info');

        // Réglages du site à vérifier
        $c = $this->content->get();
        if (!empty($c['comingSoon']['enabled'])) {
            $add($items, 'coming-soon', '🚧', 'Le site est en mode « Bientôt disponible »', 'Les visiteurs ne voient que la page d’attente.', 1, '/admin/bientot', 'info');
        }
        $legal = $c['legal'] ?? [];
        $labels = ['company' => 'raison sociale', 'siret' => 'SIRET', 'address' => 'adresse', 'host' => 'hébergeur', 'mediator' => 'médiateur'];
        $missing = array_values(array_map(static fn (string $k) => $labels[$k], array_filter(array_keys($labels), static fn (string $k) => trim((string) ($legal[$k] ?? '')) === '')));
        $add($items, 'legal', '⚖️', 'Mentions légales à compléter', 'Manque : '.implode(', ', $missing).'.', \count($missing) > 0 ? 1 : 0,
            '/admin/contenu#content-informations-legales-mentions-legales-confidentialite-cgv', 'info');

        return ['items' => $items, 'date' => $now->format(\DATE_ATOM)];
    }
}
