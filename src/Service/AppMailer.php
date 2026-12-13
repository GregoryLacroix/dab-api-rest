<?php

namespace App\Service;

use App\Entity\ContactMessage;
use App\Entity\GiftCard;
use App\Entity\Product;
use App\Entity\Order;
use App\Entity\QuoteRequest;
use App\Entity\Review;
use App\Entity\Subscriber;
use App\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

// Envoi des e-mails. Un échec d'envoi n'interrompt jamais l'action (inscription, commande) : il est journalisé.
// Les e-mails passent par une file d'attente (Messenger, voir config/packages/messenger.yaml) : la requête ne patiente plus
// pendant l'échange avec le serveur SMTP, et un envoi raté est réessayé automatiquement par `messenger:consume`.
// Exception : les envois par lots lancés par une tâche planifiée (newsletter, relance de panier, demande d'avis) partent tout de
// suite par le transport SMTP ($direct), car ces commandes comptent les échecs et respectent elles-mêmes le quota de l'hébergeur.
final class AppMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        #[Autowire(service: 'mailer.transports')] private readonly TransportInterface $transport,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(MAIL_FROM)%')] private readonly string $from,
        #[Autowire('%env(FRONTEND_URL)%')] private readonly string $frontendUrl,
        private readonly RequestStack $requests,
    ) {
    }

    /** Alertes de sécurité envoyées au titulaire du compte : [objet, phrase principale]. */
    private const SECURITY_EVENTS = [
        'password_reset' => ['Votre mot de passe a été modifié',
            'Le mot de passe de votre compte vient d’être changé (lien « Mot de passe oublié »). Par sécurité, toutes les sessions ouvertes sur votre compte ont été fermées.'],
        '2fa_enabled' => ['Double authentification activée',
            'La double authentification est maintenant active sur votre compte : à chaque connexion, un code de votre application vous sera demandé. Gardez vos codes de secours en lieu sûr.'],
        '2fa_disabled' => ['Double authentification désactivée',
            'La double authentification vient d’être désactivée sur votre compte. Il n’est plus protégé que par votre mot de passe.'],
        'recovery_regenerated' => ['Nouveaux codes de secours',
            'De nouveaux codes de secours ont été créés pour votre compte. Les anciens ne fonctionnent plus.'],
        'recovery_used' => ['Un code de secours a été utilisé',
            'Un code de secours vient de servir à vous connecter à votre compte.'],
        'oauth_linked' => ['Nouvelle façon de vous connecter',
            'Votre compte peut désormais être ouvert avec %s.'],
    ];

    /**
     * Alerte de sécurité : prévient le titulaire qu'une action sensible vient d'avoir lieu sur son compte (date, heure, adresse IP),
     * avec la marche à suivre si ce n'était pas lui.
     *
     * @param array{provider?: string, codesLeft?: int} $context
     */
    public function sendSecurityAlert(User $user, string $event, array $context = []): bool
    {
        [$subject, $sentence] = self::SECURITY_EVENTS[$event] ?? throw new \InvalidArgumentException('Alerte inconnue : '.$event);
        if ($event === 'oauth_linked') {
            $sentence = \sprintf($sentence, ucfirst($context['provider'] ?? 'un service externe'));
        }
        $extra = '';
        if ($event === 'recovery_used' && isset($context['codesLeft'])) {
            $left = (int) $context['codesLeft'];
            $extra = $left <= 2
                ? 'Il ne vous reste que '.$left.' code'.($left > 1 ? 's' : '').' de secours : pensez à en créer de nouveaux depuis votre compte.'
                : 'Il vous reste '.$left.' codes de secours.';
        }

        $when = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('d/m/Y à H:i');
        $ip = $this->requests->getCurrentRequest()?->getClientIp();
        $site = rtrim($this->frontendUrl, '/');
        $forgot = $site.'/mot-de-passe-oublie';
        $contact = $site.'/contact';

        $name = $this->e($user->getName());
        $html = $this->layout("Bonjour $name,", '<p>'.$this->e($sentence).'</p>'
            .($extra === '' ? '' : '<p>'.$this->e($extra).'</p>')
            .'<p style="font-size:14px;color:#6b5f50">Le '.$when.' (heure de Paris)'.($ip ? ', depuis l’adresse IP '.$this->e($ip) : '').'.</p>'
            .'<p><strong>C’était bien vous ?</strong> Vous n’avez rien à faire.</p>'
            .'<p><strong>Ce n’était pas vous ?</strong> Changez tout de suite votre mot de passe, puis prévenez-nous :</p>'
            .'<p style="margin:24px 0"><a href="'.$this->e($forgot).'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Changer mon mot de passe</a></p>'
            .'<p style="font-size:13px;color:#6b5f50">Pour nous prévenir : <a href="'.$this->e($contact).'">'.$this->e($contact).'</a>. Ce message est envoyé automatiquement à chaque modification de la sécurité de votre compte.</p>');
        $text = "Bonjour {$user->getName()},\n\n$sentence\n".($extra === '' ? '' : "$extra\n")
            ."\nLe $when (heure de Paris)".($ip ? ", depuis l'adresse IP $ip" : '').".\n\n"
            ."C'était bien vous ? Vous n'avez rien à faire.\n"
            ."Ce n'était pas vous ? Changez tout de suite votre mot de passe : $forgot\npuis prévenez-nous : $contact\n";

        return $this->send($user->getEmail(), $user->getName(), $subject, $text, $html);
    }

    public function sendVerification(User $user, string $token): bool
    {
        $url = $this->urls->generate('api_verify_email', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
        $name = $this->e($user->getName());
        $html = $this->layout("Bonjour $name,", '<p>Merci de votre inscription sur la boutique Les galets d’Ambre. Pour activer votre compte, confirmez votre adresse e-mail :</p>'
            .'<p style="margin:24px 0"><a href="'.$this->e($url).'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Confirmer mon adresse e-mail</a></p>'
            .'<p style="font-size:13px;color:#6b5f50">Ce lien est valable 24 heures. Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur :<br>'.$this->e($url).'</p>'
            .'<p style="font-size:13px;color:#6b5f50">Vous n’êtes pas à l’origine de cette inscription ? Ignorez simplement ce message.</p>');
        $text = "Bonjour {$user->getName()},\n\nPour activer votre compte Les galets d’Ambre, confirmez votre adresse e-mail :\n$url\n\nCe lien est valable 24 heures. Si vous n'êtes pas à l'origine de cette inscription, ignorez ce message.\n";

        return $this->send($user->getEmail(), $user->getName(), 'Confirmez votre adresse e-mail', $text, $html);
    }

    /** @param array{0: string, 1: string}|null $invoicePdf [contenu, nom du fichier] : facture jointe (commande payée) */
    public function sendOrderConfirmation(Order $order, ?array $invoicePdf = null): bool
    {
        $paid = $order->getPaidAt() !== null;
        [$lines, $textLines] = $this->orderLines($order);
        $total = $this->eur($order->getTotalCents() / 100);
        $address = $this->addressLines($order->getShippingAddress());

        $intro = $paid ? 'Nous avons bien reçu votre paiement. Votre commande <strong>'.$order->getReference().'</strong> est confirmée.'
            : 'Votre commande <strong>'.$order->getReference().'</strong> est bien enregistrée.';
        $html = $this->layout('Merci pour votre commande, '.$this->e($order->getCustomerName()).' !',
            '<p>'.$intro.'</p><table style="border-collapse:collapse;font-size:15px">'.$lines
            .'<tr><td style="padding-top:10px"><strong>Total</strong></td><td style="text-align:right;padding-top:10px"><strong>'.$total.'</strong></td></tr></table>'
            .($address === [] ? '' : '<p style="margin-top:20px"><strong>Adresse de livraison</strong><br>'.implode('<br>', array_map($this->e(...), $address)).'</p>')
            .$this->giftMessageHtml($order)
            .($paid ? '<p style="font-size:13px;color:#6b5f50">Chaque galet étant peint à la main, nous vous écrirons dès l’envoi de votre colis.</p>' : ''));
        $text = "Merci pour votre commande, {$order->getCustomerName()} !\n"
            .($paid ? "Nous avons bien reçu votre paiement. Commande {$order->getReference()} confirmée.\n" : "Commande {$order->getReference()}\n")
            ."\n$textLines\nTotal : $total\n"
            .($address === [] ? '' : "\nAdresse de livraison :\n".implode("\n", $address)."\n")
            .$this->giftMessageText($order);

        return $this->send($order->getCustomerEmail(), $order->getCustomerName(), 'Votre commande '.$order->getReference(), $text, $html, null, $invoicePdf);
    }

    // Prévient la boutique qu'une commande vient d'être payée (à préparer et expédier)
    public function sendNewOrderNotification(Order $order, string $shopEmail): bool
    {
        [$lines, $textLines] = $this->orderLines($order);
        $total = $this->eur($order->getTotalCents() / 100);
        $address = $this->addressLines($order->getShippingAddress());
        $html = $this->layout('Nouvelle commande payée : '.$order->getReference(),
            '<p><strong>'.$this->e($order->getCustomerName()).'</strong> &lt;'.$this->e($order->getCustomerEmail()).'&gt;</p>'
            .'<table style="border-collapse:collapse;font-size:15px">'.$lines
            .'<tr><td style="padding-top:10px"><strong>Total payé</strong></td><td style="text-align:right;padding-top:10px"><strong>'.$total.'</strong></td></tr></table>'
            .($address === [] ? '' : '<p style="margin-top:20px"><strong>À expédier à</strong><br>'.implode('<br>', array_map($this->e(...), $address)).'</p>')
            .$this->giftMessageHtml($order));
        $text = "Nouvelle commande payée {$order->getReference()}\n{$order->getCustomerName()} <{$order->getCustomerEmail()}>\n\n$textLines\nTotal payé : $total\n"
            .($address === [] ? '' : "\nÀ expédier à :\n".implode("\n", $address)."\n")
            .$this->giftMessageText($order);

        return $this->send($shopEmail, 'Les galets d’Ambre', '[Commande payée] '.$order->getReference().' – '.$total, $text, $html,
            new Address($order->getCustomerEmail(), $order->getCustomerName()));
    }

    /**
     * Rappel unique « commande non finalisée » (envoyé seulement si le client a coché la case). Ton neutre : ni remise ni urgence.
     * @param array<int, array{name: string, qty: int}> $lines articles encore disponibles
     */
    public function sendAbandonedReminder(Order $order, array $lines, string $cartUrl, string $optOutUrl): bool
    {
        $en = $order->getLocale() === 'en';
        $name = $this->e($order->getCustomerName());
        $list = '';
        $textList = '';
        foreach ($lines as $l) {
            $list .= '<li>'.(int) $l['qty'].' × '.$this->e($l['name']).'</li>';
            $textList .= '- '.(int) $l['qty'].' × '.$l['name']."\n";
        }
        if ($en) {
            $title = 'Your order was not completed';
            $intro = "Hello $name, you started an order on Les galets d’Ambre but the payment was not completed. Your items:";
            $note = 'Each piece is hand-painted and unique: we cannot keep it reserved, so availability is not guaranteed.';
            $cta = 'Go back to my cart';
            $foot = 'You are receiving this single reminder because you ticked the box when ordering. ';
            $stop = 'Do not want any reminder? Unsubscribe';
            $subject = 'Your order on Les galets d’Ambre';
            $textIntro = "Hello {$order->getCustomerName()}, you started an order on Les galets d’Ambre but the payment was not completed. Your items:";
            $textFoot = "You are receiving this single reminder because you ticked the box when ordering.\nUnsubscribe: $optOutUrl";
        } else {
            $title = 'Votre commande n’a pas été finalisée';
            $intro = "Bonjour $name, vous avez commencé une commande sur Les galets d’Ambre mais le paiement n’a pas abouti. Vos articles :";
            $note = 'Chaque pièce est peinte à la main et unique : nous ne pouvons pas la garder en réserve, sa disponibilité n’est donc pas garantie.';
            $cta = 'Retourner à mon panier';
            $foot = 'Vous recevez ce rappel unique car vous avez coché la case lors de votre commande. ';
            $stop = 'Ne plus recevoir de rappel : me désinscrire';
            $subject = 'Votre commande sur Les galets d’Ambre';
            $textIntro = "Bonjour {$order->getCustomerName()}, vous avez commencé une commande sur Les galets d’Ambre mais le paiement n’a pas abouti. Vos articles :";
            $textFoot = "Vous recevez ce rappel unique car vous avez coché la case lors de votre commande.\nMe désinscrire : $optOutUrl";
        }
        $html = $this->layout($title, '<p>'.$intro.'</p><ul style="padding-left:20px">'.$list.'</ul><p style="font-size:14px">'.$note.'</p>'
            .'<p style="margin:22px 0"><a href="'.$this->e($cartUrl).'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none">'.$cta.'</a></p>'
            .'<p style="font-size:12px;color:#6b5f50">'.$foot.'<a href="'.$this->e($optOutUrl).'">'.$stop.'</a></p>');
        $text = "$textIntro\n\n$textList\n$cartUrl\n\n$textFoot\n";

        return $this->send($order->getCustomerEmail(), $order->getCustomerName(), $subject, $text, $html, direct: true);
    }

    /**
     * Demande d'avis (une fois, après la livraison). Ton simple, aucune remise ni urgence.
     * @param array<int, array{name: string, url: string}> $products pièces à noter, avec le lien de leur fiche
     */
    public function sendReviewRequest(Order $order, array $products, string $optOutUrl): bool
    {
        $en = $order->getLocale() === 'en';
        $name = $this->e($order->getCustomerName());
        $list = '';
        $textList = '';
        foreach ($products as $p) {
            $list .= '<li style="margin:6px 0"><a href="'.$this->e($p['url']).'">'.$this->e($p['name']).'</a></li>';
            $textList .= '- '.$p['name'].' : '.$p['url']."\n";
        }
        if ($en) {
            $title = 'How do you like your pebble?';
            $intro = "Hello $name, your order from Les galets d’Ambre should have reached you. Each piece is made by hand: your opinion helps us, and helps others choose. You can leave a short review (a few words are enough):";
            $note = 'You need to be signed in to your account to post a review.';
            $foot = 'You receive this single message because you recently ordered from us. ';
            $stop = 'Do not want these messages? Unsubscribe';
            $subject = 'Your opinion on your order – Les galets d’Ambre';
            $textIntro = "Hello {$order->getCustomerName()}, your order from Les galets d’Ambre should have reached you. You can leave a short review:";
            $textFoot = "You receive this single message because you recently ordered from us.\nUnsubscribe: $optOutUrl";
        } else {
            $title = 'Votre pièce vous plaît-elle ?';
            $intro = "Bonjour $name, votre commande des Galets d’Ambre devrait vous être parvenue. Chaque pièce est faite à la main : votre avis nous aide, et aide les autres à choisir. Vous pouvez laisser un court avis (quelques mots suffisent) :";
            $note = 'Il faut être connecté à votre compte pour publier un avis.';
            $foot = 'Vous recevez ce message unique car vous avez récemment commandé chez nous. ';
            $stop = 'Ne plus recevoir ces messages : me désinscrire';
            $subject = 'Votre avis sur votre commande – Les galets d’Ambre';
            $textIntro = "Bonjour {$order->getCustomerName()}, votre commande des Galets d’Ambre devrait vous être parvenue. Vous pouvez laisser un court avis :";
            $textFoot = "Vous recevez ce message unique car vous avez récemment commandé chez nous.\nMe désinscrire : $optOutUrl";
        }
        $html = $this->layout($title, '<p>'.$intro.'</p><ul style="padding-left:20px">'.$list.'</ul><p style="font-size:14px">'.$note.'</p>'
            .'<p style="font-size:12px;color:#6b5f50">'.$foot.'<a href="'.$this->e($optOutUrl).'">'.$stop.'</a></p>');
        $text = "$textIntro\n\n$textList\n$note\n\n$textFoot\n";

        return $this->send($order->getCustomerEmail(), $order->getCustomerName(), $subject, $text, $html, direct: true);
    }

    /** Lien de confirmation d'inscription à la newsletter (double confirmation) */
    public function sendNewsletterConfirmation(Subscriber $s, string $confirmUrl): bool
    {
        $en = $s->getLang() === 'en';
        $url = $this->e($confirmUrl);
        if ($en) {
            $subject = 'Confirm your subscription to our newsletter';
            $html = $this->layout('One click to confirm', '<p>Thank you for your interest in Les galets d’Ambre! Please confirm your subscription to receive our news (new pieces, behind the scenes):</p>'
                .'<p style="margin:22px 0"><a href="'.$url.'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none">Confirm my subscription</a></p>'
                .'<p style="font-size:12px;color:#6b5f50">If you did not ask for this, simply ignore this e-mail: you will not be subscribed.</p>');
            $text = "Please confirm your subscription to the Les galets d’Ambre newsletter:\n$confirmUrl\n\nIf you did not ask for this, ignore this e-mail.\n";
        } else {
            $subject = 'Confirmez votre inscription à notre newsletter';
            $html = $this->layout('Un clic pour confirmer', '<p>Merci de votre intérêt pour Les galets d’Ambre ! Confirmez votre inscription pour recevoir nos nouveautés et coulisses :</p>'
                .'<p style="margin:22px 0"><a href="'.$url.'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none">Confirmer mon inscription</a></p>'
                .'<p style="font-size:12px;color:#6b5f50">Si vous n’êtes pas à l’origine de cette demande, ignorez simplement ce message : vous ne serez pas inscrit(e).</p>');
            $text = "Confirmez votre inscription à la newsletter de Les galets d’Ambre :\n$confirmUrl\n\nSi vous n’êtes pas à l’origine de cette demande, ignorez ce message.\n";
        }

        return $this->send($s->getEmail(), $s->getEmail(), $subject, $text, $html);
    }

    /**
     * Un numéro de newsletter pour un abonné. $c = ['subject','body','buttonLabel','buttonUrl'] (déjà dans la bonne langue).
     * Le lien de désinscription figure dans le message ET dans l'en-tête List-Unsubscribe (désinscription en un clic des messageries).
     */
    public function sendNewsletter(string $to, string $lang, array $c, string $unsubUrl, string $subjectPrefix = ''): bool
    {
        $en = $lang === 'en';
        $button = '';
        $textButton = '';
        if (!empty($c['buttonLabel']) && !empty($c['buttonUrl'])) {
            $button = '<p style="margin:22px 0"><a href="'.$this->e($c['buttonUrl']).'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none">'.$this->e($c['buttonLabel']).'</a></p>';
            $textButton = $c['buttonLabel'].' : '.$c['buttonUrl']."\n\n";
        }
        $foot = $en
            ? 'You receive this e-mail because you subscribed to the Les galets d’Ambre newsletter. <a href="'.$this->e($unsubUrl).'">Unsubscribe</a>'
            : 'Vous recevez ce message car vous êtes inscrit(e) à la newsletter de Les galets d’Ambre. <a href="'.$this->e($unsubUrl).'">Me désinscrire</a>';
        $textFoot = ($en ? 'Unsubscribe: ' : 'Me désinscrire : ').$unsubUrl;
        $html = $this->layout($this->e($c['subject']), $this->richText($c['body']).$button.'<p style="font-size:12px;color:#6b5f50;margin-top:24px">'.$foot.'</p>');
        $text = $c['body']."\n\n".$textButton.$textFoot."\n";

        return $this->send($to, $to, $subjectPrefix.$c['subject'], $text, $html, null, null, [
            'List-Unsubscribe' => '<'.$unsubUrl.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ], direct: true);
    }

    /** Texte saisi dans le back-office -> HTML sûr : paragraphes (ligne vide), retours à la ligne, adresses http(s) cliquables */
    private function richText(string $text): string
    {
        $out = '';
        foreach (preg_split("/\n{2,}/", trim(str_replace("\r\n", "\n", $text))) ?: [] as $para) {
            $h = $this->e($para);
            $h = preg_replace('~(https?://[^\s<]+)~i', '<a href="$1">$1</a>', $h) ?? $h;
            $out .= '<p>'.nl2br($h, false).'</p>';
        }

        return $out;
    }

    /** Petit message à glisser dans le colis cadeau (affiché seulement s'il y en a un) */
    private function giftMessageHtml(Order $order): string
    {
        if (!$order->hasGiftWrap() || $order->getGiftMessage() === null) {
            return '';
        }

        return '<p style="margin-top:20px"><strong>Message cadeau</strong></p><p style="white-space:pre-wrap;border-left:3px solid #e6d9c3;padding-left:12px">'.$this->e($order->getGiftMessage()).'</p>';
    }

    private function giftMessageText(Order $order): string
    {
        return ($order->hasGiftWrap() && $order->getGiftMessage() !== null) ? "\nMessage cadeau :\n".$order->getGiftMessage()."\n" : '';
    }

    /** @return array{0: string, 1: string} lignes HTML et texte brut du récapitulatif */
    private function orderLines(Order $order): array
    {
        $html = '';
        $text = '';
        foreach ($order->getItems() as $i) {
            $summary = trim((string) ($i['custom']['summary'] ?? ''));
            $html .= '<tr><td style="padding:4px 12px 4px 0">'.(int) $i['qty'].' × '.$this->e((string) $i['name'])
                .($summary !== '' ? '<br><span style="font-size:13px;color:#6b5f50">'.$this->e($summary).'</span>' : '').'</td><td style="text-align:right">'.$this->eur($i['price'] * $i['qty']).'</td></tr>';
            $text .= "- {$i['qty']} x {$i['name']}".($summary !== '' ? " ($summary)" : '').' : '.$this->eur($i['price'] * $i['qty'])."\n";
        }
        if ($order->hasGiftWrap()) {
            $price = $order->getGiftWrapCents() > 0 ? $this->eur($order->getGiftWrapCents() / 100) : 'offert';
            $html .= '<tr><td style="padding:4px 12px 4px 0">Emballage cadeau</td><td style="text-align:right">'.$price.'</td></tr>';
            $text .= "- Emballage cadeau : $price\n";
        }
        foreach ([['Remise lot -'.$order->getBundlePercent().' %', $order->getBundleCents()], ['Code promo '.$order->getPromoCode(), $order->getPromoCents()], ['Carte cadeau', $order->getGiftCents()]] as [$label, $cents]) {
            if ($cents > 0) {
                $html .= '<tr><td style="padding:4px 12px 4px 0">'.$this->e($label).'</td><td style="text-align:right">− '.$this->eur($cents / 100).'</td></tr>';
                $text .= "- $label : -".$this->eur($cents / 100)."\n";
            }
        }
        if ($order->getShippingCountry() !== null) {
            $price = $order->getShippingCents() > 0 ? $this->eur($order->getShippingCents() / 100) : 'offerte';
            $html .= '<tr><td style="padding:4px 12px 4px 0">Livraison</td><td style="text-align:right">'.$price.'</td></tr>';
            $text .= "- Livraison : $price\n";
        }

        return [$html, $text];
    }

    /** @return string[] */
    private function addressLines(?array $a): array
    {
        if ($a === null) {
            return [];
        }
        $cityLine = trim(($a['postalCode'] ?? '').' '.($a['city'] ?? ''));

        return array_values(array_filter([$a['name'] ?? null, $a['line1'] ?? null, $a['line2'] ?? null, $cityLine, $a['state'] ?? null, $a['country'] ?? null],
            static fn ($l) => \is_string($l) && trim($l) !== ''));
    }

    // Message reçu par la boutique (Répondre = répondre directement au visiteur grâce à Reply-To)
    public function sendContactNotification(ContactMessage $m, string $shopEmail): bool
    {
        $html = $this->layout('Nouveau message : '.$this->e($m->getSubjectLabel()),
            '<p><strong>'.$this->e($m->getName()).'</strong> &lt;'.$this->e($m->getEmail()).'&gt;</p>'
            .'<p style="white-space:pre-line">'.$this->e($m->getMessage()).'</p>'
            .'<p style="font-size:13px;color:#6b5f50">Répondez simplement à cet e-mail pour écrire au visiteur.</p>');
        $text = "Nouveau message ({$m->getSubjectLabel()})\nDe : {$m->getName()} <{$m->getEmail()}>\n\n{$m->getMessage()}\n";

        return $this->send($shopEmail, 'Les galets d’Ambre', '[Contact] '.$m->getSubjectLabel().' – '.$m->getName(), $text, $html,
            new Address($m->getEmail(), $m->getName()));
    }

    // Accusé de réception pour le visiteur
    public function sendContactAck(ContactMessage $m): bool
    {
        $html = $this->layout('Merci '.$this->e($m->getName()).', nous avons bien reçu votre message',
            '<p>Nous vous répondons en général sous 48 h ouvrées.</p><p style="font-size:13px;color:#6b5f50">Pour mémoire, voici votre message :</p>'
            .'<p style="white-space:pre-line;border-left:3px solid #e6d9c3;padding-left:12px">'.$this->e($m->getMessage()).'</p>');
        $text = "Merci {$m->getName()}, nous avons bien reçu votre message. Nous vous répondons en général sous 48 h ouvrées.\n\nVotre message :\n{$m->getMessage()}\n";

        return $this->send($m->getEmail(), $m->getName(), 'Nous avons bien reçu votre message', $text, $html);
    }

    // ---- Devis de fresque -------------------------------------------------------------------------------------------------

    /** Résumé de la demande, en HTML (pour le client et pour la boutique). */
    private function quoteSummary(QuoteRequest $q, bool $withPhotos): string
    {
        $size = ($q->getWidthCm() && $q->getHeightCm()) ? $q->getWidthCm().' × '.$q->getHeightCm().' cm' : 'non précisées';
        $rows = [
            'Type de projet' => QuoteRequest::PROJECT_LABELS[$q->getProjectType()] ?? $q->getProjectType(),
            'Dimensions du mur' => $size,
            'Lieu' => $q->getLocation() ?: 'non précisé',
            'Budget' => $q->getBudget() ? (QuoteRequest::BUDGET_LABELS[$q->getBudget()] ?? $q->getBudget()) : 'non précisé',
            'Pour quand' => $q->getDesiredBy() ?: 'non précisé',
        ];
        $html = '<table style="border-collapse:collapse;font-size:14px">';
        foreach ($rows as $label => $value) {
            $html .= '<tr><td style="padding:3px 14px 3px 0;color:#6b5f50">'.$label.'</td><td>'.$this->e((string) $value).'</td></tr>';
        }
        $html .= '</table><p style="white-space:pre-wrap;font-size:14px;border-left:3px solid #e6d9c3;padding-left:12px">'.$this->e($q->getDescription()).'</p>';
        if ($withPhotos && $q->getPhotos() !== []) {
            $html .= '<p style="font-size:14px"><strong>Photos du mur :</strong><br>';
            foreach ($q->getPhotos() as $i => $url) {
                $html .= '<a href="'.$this->e((string) $url).'">Photo '.($i + 1).'</a> ';
            }
            $html .= '</p>';
        }

        return $html;
    }

    /** Accusé de réception envoyé à la personne qui demande un devis. */
    public function sendQuoteAck(QuoteRequest $q): bool
    {
        $html = $this->layout('Demande de devis '.$q->getReference().' bien reçue',
            '<p>Bonjour '.$this->e($q->getName()).', merci pour votre demande de fresque. Je l’étudie et je vous réponds avec un devis, en général sous <strong>3 jours ouvrés</strong>.</p>'
            .$this->quoteSummary($q, false)
            .'<p style="font-size:13px;color:#6b5f50">Une précision à ajouter ? Répondez simplement à cet e-mail.</p>');
        $text = "Bonjour {$q->getName()},\n\nMerci pour votre demande de fresque ({$q->getReference()}). Je l'étudie et je vous réponds avec un devis, en général sous 3 jours ouvrés.\n\n"
            .'Type : '.(QuoteRequest::PROJECT_LABELS[$q->getProjectType()] ?? '')."\n".$q->getDescription()."\n";

        return $this->send($q->getEmail(), $q->getName(), 'Votre demande de devis '.$q->getReference(), $text, $html);
    }

    /** Prévient la boutique d'une nouvelle demande (la réponse va directement au client). */
    public function sendQuoteNotification(QuoteRequest $q, string $shopEmail): bool
    {
        $html = $this->layout('Nouvelle demande de devis '.$q->getReference(),
            '<p><strong>'.$this->e($q->getName()).'</strong> &lt;'.$this->e($q->getEmail()).'&gt;'.($q->getPhone() ? ' — '.$this->e($q->getPhone()) : '').'</p>'
            .$this->quoteSummary($q, true));
        $text = "Nouvelle demande de devis {$q->getReference()}\n{$q->getName()} <{$q->getEmail()}>\n\n{$q->getDescription()}\n\n".implode("\n", $q->getPhotos())."\n";

        return $this->send($shopEmail, 'Les galets d’Ambre', '[Devis] '.$q->getReference().' – '.$q->getName(), $text, $html, new Address($q->getEmail(), $q->getName()));
    }

    /** Le devis chiffré, avec le lien de la page où régler l'acompte. */
    public function sendQuote(QuoteRequest $q): bool
    {
        $amount = $this->eur(($q->getAmountCents() ?? 0) / 100);
        $deposit = ($q->depositCents() ?? 0) > 0 ? $this->eur($q->depositCents() / 100) : null;
        $url = rtrim($this->frontendUrl, '/').($q->getLang() === 'en' ? '/en/quote/' : '/devis/').$q->getPayToken();

        $html = $this->layout('Votre devis '.$q->getReference(),
            '<p>Bonjour '.$this->e($q->getName()).', voici mon devis pour votre projet de fresque.</p>'
            .'<p style="font-size:20px"><strong>'.$amount.'</strong> <span style="font-size:13px;color:#6b5f50">TTC</span></p>'
            .($q->getQuoteMessage() ? '<p style="white-space:pre-wrap;border-left:3px solid #e6d9c3;padding-left:12px">'.$this->e($q->getQuoteMessage()).'</p>' : '')
            .($deposit !== null
                ? '<p>Pour réserver votre créneau, un acompte de <strong>'.$deposit.'</strong> ('.$q->getDepositPercent().' %) est à régler en ligne :</p>'
                  .'<p style="margin:24px 0"><a href="'.$this->e($url).'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Voir le devis et régler l’acompte</a></p>'
                : '<p><a href="'.$this->e($url).'">Voir le devis en ligne</a></p>')
            .'<p style="font-size:13px;color:#6b5f50">Une question, un ajustement à demander ? Répondez simplement à cet e-mail.</p>');
        $text = "Bonjour {$q->getName()},\n\nVoici mon devis pour votre projet de fresque ({$q->getReference()}) : $amount TTC.\n"
            .($q->getQuoteMessage() ? "\n{$q->getQuoteMessage()}\n" : '')
            .($deposit !== null ? "\nAcompte à régler en ligne : $deposit ({$q->getDepositPercent()} %).\n" : '')
            ."\nVoir le devis : $url\n";

        return $this->send($q->getEmail(), $q->getName(), 'Votre devis '.$q->getReference(), $text, $html);
    }

    /** Acompte reçu : confirmation au client et alerte à la boutique. */
    public function sendDepositReceived(QuoteRequest $q, string $shopEmail): bool
    {
        $deposit = $this->eur(($q->depositCents() ?? 0) / 100);
        $html = $this->layout('Acompte reçu, merci !',
            '<p>Bonjour '.$this->e($q->getName()).', j’ai bien reçu votre acompte de <strong>'.$deposit.'</strong> pour la fresque <strong>'.$q->getReference().'</strong>. Votre projet est réservé.</p>'
            .'<p>Je vous écris très vite pour convenir ensemble des détails et de la date.</p>');
        $ok = $this->send($q->getEmail(), $q->getName(), 'Acompte reçu – '.$q->getReference(), "Bonjour {$q->getName()},\n\nJ'ai bien reçu votre acompte de $deposit pour la fresque {$q->getReference()}. Votre projet est réservé : je vous écris très vite pour convenir des détails et de la date.\n", $html);

        $this->send($shopEmail, 'Les galets d’Ambre', '[Acompte payé] '.$q->getReference().' – '.$deposit,
            "Acompte de $deposit reçu pour le devis {$q->getReference()} ({$q->getName()} <{$q->getEmail()}>).\n",
            $this->layout('Acompte payé : '.$q->getReference(), '<p><strong>'.$this->e($q->getName()).'</strong> &lt;'.$this->e($q->getEmail()).'&gt; a réglé l’acompte de <strong>'.$deposit.'</strong>.</p>'),
            new Address($q->getEmail(), $q->getName()));

        return $ok;
    }

    // « Mot de passe oublié » : lien vers la page du site ; le jeton est dans le FRAGMENT (#…), jamais envoyé à un serveur
    public function sendPasswordReset(User $user, string $token, string $lang = 'fr'): bool
    {
        $url = rtrim($this->frontendUrl, '/').($lang === 'en' ? '/en/reset-password' : '/nouveau-mot-de-passe').'#token='.$token;
        $name = $this->e($user->getName());
        $html = $this->layout("Bonjour $name,", '<p>Vous avez demandé à réinitialiser le mot de passe de votre compte Les galets d’Ambre.</p>'
            .'<p style="margin:24px 0"><a href="'.$this->e($url).'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Choisir un nouveau mot de passe</a></p>'
            .'<p style="font-size:13px;color:#6b5f50">Ce lien est valable 1 heure et ne peut servir qu’une fois. Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur :<br>'.$this->e($url).'</p>'
            .'<p style="font-size:13px;color:#6b5f50">Vous n’êtes pas à l’origine de cette demande ? Ignorez ce message : votre mot de passe reste inchangé.</p>');
        $text = "Bonjour {$user->getName()},\n\nPour choisir un nouveau mot de passe (lien valable 1 heure, usage unique) :\n$url\n\nVous n'êtes pas à l'origine de cette demande ? Ignorez ce message : votre mot de passe reste inchangé.\n";

        return $this->send($user->getEmail(), $user->getName(), 'Réinitialisation de votre mot de passe', $text, $html);
    }

    // Colis expédié : transporteur, numéro de suivi et lien (si renseignés dans le back-office)
    public function sendShipped(Order $order): bool
    {
        [$lines, $textLines] = $this->orderLines($order);
        $address = $this->addressLines($order->getShippingAddress());
        $carrier = (string) $order->getCarrier();
        $number = (string) $order->getTrackingNumber();
        $url = (string) $order->getTrackingUrl();

        $track = '';
        $trackText = '';
        if ($number !== '') {
            $track = '<p><strong>Transporteur :</strong> '.$this->e($carrier !== '' ? $carrier : 'colis').'<br><strong>Numéro de suivi :</strong> '.$this->e($number).'</p>';
            $trackText = 'Transporteur : '.($carrier !== '' ? $carrier : 'colis')."\nNuméro de suivi : $number\n";
            if ($url !== '') {
                $track .= '<p style="margin:24px 0"><a href="'.$this->e($url).'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Suivre mon colis</a></p>';
                $trackText .= "Suivre mon colis : $url\n";
            }
        }
        $html = $this->layout('Votre commande est en route !',
            '<p>Bonjour '.$this->e($order->getCustomerName()).', votre commande <strong>'.$order->getReference().'</strong> vient d’être expédiée.</p>'.$track
            .'<table style="border-collapse:collapse;font-size:15px">'.$lines.'</table>'
            .($address === [] ? '' : '<p style="margin-top:20px"><strong>Adresse de livraison</strong><br>'.implode('<br>', array_map($this->e(...), $address)).'</p>')
            .'<p style="font-size:13px;color:#6b5f50">Chaque galet est emballé avec soin. Un problème à la réception ? Répondez simplement à cet e-mail.</p>');
        $text = "Bonjour {$order->getCustomerName()},\n\nVotre commande {$order->getReference()} vient d'être expédiée.\n\n$trackText\n$textLines"
            .($address === [] ? '' : "\nAdresse de livraison :\n".implode("\n", $address)."\n");

        return $this->send($order->getCustomerEmail(), $order->getCustomerName(), 'Votre commande '.$order->getReference().' est expédiée', $text, $html);
    }

    // Produit de nouveau disponible : e-mail unique à la personne inscrite à l'alerte « prévenez-moi »
    public function sendBackInStock(Product $product, string $to, string $lang): bool
    {
        $en = $lang === 'en';
        $nameEn = $product->translations()['en']['name'] ?? null;
        $name = $en && $nameEn ? $nameEn : $product->getName();
        $url = rtrim($this->frontendUrl, '/').($en ? '/en/shop/' : '/produits/').$product->getId();
        $title = $en ? 'Good news: it’s back!' : 'Bonne nouvelle : il est de retour !';
        $intro = $en ? '<p><strong>'.$this->e($name).'</strong> is available again. Pieces are hand-painted in very small quantities, so don’t wait too long.</p>'
            : '<p><strong>'.$this->e($name).'</strong> est de nouveau disponible. Les pièces sont peintes à la main en très petite quantité : ne tardez pas trop.</p>';
        $cta = $en ? 'See the product' : 'Voir le produit';
        $note = $en ? 'You are receiving this single e-mail because you asked to be notified. We have not kept your address for this alert.'
            : 'Vous recevez ce seul e-mail parce que vous avez demandé à être prévenu(e). Nous n’avons pas conservé votre adresse pour cette alerte.';
        $html = $this->layout($title, $intro.'<p style="margin:24px 0"><a href="'.$this->e($url).'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">'.$cta.'</a></p><p style="font-size:13px;color:#6b5f50">'.$note.'</p>');
        $text = "$name\n$url\n\n$note\n";

        return $this->send($to, $to, ($en ? 'Back in stock: ' : 'De retour en stock : ').$name, $text, $html);
    }

    // Nouvel avis à modérer : prévient la boutique
    public function sendReviewNotification(Review $r, string $shopEmail): bool
    {
        $stars = str_repeat('★', $r->getRating()).str_repeat('☆', 5 - $r->getRating());
        $url = rtrim($this->frontendUrl, '/').'/admin/avis';
        $html = $this->layout('Nouvel avis à modérer',
            '<p><strong>'.$this->e($r->getAuthorName()).'</strong> a donné son avis sur <strong>'.$this->e($r->getProduct()->getName()).'</strong> : '.$stars.'</p>'
            .($r->getTitle() ? '<p><strong>'.$this->e($r->getTitle()).'</strong></p>' : '')
            .'<p style="white-space:pre-line">'.$this->e($r->getBody()).'</p>'
            .'<p style="margin:24px 0"><a href="'.$this->e($url).'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Modérer l’avis</a></p>'
            .'<p style="font-size:13px;color:#6b5f50">Il ne sera visible sur le site qu’après votre validation.</p>');
        $text = "Nouvel avis ({$r->getRating()}/5) de {$r->getAuthorName()} sur {$r->getProduct()->getName()} :\n\n{$r->getBody()}\n\nModérer : $url\n";

        return $this->send($shopEmail, 'Les galets d’Ambre', 'Nouvel avis à modérer – '.$r->getProduct()->getName(), $text, $html);
    }

    // Remboursement effectué
    /** @param array{0: string, 1: string}|null $creditNotePdf [contenu, nom du fichier] : avoir joint */
    public function sendRefund(Order $order, ?array $creditNotePdf = null): bool
    {
        $amount = $this->eur($order->getTotalCents() / 100);
        $html = $this->layout('Votre commande a été remboursée',
            '<p>Bonjour '.$this->e($order->getCustomerName()).', nous avons remboursé votre commande <strong>'.$order->getReference().'</strong> : <strong>'.$amount.'</strong>.</p>'
            .'<p>Le montant revient sur votre moyen de paiement d’origine sous 5 à 10 jours ouvrés, selon votre banque.</p>'
            .($creditNotePdf !== null ? '<p>Vous trouverez l’avoir correspondant en pièce jointe.</p>' : '')
            .'<p style="font-size:13px;color:#6b5f50">Une question ? Répondez simplement à cet e-mail.</p>');
        $text = "Bonjour {$order->getCustomerName()},\n\nNous avons remboursé votre commande {$order->getReference()} : $amount.\nLe montant revient sur votre moyen de paiement d'origine sous 5 à 10 jours ouvrés, selon votre banque.\n";

        return $this->send($order->getCustomerEmail(), $order->getCustomerName(), 'Remboursement de votre commande '.$order->getReference(), $text, $html, null, $creditNotePdf);
    }

    /** Carte cadeau payée : le code part à l'acheteur, et au destinataire s'il a été renseigné. */
    public function sendGiftCard(GiftCard $card, string $to, string $toName, bool $forRecipient): bool
    {
        $en = $card->getLang() === 'en';
        $amount = $this->eur($card->getInitialCents() / 100);
        $until = $card->getExpiresAt()?->setTimezone(new \DateTimeZone('Europe/Paris'))->format($en ? 'Y-m-d' : 'd/m/Y') ?? '';
        $code = $this->e($card->getCode());
        $msg = $card->getMessage() !== null && $card->getMessage() !== '' ? $this->e($card->getMessage()) : null;
        $shop = rtrim($this->frontendUrl, '/').($en ? '/en/cart' : '/panier');
        $from = $this->e($card->getBuyerName());

        if ($forRecipient) {
            $title = $en ? 'A gift for you!' : 'Un cadeau pour vous !';
            $intro = $en ? "$from offered you a gift card worth <strong>$amount</strong> for Les galets d’Ambre, hand-painted pebbles and wall decor."
                : "$from vous offre une carte cadeau de <strong>$amount</strong> pour Les galets d’Ambre, galets peints à la main et décoration murale.";
        } else {
            $title = $en ? 'Your gift card' : 'Votre carte cadeau';
            $intro = $en ? "Thank you! Your payment is confirmed. Here is your gift card worth <strong>$amount</strong>. You can use it yourself or forward this e-mail to the lucky recipient."
                : "Merci ! Votre paiement est confirmé. Voici votre carte cadeau de <strong>$amount</strong>. Vous pouvez l’utiliser vous-même ou transmettre cet e-mail à son heureux destinataire.";
        }
        $how = $en ? "Enter the code in your cart to pay all or part of your order (valid until $until, usable in several orders until the balance is used up)."
            : "Saisissez le code dans votre panier pour régler tout ou partie d’une commande (valable jusqu’au $until, utilisable en plusieurs commandes jusqu’à épuisement du solde).";
        $html = $this->layout($title, '<p>'.$intro.'</p>'
            .($msg !== null ? '<blockquote style="margin:16px 0;padding:10px 16px;border-left:4px solid #e6d9c3;color:#4a4034;font-style:italic">'.nl2br($msg).'</blockquote>' : '')
            .'<p style="text-align:center;margin:24px 0"><span style="display:inline-block;background:#faf6ef;border:2px dashed #0f2a6b;border-radius:10px;padding:14px 26px;font-size:22px;letter-spacing:2px;font-weight:700;color:#0f2a6b">'.$code.'</span></p>'
            .'<p>'.$how.'</p><p style="margin:24px 0"><a href="'.$this->e($shop).'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">'.($en ? 'Visit the shop' : 'Découvrir la boutique').'</a></p>');
        $text = ($forRecipient ? ($en ? "{$card->getBuyerName()} offered you a gift card worth $amount.\n" : "{$card->getBuyerName()} vous offre une carte cadeau de $amount.\n") : ($en ? "Your gift card worth $amount:\n" : "Votre carte cadeau de $amount :\n"))
            .($msg !== null ? "\n".$card->getMessage()."\n" : '')."\n".$card->getCode()."\n\n".strip_tags($how)."\n";

        return $this->send($to, $toName, $forRecipient ? ($en ? 'A gift card for you' : 'Une carte cadeau pour vous') : ($en ? 'Your gift card' : 'Votre carte cadeau'), $text, $html);
    }

    /**
     * @param array{0: string, 1: string}|null $pdf [contenu, nom du fichier] : PDF joint au message
     * @param bool $direct true = envoi immédiat par SMTP (le résultat est connu) ; false = mise en file d'attente (envoi par le worker)
     */
    private function send(string $to, string $toName, string $subject, string $text, string $html, ?Address $replyTo = null, ?array $pdf = null, array $headers = [], bool $direct = false): bool
    {
        try {
            $email = (new Email())
                ->from(new Address($this->from, 'Les galets d’Ambre'))
                ->to(new Address($to, $toName))
                ->subject($subject)->text($text)->html($html);
            if ($replyTo !== null) {
                $email->replyTo($replyTo);
            }
            foreach ($headers as $name => $value) {
                $email->getHeaders()->addTextHeader($name, $value);
            }
            if ($pdf !== null) {
                $email->attach($pdf[0], $pdf[1], 'application/pdf');
            }
            if ($direct) {
                $this->transport->send($email);
            } else {
                $this->mailer->send($email); // avec Messenger : simple mise en file d'attente
            }

            return true;
        } catch (TransportExceptionInterface|\Symfony\Component\Messenger\Exception\ExceptionInterface $e) {
            // SMTP refusé (envoi direct) ou file d'attente inaccessible : l'action en cours (commande, inscription…) continue
            $this->logger->error('Envoi d’e-mail impossible : '.$e->getMessage(), ['to' => $to, 'subject' => $subject]);

            return false;
        }
    }

    private function layout(string $title, string $body): string
    {
        return '<div style="background:#faf6ef;padding:24px;font-family:Arial,sans-serif;color:#4a4034"><div style="max-width:560px;margin:auto;background:#fff;border:1px solid #e6d9c3;border-radius:12px;padding:28px">'
            .'<h1 style="font-size:22px;color:#0f2a6b;margin:0 0 16px">'.$title.'</h1>'.$body.'</div></div>';
    }

    private function e(string $s): string
    {
        return htmlspecialchars($s, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }

    private function eur(int|float $n): string
    {
        return number_format((float) $n, 2, ',', ' ').' €';
    }
}
