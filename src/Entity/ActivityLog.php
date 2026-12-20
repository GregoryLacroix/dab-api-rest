<?php

namespace App\Entity;

use App\Repository\ActivityLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Journal d'activité du back-office : une ligne par action d'un administrateur (remboursement, prix modifié, devis envoyé…)
 * et par connexion au back-office. Pas de clé étrangère vers user : la trace reste si le compte est supprimé.
 * Écrit par ActivityLogger, purgé au bout de 12 mois (app:purge-data).
 */
#[ORM\Entity(repositoryClass: ActivityLogRepository::class)]
#[ORM\Table(name: 'activity_log')]
#[ORM\Index(columns: ['created_at'], name: 'idx_activity_created')]
#[ORM\Index(columns: ['action'], name: 'idx_activity_action')]
class ActivityLog
{
    // Actions enregistrées : nom de route (ou d'événement) => [rubrique, libellé]
    public const ACTIONS = [
        // Connexions
        'admin_login' => ['security', 'Connexion au back-office'],
        'admin_login_failed' => ['security', 'Échec de connexion (mot de passe incorrect)'],
        'admin_2fa_failed' => ['security', 'Échec de connexion (code de double authentification incorrect)'],
        'api_2fa_enable' => ['security', 'Double authentification activée'],
        'api_2fa_disable' => ['security', 'Double authentification désactivée'],
        'api_2fa_recovery' => ['security', 'Nouveaux codes de secours générés'],
        'api_admin_accounting' => ['security', 'Export comptable téléchargé'],
        // Commandes et retours
        'api_orders_status' => ['orders', 'Statut de commande modifié'],
        'api_orders_refund' => ['orders', 'Commande remboursée'],
        'api_admin_returns_accept' => ['orders', 'Retour accepté'],
        'api_admin_returns_refuse' => ['orders', 'Retour refusé'],
        'api_admin_returns_refund' => ['orders', 'Retour remboursé'],
        'api_admin_returns_refund_direct' => ['orders', 'Article abîmé remboursé sans retour'],
        // Catalogue
        'api_products_create' => ['catalog', 'Produit créé'],
        'api_products_update' => ['catalog', 'Produit modifié'],
        'api_products_delete' => ['catalog', 'Produit supprimé'],
        'api_categories_create' => ['catalog', 'Catégorie créée'],
        'api_categories_update' => ['catalog', 'Catégorie modifiée'],
        'api_categories_delete' => ['catalog', 'Catégorie supprimée'],
        'api_slider_update' => ['catalog', 'Slider de l’accueil modifié'],
        // Devis et ateliers
        'api_quotes_update' => ['quotes', 'Devis modifié'],
        'api_quotes_send' => ['quotes', 'Devis envoyé au client'],
        'api_quotes_request_balance' => ['quotes', 'Solde de fresque demandé'],
        'api_quotes_delete' => ['quotes', 'Demande de devis supprimée'],
        'api_admin_workshops_create' => ['quotes', 'Atelier créé'],
        'api_admin_workshops_update' => ['quotes', 'Atelier modifié'],
        'api_admin_workshops_cancel' => ['quotes', 'Atelier annulé'],
        'api_admin_workshops_delete' => ['quotes', 'Atelier supprimé'],
        // Promotions et newsletter
        'api_promo_create' => ['marketing', 'Code promo créé'],
        'api_promo_update' => ['marketing', 'Code promo modifié'],
        'api_promo_delete' => ['marketing', 'Code promo supprimé'],
        'api_gift_admin_update' => ['marketing', 'Carte cadeau modifiée'],
        'api_newsletter_campaign_create' => ['marketing', 'Newsletter programmée ou envoyée'],
        'api_newsletter_campaign_cancel' => ['marketing', 'Newsletter annulée'],
        'api_newsletter_subscriber_delete' => ['marketing', 'Abonné à la newsletter supprimé'],
        // Contenu du site
        'api_content_update' => ['content', 'Contenu du site modifié'],
        'api_content_reset' => ['content', 'Textes d’origine du site rétablis'],
        'api_shipping_admin_put' => ['content', 'Frais de livraison modifiés'],
        'api_faq_create' => ['content', 'Question de FAQ ajoutée'],
        'api_faq_update' => ['content', 'Question de FAQ modifiée'],
        'api_faq_delete' => ['content', 'Question de FAQ supprimée'],
        'api_realisations_create' => ['content', 'Réalisation ajoutée'],
        'api_realisations_update' => ['content', 'Réalisation modifiée'],
        'api_realisations_delete' => ['content', 'Réalisation supprimée'],
        'api_admin_reviews_update' => ['content', 'Avis client modéré'],
        'api_admin_reviews_delete' => ['content', 'Avis client supprimé'],
        'api_messages_delete' => ['content', 'Message de contact supprimé'],
        'api_admin_agenda_create' => ['content', 'Événement ajouté à l’agenda'],
        'api_admin_agenda_update' => ['content', 'Événement de l’agenda modifié'],
        'api_admin_agenda_delete' => ['content', 'Événement de l’agenda supprimé'],
        'api_admin_blog_create' => ['content', 'Article de blog créé'],
        'api_admin_blog_update' => ['content', 'Article de blog modifié'],
        'api_admin_blog_delete' => ['content', 'Article de blog supprimé'],
        'api_admin_customer_photos_update' => ['content', 'Photo de client validée ou refusée'],
        'api_admin_customer_photos_delete' => ['content', 'Photo de client supprimée'],
        'api_admin_travelers_create' => ['content', 'Galet voyageur créé'],
        'api_admin_travelers_update' => ['content', 'Galet voyageur modifié'],
        'api_admin_travelers_delete' => ['content', 'Galet voyageur supprimé'],
        'api_admin_traveler_sightings_update' => ['content', 'Découverte de galet voyageur modérée'],
        'api_admin_traveler_sightings_delete' => ['content', 'Découverte de galet voyageur supprimée'],
        'api_admin_certificates_update' => ['orders', 'Certificat d’authenticité modifié'],
        'api_admin_certificates_issue' => ['orders', 'Certificats d’authenticité créés pour une commande'],
        'api_admin_progress_entries_create' => ['orders', 'Étape ajoutée à un carnet de suivi'],
        'api_admin_progress_entries_update' => ['orders', 'Étape d’un carnet de suivi modifiée'],
        'api_admin_progress_entries_delete' => ['orders', 'Étape d’un carnet de suivi supprimée'],
        'api_admin_progress_entries_notify' => ['orders', 'Carnet de suivi : e-mail renvoyé au client'],
        'api_admin_progress_update' => ['orders', 'Carnet de suivi renommé'],
        'api_admin_pebble_of_month_create' => ['catalog', 'Galet du mois programmé'],
        'api_admin_pebble_of_month_update' => ['catalog', 'Galet du mois modifié'],
        'api_admin_pebble_of_month_delete' => ['catalog', 'Galet du mois supprimé'],
        'api_admin_withdrawals_update' => ['orders', 'Rétractation en ligne marquée traitée / à traiter'],
        'api_admin_customer_photos_reply' => ['content', 'Réponse à une photo « Vos galets chez vous »'],
        'api_admin_reminders_test' => ['content', 'Rappel des dates : e-mail de test envoyé'],
    ];

    public const CATEGORIES = [
        'security' => 'Connexions et sécurité',
        'orders' => 'Commandes et retours',
        'catalog' => 'Catalogue',
        'quotes' => 'Devis et ateliers',
        'marketing' => 'Promotions et newsletter',
        'content' => 'Contenu du site',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?int $userId = null;

    #[ORM\Column(length: 180)]
    private string $userEmail = '';

    #[ORM\Column(length: 60)]
    private string $action = '';

    // Élément concerné, lisible : « CMD-1042 », « Galet mandala bleu », « DEV-1007 »…
    #[ORM\Column(length: 160, nullable: true)]
    private ?string $target = null;

    // Précisions : champs modifiés, montant remboursé, nouveau statut…
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $details = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $ip = null;

    public function toArray(): array
    {
        [$category, $label] = self::ACTIONS[$this->action] ?? ['other', $this->action];

        return [
            'id' => $this->id,
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
            'user' => $this->userEmail,
            'action' => $this->action,
            'category' => $category,
            'label' => $label,
            'target' => $this->target,
            'details' => $this->details,
            'ip' => $this->ip,
        ];
    }
}
