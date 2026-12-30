<?php

namespace App\Service;

use App\Entity\ContactMessage;
use App\Entity\GiftCard;
use App\Entity\Product;
use App\Entity\CustomerPhoto;
use App\Repository\CertificateRepository;
use App\Service\Push\AdminPush;
use App\Entity\Order;
use App\Entity\PebbleSighting;
use App\Entity\ProgressEntry;
use App\Entity\DateReminder;
use App\Entity\GiftMessage;
use App\Entity\Poll;
use App\Entity\PollVote;
use App\Entity\WithdrawalDeclaration;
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
        private readonly ?CertificateRepository $certificates = null,
        private readonly ?AdminPush $push = null,   // notifications du back-office sur les appareils abonnés
    ) {
    }
    /** Alertes de sécurité envoyées au titulaire du compte : [objet, phrase principale], en français et en anglais. */
    private const SECURITY_EVENTS = [
        'fr' => [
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
        ],
        'en' => [
            'password_reset' => ['Your password has been changed',
                'The password of your account has just been changed (“Forgot password” link). For your security, every open session on your account has been signed out.'],
            '2fa_enabled' => ['Two-factor authentication turned on',
                'Two-factor authentication is now active on your account: each time you sign in, a code from your app will be requested. Keep your recovery codes somewhere safe.'],
            '2fa_disabled' => ['Two-factor authentication turned off',
                'Two-factor authentication has just been turned off on your account. It is now protected by your password only.'],
            'recovery_regenerated' => ['New recovery codes',
                'New recovery codes have been created for your account. The old ones no longer work.'],
            'recovery_used' => ['A recovery code was used',
                'A recovery code has just been used to sign in to your account.'],
            'oauth_linked' => ['New way to sign in',
                'Your account can now be opened with %s.'],
        ],
    ];

    /**
     * Alerte de sécurité : prévient le titulaire qu'une action sensible vient d'avoir lieu sur son compte (date, heure, adresse IP),
     * avec la marche à suivre si ce n'était pas lui. Langue : celle du site au moment de l'action.
     *
     * @param array{provider?: string, codesLeft?: int} $context
     */
    public function sendSecurityAlert(User $user, string $event, array $context = []): bool
    {
        $lang = $this->requestLang();
        $en = $lang === 'en';
        [$subject, $sentence] = self::SECURITY_EVENTS[$lang][$event] ?? throw new \InvalidArgumentException('Alerte inconnue : '.$event);
        if ($event === 'oauth_linked') {
            $sentence = \sprintf($sentence, ucfirst($context['provider'] ?? ($en ? 'an external service' : 'un service externe')));
        }
        $extra = '';
        if ($event === 'recovery_used' && isset($context['codesLeft'])) {
            $left = (int) $context['codesLeft'];
            $plural = $left > 1 ? 's' : '';
            $extra = $en
                ? ($left <= 2 ? "Only $left recovery code$plural left: remember to create new ones from your account." : "You have $left recovery codes left.")
                : ($left <= 2 ? "Il ne vous reste que $left code$plural de secours : pensez à en créer de nouveaux depuis votre compte." : "Il vous reste $left codes de secours.");
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'));
        $when = $en ? $now->format('j F Y \a\t H:i').' (Paris time)' : $now->format('d/m/Y à H:i').' (heure de Paris)';
        $ip = $this->requests->getCurrentRequest()?->getClientIp();
        $forgot = $this->siteUrl($lang, '/mot-de-passe-oublie', '/en/forgot-password');
        $contact = $this->siteUrl($lang, '/contact', '/en/contact');

        $name = $this->e($user->getName());
        $whenLine = $en ? 'On '.$when.($ip ? ', from IP address '.$ip : '').'.' : 'Le '.$when.($ip ? ', depuis l’adresse IP '.$ip : '').'.';
        $html = $this->layout(($en ? 'Hello ' : 'Bonjour ').$name.',', '<p>'.$this->e($sentence).'</p>'
            .($extra === '' ? '' : '<p>'.$this->e($extra).'</p>')
            .'<p style="font-size:14px;color:#6b5f50">'.$this->e($whenLine).'</p>'
            .($en ? '<p><strong>Was it you?</strong> There is nothing to do.</p><p><strong>Wasn’t it you?</strong> Change your password right away, then let us know:</p>'
                : '<p><strong>C’était bien vous ?</strong> Vous n’avez rien à faire.</p><p><strong>Ce n’était pas vous ?</strong> Changez tout de suite votre mot de passe, puis prévenez-nous :</p>')
            .$this->button($forgot, $en ? 'Change my password' : 'Changer mon mot de passe')
            .'<p style="font-size:13px;color:#6b5f50">'.($en ? 'To let us know: ' : 'Pour nous prévenir : ').'<a href="'.$this->e($contact).'">'.$this->e($contact).'</a>. '
            .($en ? 'This message is sent automatically whenever the security of your account changes.' : 'Ce message est envoyé automatiquement à chaque modification de la sécurité de votre compte.').'</p>');
        $text = ($en ? "Hello {$user->getName()},\n\n" : "Bonjour {$user->getName()},\n\n")."$sentence\n".($extra === '' ? '' : "$extra\n")."\n$whenLine\n\n"
            .($en ? "Was it you? There is nothing to do.\nWasn't it you? Change your password right away: $forgot\nthen let us know: $contact\n"
                : "C'était bien vous ? Vous n'avez rien à faire.\nCe n'était pas vous ? Changez tout de suite votre mot de passe : $forgot\npuis prévenez-nous : $contact\n");

        return $this->send($user->getEmail(), $user->getName(), $subject, $text, $html);
    }

    // Lien de confirmation de l'adresse (inscription) : langue du site au moment de l'inscription
    public function sendVerification(User $user, string $token): bool
    {
        $en = $this->requestLang() === 'en';
        $url = $this->urls->generate('api_verify_email', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
        $name = $this->e($user->getName());
        if ($en) {
            $html = $this->layout("Hello $name,", '<p>Thank you for signing up to the Les galets d’Ambre shop. To activate your account, please confirm your e-mail address:</p>'
                .$this->button($url, 'Confirm my e-mail address')
                .'<p style="font-size:13px;color:#6b5f50">This link is valid for 24 hours. If the button does not work, copy this address into your browser:<br>'.$this->e($url).'</p>'
                .'<p style="font-size:13px;color:#6b5f50">Didn’t sign up? Simply ignore this message.</p>');
            $text = "Hello {$user->getName()},\n\nTo activate your Les galets d’Ambre account, please confirm your e-mail address:\n$url\n\nThis link is valid for 24 hours. If you did not sign up, ignore this message.\n";

            return $this->send($user->getEmail(), $user->getName(), 'Confirm your e-mail address', $text, $html);
        }
        $html = $this->layout("Bonjour $name,", '<p>Merci de votre inscription sur la boutique Les galets d’Ambre. Pour activer votre compte, confirmez votre adresse e-mail :</p>'
            .$this->button($url, 'Confirmer mon adresse e-mail')
            .'<p style="font-size:13px;color:#6b5f50">Ce lien est valable 24 heures. Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur :<br>'.$this->e($url).'</p>'
            .'<p style="font-size:13px;color:#6b5f50">Vous n’êtes pas à l’origine de cette inscription ? Ignorez simplement ce message.</p>');
        $text = "Bonjour {$user->getName()},\n\nPour activer votre compte Les galets d’Ambre, confirmez votre adresse e-mail :\n$url\n\nCe lien est valable 24 heures. Si vous n'êtes pas à l'origine de cette inscription, ignorez ce message.\n";

        return $this->send($user->getEmail(), $user->getName(), 'Confirmez votre adresse e-mail', $text, $html);
    }

    /** @param array{0: string, 1: string}|null $invoicePdf [contenu, nom du fichier] : facture jointe (commande payée) */
    /** @param string|null $giftMessagePath chemin de la page « galet message » (/message/ecrire/…) si l'option est activée */
    public function sendOrderConfirmation(Order $order, ?array $invoicePdf = null, ?string $giftMessagePath = null): bool
    {
        $lang = $order->getLocale();
        $en = $lang === 'en';
        $paid = $order->getPaidAt() !== null;
        [$lines, $textLines] = $this->orderLines($order, $lang);
        $total = $this->eur($order->getTotalCents() / 100, $lang);
        [$addressTitle, $address] = $this->delivery($order, $en);
        $ref = $order->getReference();

        $intro = $en
            ? ($paid ? 'We have received your payment. Your order <strong>'.$ref.'</strong> is confirmed.' : 'Your order <strong>'.$ref.'</strong> has been registered.')
            : ($paid ? 'Nous avons bien reçu votre paiement. Votre commande <strong>'.$ref.'</strong> est confirmée.' : 'Votre commande <strong>'.$ref.'</strong> est bien enregistrée.');
        $html = $this->layout(($en ? 'Thank you for your order, ' : 'Merci pour votre commande, ').$this->e($order->getCustomerName()).' !',
            '<p>'.$intro.'</p><table style="border-collapse:collapse;font-size:15px">'.$lines
            .'<tr><td style="padding-top:10px"><strong>Total</strong></td><td style="text-align:right;padding-top:10px"><strong>'.$total.'</strong></td></tr></table>'
            .($address === [] ? '' : '<p style="margin-top:20px"><strong>'.$addressTitle.'</strong><br>'.implode('<br>', array_map($this->e(...), $address)).'</p>')
            .$this->giftMessageHtml($order, $lang)
            .($giftMessagePath !== null ? $this->giftMessageInvite($giftMessagePath, $lang) : '')
            .($order->getWorkshop() !== null ? $this->workshopNote($order, $lang)
                : ($paid ? '<p style="font-size:13px;color:#6b5f50">'.($en ? 'Each pebble is hand-painted: we will e-mail you as soon as your parcel ships.' : 'Chaque galet étant peint à la main, nous vous écrirons dès l’envoi de votre colis.').'</p>' : ''))
            .($paid && $invoicePdf !== null && $en ? '<p style="font-size:13px;color:#6b5f50">Your invoice is attached (French invoice with English labels).</p>' : ''));
        $text = ($en ? "Thank you for your order, {$order->getCustomerName()}!\n" : "Merci pour votre commande, {$order->getCustomerName()} !\n")
            .($en ? ($paid ? "We have received your payment. Order $ref confirmed.\n" : "Order $ref\n") : ($paid ? "Nous avons bien reçu votre paiement. Commande $ref confirmée.\n" : "Commande $ref\n"))
            ."\n$textLines\nTotal".($en ? ': ' : ' : ')."$total\n"
            .($address === [] ? '' : "\n$addressTitle".($en ? ':' : ' :')."\n".implode("\n", $address)."\n")
            .$this->giftMessageText($order, $lang)
            .($giftMessagePath !== null ? "\n".($en ? 'A gift? Leave a written or voice message for the recipient (we slip a card with a QR code into the parcel):' : 'C’est un cadeau ? Laissez un message écrit ou vocal à la personne qui le recevra (une carte avec un QR code sera glissée dans le colis) :')."\n".rtrim($this->frontendUrl, '/').$giftMessagePath."\n" : '')
            .($order->getWorkshop() !== null ? "\n".strip_tags(str_replace(['<br>', '</p>'], ["\n", "\n"], $this->workshopNote($order, $lang))) : '');
        $subject = $order->getWorkshop() !== null
            ? ($en ? 'Your workshop booking ' : 'Votre réservation d’atelier ').$ref
            : ($en ? 'Your order ' : 'Votre commande ').$ref;

        return $this->send($order->getCustomerEmail(), $order->getCustomerName(), $subject, $text, $html, null, $invoicePdf);
    }

    // ---- Droit de rétractation (retours) -------------------------------------------------------------------------------

    /** Demande de retour : accusé de réception au client (dans sa langue) et alerte à l'atelier (en français) */
    public function sendReturnRequested(\App\Entity\ReturnRequest $r, string $shopEmail): bool
    {
        $this->push?->notify('returns', '↩️ Demande de retour', $r->getOrder()->getReference().' – '.$r->getOrder()->getCustomerName(), '/admin/retours');
        $order = $r->getOrder();
        $lang = $order->getLocale();
        $en = $lang === 'en';
        $ref = $order->getReference();
        $list = $this->returnLines($r, $lang);
        $damage = $r->isDamage();
        $title = $damage ? ($en ? 'Damaged item report received' : 'Signalement bien reçu') : ($en ? 'Return request received' : 'Demande de retour bien reçue');
        $what = $damage ? ($en ? 'your report of a damaged item' : 'votre signalement d’article abîmé') : ($en ? 'your return request' : 'votre demande de retour');
        $next = $damage
            ? ($en ? 'We will look at it and reply within 2 working days. Please keep the item and its packaging until then.'
                : 'Nous l’examinons et vous répondons sous 48 h ouvrées. Conservez l’article et son emballage d’ici là.')
            : ($en ? 'We will reply within 2 working days with the return address. Please do not send anything before that.'
                : 'Nous vous répondons sous 48 h ouvrées avec l’adresse de retour. Merci de ne rien envoyer avant.');

        $html = $this->layout($title,
            '<p>'.($en ? 'Hello '.$this->e($order->getCustomerName()).', we have received '.$what.' for order <strong>'.$ref.'</strong>:'
                : 'Bonjour '.$this->e($order->getCustomerName()).', nous avons bien reçu '.$what.' pour la commande <strong>'.$ref.'</strong> :').'</p>'
            .$list['html'].'<p>'.$this->e($next).'</p>');
        $text = ($en ? "Hello {$order->getCustomerName()},\n\nWe have received $what for order $ref:\n" : "Bonjour {$order->getCustomerName()},\n\nNous avons bien reçu $what pour la commande $ref :\n")
            .$list['text']."\n$next\n";
        $subject = $damage ? ($en ? 'Damaged item – order ' : 'Article abîmé – commande ') : ($en ? 'Return request – order ' : 'Demande de retour – commande ');
        $ok = $this->send($order->getCustomerEmail(), $order->getCustomerName(), $subject.$ref, $text, $html);

        $shop = $this->returnLines($r, 'fr');
        $photos = $r->getPhotos();
        $photosHtml = $photos === [] ? '' : '<p><strong>Photos :</strong> '.implode(' ', array_map(fn (string $u, int $k) => '<a href="'.$this->e($u).'">Photo '.($k + 1).'</a>', $photos, array_keys($photos))).'</p>';
        $this->send($shopEmail, 'Les galets d’Ambre', ($damage ? '[Article abîmé] ' : '[Retour demandé] ').$ref.' – '.$order->getCustomerName(),
            ($damage ? "Article abîmé signalé" : "Demande de retour (rétractation)")." pour la commande $ref ({$order->getCustomerName()} <{$order->getCustomerEmail()}>) :\n".$shop['text']
                .($r->getReason() ? "\n".($damage ? 'Description' : 'Motif')." : {$r->getReason()}\n" : '')
                .($photos === [] ? '' : "\nPhotos :\n".implode("\n", $photos)."\n")
                ."\nÀ traiter dans le back-office, page Retours.\n",
            $this->layout(($damage ? 'Article abîmé : ' : 'Retour demandé : ').$ref, '<p><strong>'.$this->e($order->getCustomerName()).'</strong> &lt;'.$this->e($order->getCustomerEmail()).'&gt; '
                .($damage ? 'signale un article abîmé :' : 'souhaite retourner :').'</p>'
                .$shop['html'].($r->getReason() ? '<p><strong>'.($damage ? 'Description' : 'Motif').' :</strong> '.$this->e($r->getReason()).'</p>' : '')
                .$photosHtml.'<p>À traiter dans le back-office, page Retours.</p>'),
            new Address($order->getCustomerEmail(), $order->getCustomerName()));

        return $ok;
    }

    /** Décision : acceptée (adresse de retour et instructions) ou refusée (motif) */
    public function sendReturnDecision(\App\Entity\ReturnRequest $r, ?string $returnAddress): bool
    {
        $order = $r->getOrder();
        $lang = $order->getLocale();
        $en = $lang === 'en';
        $ref = $order->getReference();
        $list = $this->returnLines($r, $lang);
        $note = $r->getNote() ? '<p style="white-space:pre-wrap;border-left:3px solid #e6d9c3;padding-left:12px">'.$this->e($r->getNote()).'</p>' : '';
        $noteText = $r->getNote() ? "\n{$r->getNote()}\n" : '';

        if ($r->getStatus() === \App\Entity\ReturnRequest::ACCEPTED) {
            $address = $returnAddress === null ? '' : '<p><strong>'.($en ? 'Return address' : 'Adresse de retour').'</strong><br>'.nl2br($this->e($returnAddress)).'</p>';
            $html = $this->layout($en ? 'Your return is accepted' : 'Votre retour est accepté',
                '<p>'.($en ? 'Hello '.$this->e($order->getCustomerName()).', your return for order <strong>'.$ref.'</strong> is accepted:'
                    : 'Bonjour '.$this->e($order->getCustomerName()).', votre retour pour la commande <strong>'.$ref.'</strong> est accepté :').'</p>'
                .$list['html'].$note.$address
                .'<p>'.($en ? 'Please pack the items carefully (pebbles are fragile), write your order number '.$ref.' on a note inside the parcel, and send it within 14 days. Return shipping costs are at your expense; we recommend a tracked parcel. You will be refunded as soon as we receive it.'
                    : 'Emballez soigneusement les articles (les galets sont fragiles), glissez dans le colis un papier avec le numéro de commande '.$ref.', et envoyez-le sous 14 jours. Les frais de retour sont à votre charge ; un envoi suivi est conseillé. Vous êtes remboursé(e) dès réception.').'</p>');
            $text = ($en ? "Hello {$order->getCustomerName()},\n\nYour return for order $ref is accepted:\n" : "Bonjour {$order->getCustomerName()},\n\nVotre retour pour la commande $ref est accepté :\n")
                .$list['text'].$noteText.($returnAddress === null ? '' : "\n".($en ? 'Return address:' : 'Adresse de retour :')."\n$returnAddress\n")
                ."\n".($en ? "Pack the items carefully, write $ref on a note inside the parcel and send it within 14 days (return shipping at your expense). You will be refunded as soon as we receive it.\n"
                    : "Emballez soigneusement les articles, glissez un papier avec $ref dans le colis et envoyez-le sous 14 jours (frais de retour à votre charge). Vous êtes remboursé(e) dès réception.\n");

            return $this->send($order->getCustomerEmail(), $order->getCustomerName(), ($en ? 'Return accepted – order ' : 'Retour accepté – commande ').$ref, $text, $html);
        }

        $html = $this->layout($en ? 'About your return request' : 'Votre demande de retour',
            '<p>'.($en ? 'Hello '.$this->e($order->getCustomerName()).', we cannot accept the return of these items from order <strong>'.$ref.'</strong>:'
                : 'Bonjour '.$this->e($order->getCustomerName()).', nous ne pouvons pas accepter le retour de ces articles de la commande <strong>'.$ref.'</strong> :').'</p>'
            .$list['html'].$note
            .'<p style="font-size:13px;color:#6b5f50">'.($en ? 'A question? Simply reply to this e-mail.' : 'Une question ? Répondez simplement à cet e-mail.').'</p>');
        $text = ($en ? "Hello {$order->getCustomerName()},\n\nWe cannot accept the return of these items from order $ref:\n" : "Bonjour {$order->getCustomerName()},\n\nNous ne pouvons pas accepter le retour de ces articles de la commande $ref :\n")
            .$list['text'].$noteText;

        return $this->send($order->getCustomerEmail(), $order->getCustomerName(), ($en ? 'Your return request – order ' : 'Votre demande de retour – commande ').$ref, $text, $html);
    }

    /** @return array{html: string, text: string} */
    private function returnLines(\App\Entity\ReturnRequest $r, string $lang): array
    {
        $items = $r->getOrder()->getItems();
        $rows = array_map(fn (array $i) => (int) $i['qty'].' × '.self::itemName($items[$i['index']] ?? ['name' => $i['name']], $lang), $r->getItems());

        return [
            'html' => '<ul style="padding-left:20px">'.implode('', array_map(fn (string $x) => '<li>'.$this->e($x).'</li>', $rows)).'</ul>',
            'text' => '- '.implode("\n- ", $rows)."\n",
        ];
    }

    /** Réservation d'atelier : rendez-vous, lieu et conditions d'annulation */
    private function workshopNote(Order $order, string $lang): string
    {
        $w = $order->getWorkshop();
        $en = $lang === 'en';
        $until = $w->getCancellableUntil();
        $untilLabel = $en ? $until->format('j F Y \a\t H:i') : $until->format('d/m/Y à H:i');
        $account = $this->siteUrl($lang, '/mon-compte', '/en/account');

        return '<p style="margin-top:20px"><strong>'.($en ? 'See you on ' : 'Rendez-vous le ').$this->e($w->whenLabel($lang)).'</strong><br>'
            .$this->e($w->getPlaceName()).'<br>'.$this->e($w->getAddress()).'</p>'
            .'<p style="font-size:13px;color:#6b5f50">'.($en
                ? 'All materials are provided. You can cancel and get a full refund until '.$this->e($untilLabel).' (Paris time) from your account (signed in with this e-mail address): <a href="'.$this->e($account).'">'.$this->e($account).'</a>. After that, please contact us.'
                : 'Tout le matériel est fourni. Vous pouvez annuler et être remboursé(e) jusqu’au '.$this->e($untilLabel).' depuis votre compte (avec cette adresse e-mail) : <a href="'.$this->e($account).'">'.$this->e($account).'</a>. Passé ce délai, écrivez-nous.').'</p>';
    }

    /** Liste d'attente : des places se sont libérées sur la session (premier qui réserve, premier servi) */
    public function sendWaitlistSeatFree(\App\Entity\WorkshopWaitlist $entry, int $seatsLeft): bool
    {
        $w = $entry->getWorkshop();
        $lang = $entry->getLang();
        $en = $lang === 'en';
        $url = $this->siteUrl($lang, '/ateliers/'.$w->getId(), '/en/workshops/'.$w->getId());
        $html = $this->layout($en ? 'A seat is available!' : 'Une place s’est libérée !',
            '<p>'.($en ? 'Hello '.$this->e($entry->getName()).', good news: ' : 'Bonjour '.$this->e($entry->getName()).', bonne nouvelle : ')
            .($en ? $seatsLeft.' seat(s) are now available for the workshop <strong>' : $seatsLeft.' place(s) viennent de se libérer pour l’atelier <strong>')
            .$this->e($w->getTitle()).'</strong> '.($en ? 'on ' : 'du ').$this->e($w->whenLabel($lang)).'.</p>'
            .'<p>'.($en ? 'Seats are not held: the first to book gets them.' : 'Les places ne sont pas bloquées : les premiers à réserver les obtiennent.').'</p>'
            .$this->button($url, $en ? 'Book now' : 'Réserver maintenant'));
        $text = ($en ? "Hello {$entry->getName()},\n\n$seatsLeft seat(s) are now available for the workshop “{$w->getTitle()}” on {$w->whenLabel('en')}. The first to book gets them:\n"
            : "Bonjour {$entry->getName()},\n\n$seatsLeft place(s) viennent de se libérer pour l’atelier « {$w->getTitle()} » du {$w->whenLabel('fr')}. Les premiers à réserver les obtiennent :\n").$url."\n";

        return $this->send($entry->getEmail(), $entry->getName(), $en ? 'A seat is available: '.$w->getTitle() : 'Une place s’est libérée : '.$w->getTitle(), $text, $html, direct: true);
    }

    /** Galet message : invitation à écrire le message à scanner (e-mail de confirmation) */
    private function giftMessageInvite(string $path, string $lang): string
    {
        $en = $lang === 'en';

        return '<div style="margin-top:22px;padding:14px 16px;border:1px dashed #c9a96e;border-radius:10px;background:#fffaf1">'
            .'<p style="margin:0 0 6px"><strong>'.($en ? '🎁 A gift? Add a message to scan' : '🎁 C’est un cadeau ? Ajoutez un message à scanner').'</strong></p>'
            .'<p style="margin:0;font-size:14px">'.($en
                ? 'Write a few words or record a voice message: we slip a card with a QR code into the parcel, and the recipient discovers your message by scanning it. You can change it until the parcel ships.'
                : 'Écrivez quelques mots ou enregistrez un message vocal : une carte avec un QR code sera glissée dans le colis, et la personne qui reçoit le galet découvrira votre message en la scannant. Modifiable jusqu’à l’expédition.').'</p>'
            .$this->button(rtrim($this->frontendUrl, '/').$path, $en ? 'Write my message' : 'Écrire mon message')
            .'</div>';
    }

    /** Le destinataire d'un galet message dit merci : e-mail à l'acheteur (le texte n'est pas conservé sur le site) */
    public function sendGiftMessageThanks(GiftMessage $m, string $text, ?string $name): bool
    {
        $order = $m->getOrder();
        $en = $order->getLocale() === 'en';
        $who = $name ?? $m->getToName();
        $title = $en
            ? ($who !== null ? $who.' says thank you!' : 'A thank-you for your message')
            : ($who !== null ? $who.' vous dit merci !' : 'Un merci pour votre message');
        $intro = $en
            ? 'The person who received your pebble discovered your message and left you a few words:'
            : 'La personne qui a reçu votre galet a découvert votre message et vous a laissé quelques mots :';
        $html = $this->layout($this->e($title),
            '<p>'.($en ? 'Hello ' : 'Bonjour ').$this->e($m->getFromName()).',</p><p>'.$intro.'</p>'
            .'<p style="white-space:pre-line;font-style:italic;border-left:3px solid #e6d9c3;padding-left:12px">« '.$this->e($text).' »</p>'
            .($who !== null ? '<p>— '.$this->e($who).'</p>' : '')
            .'<p style="font-size:13px;color:#6b5f50">'.($en ? 'Order ' : 'Commande ').$order->getReference().'. '.($en ? 'Your e-mail address was not shown to them.' : 'Votre adresse e-mail ne lui a pas été communiquée.').'</p>');
        $text = ($en ? 'Hello ' : 'Bonjour ').$m->getFromName().",

".$intro."

« ".$text." »
".($who !== null ? "— $who
" : '');

        return $this->send($order->getCustomerEmail(), $order->getCustomerName(), $title, $text, $html);
    }

    /** Petit message à glisser dans le colis cadeau (affiché seulement s'il y en a un) */
    private function giftMessageHtml(Order $order, string $lang = 'fr'): string
    {
        if (!$order->hasGiftWrap() || $order->getGiftMessage() === null) {
            return '';
        }

        return '<p style="margin-top:20px"><strong>'.($lang === 'en' ? 'Gift message' : 'Message cadeau').'</strong></p><p style="white-space:pre-wrap;border-left:3px solid #e6d9c3;padding-left:12px">'.$this->e($order->getGiftMessage()).'</p>';
    }

    private function giftMessageText(Order $order, string $lang = 'fr'): string
    {
        return ($order->hasGiftWrap() && $order->getGiftMessage() !== null) ? "\n".($lang === 'en' ? 'Gift message:' : 'Message cadeau :')."\n".$order->getGiftMessage()."\n" : '';
    }

    /** @return array{0: string, 1: string} lignes HTML et texte brut du récapitulatif */
    private function orderLines(Order $order, string $lang = 'fr'): array
    {
        $en = $lang === 'en';
        $html = '';
        $text = '';
        $row = function (string $label, string $amount, string $sub = '') use (&$html, &$text, $en): void {
            $html .= '<tr><td style="padding:4px 12px 4px 0">'.$this->e($label)
                .($sub !== '' ? '<br><span style="font-size:13px;color:#6b5f50">'.$this->e($sub).'</span>' : '').'</td><td style="text-align:right">'.$amount.'</td></tr>';
            $text .= '- '.$label.($sub !== '' ? " ($sub)" : '').($en ? ': ' : ' : ').$amount."\n";
        };
        foreach ($order->getItems() as $i) {
            $row((int) $i['qty'].' × '.self::itemName($i, $lang), $this->eur($i['price'] * $i['qty'], $lang), trim((string) ($i['custom']['summary'] ?? '')));
        }
        if ($order->hasGiftWrap()) {
            $row($en ? 'Gift wrapping' : 'Emballage cadeau', $order->getGiftWrapCents() > 0 ? $this->eur($order->getGiftWrapCents() / 100, $lang) : ($en ? 'free' : 'offert'));
        }
        $discounts = [
            [($en ? 'Bundle discount -' : 'Remise lot -').$order->getBundlePercent().' %', $order->getBundleCents()],
            [($en ? 'Promo code ' : 'Code promo ').$order->getPromoCode(), $order->getPromoCents()],
            [$en ? 'Gift card' : 'Carte cadeau', $order->getGiftCents()],
        ];
        foreach ($discounts as [$label, $cents]) {
            if ($cents > 0) {
                $row($label, '− '.$this->eur($cents / 100, $lang));
            }
        }
        if ($order->getShippingCountry() !== null) {
            $row(($en ? 'Delivery' : 'Livraison').($order->deliveryLabel($en) ? ' – '.$order->deliveryLabel($en) : ''), $order->getShippingCents() > 0 ? $this->eur($order->getShippingCents() / 100, $lang) : ($en ? 'free' : 'offerte'));
        }

        return [$html, $text];
    }

    /** Nom d'un article de commande dans la langue du client (le nom anglais est enregistré avec la commande quand il existe). */
    public static function itemName(array $item, string $lang): string
    {
        $en = trim((string) ($item['nameEn'] ?? ''));

        return $lang === 'en' && $en !== '' ? $en : (string) ($item['name'] ?? '');
    }

    // Accusé de réception pour le visiteur (langue du site au moment de l'envoi du formulaire)
    public function sendContactAck(ContactMessage $m): bool
    {
        if ($this->requestLang() === 'en') {
            $html = $this->layout('Thank you '.$this->e($m->getName()).', we have received your message',
                '<p>We usually reply within 2 working days.</p><p style="font-size:13px;color:#6b5f50">For your records, here is your message:</p>'
                .'<p style="white-space:pre-line;border-left:3px solid #e6d9c3;padding-left:12px">'.$this->e($m->getMessage()).'</p>');
            $text = "Thank you {$m->getName()}, we have received your message. We usually reply within 2 working days.\n\nYour message:\n{$m->getMessage()}\n";

            return $this->send($m->getEmail(), $m->getName(), 'We have received your message', $text, $html);
        }
        $html = $this->layout('Merci '.$this->e($m->getName()).', nous avons bien reçu votre message',
            '<p>Nous vous répondons en général sous 48 h ouvrées.</p><p style="font-size:13px;color:#6b5f50">Pour mémoire, voici votre message :</p>'
            .'<p style="white-space:pre-line;border-left:3px solid #e6d9c3;padding-left:12px">'.$this->e($m->getMessage()).'</p>');
        $text = "Merci {$m->getName()}, nous avons bien reçu votre message. Nous vous répondons en général sous 48 h ouvrées.\n\nVotre message :\n{$m->getMessage()}\n";

        return $this->send($m->getEmail(), $m->getName(), 'Nous avons bien reçu votre message', $text, $html);
    }


    private const QUOTE_LABELS_EN = [
        'project' => ['interieur' => 'Indoor', 'exterieur' => 'Outdoor'],
        'budget' => ['moins-500' => 'Under €500', '500-1000' => '€500 to €1,000', '1000-2500' => '€1,000 to €2,500', 'plus-2500' => 'Over €2,500', 'ne-sais-pas' => 'Not sure yet'],
    ];

    /** Résumé de la demande, en HTML (pour le client dans sa langue, et pour la boutique en français). */
    private function quoteSummary(QuoteRequest $q, bool $withPhotos, string $lang = 'fr'): string
    {
        $en = $lang === 'en';
        $none = $en ? 'not specified' : 'non précisé';
        $size = ($q->getWidthCm() && $q->getHeightCm()) ? $q->getWidthCm().' × '.$q->getHeightCm().' cm' : ($en ? 'not specified' : 'non précisées');
        $project = $en ? (self::QUOTE_LABELS_EN['project'][$q->getProjectType()] ?? $q->getProjectType()) : (QuoteRequest::PROJECT_LABELS[$q->getProjectType()] ?? $q->getProjectType());
        $budget = $q->getBudget()
            ? ($en ? (self::QUOTE_LABELS_EN['budget'][$q->getBudget()] ?? $q->getBudget()) : (QuoteRequest::BUDGET_LABELS[$q->getBudget()] ?? $q->getBudget()))
            : $none;
        $rows = $en
            ? ['Project type' => $project, 'Wall size' => $size, 'Location' => $q->getLocation() ?: $none, 'Budget' => $budget, 'Wanted by' => $q->getDesiredBy() ?: $none]
            : ['Type de projet' => $project, 'Dimensions du mur' => $size, 'Lieu' => $q->getLocation() ?: $none, 'Budget' => $budget, 'Pour quand' => $q->getDesiredBy() ?: $none];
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
        if ($withPhotos && $q->getSimulation() !== null) {
            $html .= '<p style="font-size:14px"><strong>Simulation de la fresque :</strong><br><a href="'.$this->e($q->getSimulation()).'"><img src="'.$this->e($q->getSimulation()).'" alt="" style="max-width:100%;width:420px;border-radius:8px"></a></p>';
        }

        return $html;
    }

    /** Accusé de réception envoyé à la personne qui demande un devis. */
    public function sendQuoteAck(QuoteRequest $q): bool
    {
        $ref = $q->getReference();
        if ($q->getLang() === 'en') {
            $html = $this->layout('Quote request '.$ref.' received',
                '<p>Hello '.$this->e($q->getName()).', thank you for your mural request. I will study it and reply with a quote, usually within <strong>3 working days</strong>.</p>'
                .$this->quoteSummary($q, false, 'en')
                .'<p style="font-size:13px;color:#6b5f50">Something to add? Simply reply to this e-mail.</p>');
            $text = "Hello {$q->getName()},\n\nThank you for your mural request ($ref). I will study it and reply with a quote, usually within 3 working days.\n\n"
                .'Type: '.(self::QUOTE_LABELS_EN['project'][$q->getProjectType()] ?? '')."\n".$q->getDescription()."\n";

            return $this->send($q->getEmail(), $q->getName(), 'Your quote request '.$ref, $text, $html);
        }
        $html = $this->layout('Demande de devis '.$ref.' bien reçue',
            '<p>Bonjour '.$this->e($q->getName()).', merci pour votre demande de fresque. Je l’étudie et je vous réponds avec un devis, en général sous <strong>3 jours ouvrés</strong>.</p>'
            .$this->quoteSummary($q, false)
            .'<p style="font-size:13px;color:#6b5f50">Une précision à ajouter ? Répondez simplement à cet e-mail.</p>');
        $text = "Bonjour {$q->getName()},\n\nMerci pour votre demande de fresque ($ref). Je l'étudie et je vous réponds avec un devis, en général sous 3 jours ouvrés.\n\n"
            .'Type : '.(QuoteRequest::PROJECT_LABELS[$q->getProjectType()] ?? '')."\n".$q->getDescription()."\n";

        return $this->send($q->getEmail(), $q->getName(), 'Votre demande de devis '.$ref, $text, $html);
    }

    /** Le devis chiffré, avec le lien de la page où régler l'acompte. */
    public function sendQuote(QuoteRequest $q): bool
    {
        $lang = $q->getLang();
        $en = $lang === 'en';
        $ref = $q->getReference();
        $amount = $this->eur(($q->getAmountCents() ?? 0) / 100, $lang);
        $deposit = ($q->depositCents() ?? 0) > 0 ? $this->eur($q->depositCents() / 100, $lang) : null;
        $url = $this->siteUrl($lang, '/devis/', '/en/quote/').$q->getPayToken();
        $tax = $en ? 'incl. VAT' : 'TTC';

        $html = $this->layout(($en ? 'Your quote ' : 'Votre devis ').$ref,
            '<p>'.($en ? 'Hello '.$this->e($q->getName()).', here is my quote for your mural project.' : 'Bonjour '.$this->e($q->getName()).', voici mon devis pour votre projet de fresque.').'</p>'
            .'<p style="font-size:20px"><strong>'.$amount.'</strong> <span style="font-size:13px;color:#6b5f50">'.$tax.'</span></p>'
            .($q->getQuoteMessage() ? '<p style="white-space:pre-wrap;border-left:3px solid #e6d9c3;padding-left:12px">'.$this->e($q->getQuoteMessage()).'</p>' : '')
            .($deposit !== null
                ? '<p>'.($en ? 'To book your slot, a deposit of <strong>'.$deposit.'</strong> ('.$q->getDepositPercent().' %) is payable online:'
                    : 'Pour réserver votre créneau, un acompte de <strong>'.$deposit.'</strong> ('.$q->getDepositPercent().' %) est à régler en ligne :').'</p>'
                  .$this->button($url, $en ? 'See the quote and pay the deposit' : 'Voir le devis et régler l’acompte')
                : '<p><a href="'.$this->e($url).'">'.($en ? 'See the quote online' : 'Voir le devis en ligne').'</a></p>')
            .'<p style="font-size:13px;color:#6b5f50">'.($en ? 'A question, something to adjust? Simply reply to this e-mail.' : 'Une question, un ajustement à demander ? Répondez simplement à cet e-mail.').'</p>');
        $text = $en
            ? "Hello {$q->getName()},\n\nHere is my quote for your mural project ($ref): $amount $tax.\n"
                .($q->getQuoteMessage() ? "\n{$q->getQuoteMessage()}\n" : '')
                .($deposit !== null ? "\nDeposit payable online: $deposit ({$q->getDepositPercent()} %).\n" : '')
                ."\nSee the quote: $url\n"
            : "Bonjour {$q->getName()},\n\nVoici mon devis pour votre projet de fresque ($ref) : $amount $tax.\n"
                .($q->getQuoteMessage() ? "\n{$q->getQuoteMessage()}\n" : '')
                .($deposit !== null ? "\nAcompte à régler en ligne : $deposit ({$q->getDepositPercent()} %).\n" : '')
                ."\nVoir le devis : $url\n";

        return $this->send($q->getEmail(), $q->getName(), ($en ? 'Your quote ' : 'Votre devis ').$ref, $text, $html);
    }

    /** Acompte reçu : confirmation au client (dans sa langue, facture d'acompte jointe) et alerte à la boutique (en français). */
    public function sendDepositReceived(QuoteRequest $q, string $shopEmail, ?array $invoicePdf = null): bool
    {
        $this->push?->notify('orders', '🎨 Acompte payé', $q->getReference().' – '.$q->getName().' – '.$this->eur(($q->depositCents() ?? 0) / 100), '/admin/devis?q='.$q->getReference().'&open='.$q->getReference());
        $lang = $q->getLang();
        $ref = $q->getReference();
        $deposit = $this->eur(($q->depositCents() ?? 0) / 100, $lang);
        $attached = $invoicePdf !== null;
        if ($lang === 'en') {
            $html = $this->layout('Deposit received, thank you!',
                '<p>Hello '.$this->e($q->getName()).', I have received your deposit of <strong>'.$deposit.'</strong> for the mural <strong>'.$ref.'</strong>. Your project is booked.</p>'
                .'<p>I will write to you very soon to agree on the details and the date together.</p>'
                .($attached ? '<p style="font-size:13px;color:#6b5f50">Your deposit invoice is attached (French invoice with English labels).</p>' : ''));
            $ok = $this->send($q->getEmail(), $q->getName(), 'Deposit received – '.$ref, "Hello {$q->getName()},\n\nI have received your deposit of $deposit for the mural $ref. Your project is booked: I will write to you very soon to agree on the details and the date.\n"
                .($attached ? "\nYour deposit invoice is attached.\n" : ''), $html, null, $invoicePdf);
        } else {
            $html = $this->layout('Acompte reçu, merci !',
                '<p>Bonjour '.$this->e($q->getName()).', j’ai bien reçu votre acompte de <strong>'.$deposit.'</strong> pour la fresque <strong>'.$ref.'</strong>. Votre projet est réservé.</p>'
                .'<p>Je vous écris très vite pour convenir ensemble des détails et de la date.</p>'
                .($attached ? '<p style="font-size:13px;color:#6b5f50">Vous trouverez votre facture d’acompte en pièce jointe.</p>' : ''));
            $ok = $this->send($q->getEmail(), $q->getName(), 'Acompte reçu – '.$ref, "Bonjour {$q->getName()},\n\nJ'ai bien reçu votre acompte de $deposit pour la fresque $ref. Votre projet est réservé : je vous écris très vite pour convenir des détails et de la date.\n"
                .($attached ? "\nVotre facture d'acompte est en pièce jointe.\n" : ''), $html, null, $invoicePdf);
        }

        $shopDeposit = $this->eur(($q->depositCents() ?? 0) / 100);
        $number = $q->getDepositInvoiceNumber();
        $this->send($shopEmail, 'Les galets d’Ambre', '[Acompte payé] '.$ref.' – '.$shopDeposit,
            "Acompte de $shopDeposit reçu pour le devis $ref ({$q->getName()} <{$q->getEmail()}>).\n".($number ? "Facture d'acompte $number envoyée au client (copie jointe).\n" : ''),
            $this->layout('Acompte payé : '.$ref, '<p><strong>'.$this->e($q->getName()).'</strong> &lt;'.$this->e($q->getEmail()).'&gt; a réglé l’acompte de <strong>'.$shopDeposit.'</strong>.</p>'
                .($number ? '<p>Facture d’acompte <strong>'.$number.'</strong> envoyée au client (copie jointe).</p>' : '')),
            new Address($q->getEmail(), $q->getName()), $invoicePdf);

        return $ok;
    }

    /** Fresque terminée : lien pour régler le solde en ligne (relance possible avec le même e-mail). */
    public function sendBalanceRequest(QuoteRequest $q, ?string $message = null): bool
    {
        $lang = $q->getLang();
        $en = $lang === 'en';
        $ref = $q->getReference();
        $balance = $this->eur(($q->balanceCents() ?? 0) / 100, $lang);
        $total = $this->eur(($q->getAmountCents() ?? 0) / 100, $lang);
        $deposit = $q->paidDepositCents() > 0 ? $this->eur($q->paidDepositCents() / 100, $lang) : null;
        $url = $this->siteUrl($lang, '/devis/', '/en/quote/').$q->getPayToken();
        $message = $message !== null && trim($message) !== '' ? trim($message) : null;

        $html = $this->layout($en ? 'Your mural is finished!' : 'Votre fresque est terminée !',
            '<p>'.($en ? 'Hello '.$this->e($q->getName()).', thank you for your trust: your mural <strong>'.$ref.'</strong> is finished.'
                : 'Bonjour '.$this->e($q->getName()).', merci pour votre confiance : votre fresque <strong>'.$ref.'</strong> est terminée.').'</p>'
            .($message !== null ? '<p style="white-space:pre-wrap;border-left:3px solid #e6d9c3;padding-left:12px">'.$this->e($message).'</p>' : '')
            .'<p>'.($en ? 'Total price: '.$total.($deposit !== null ? ', deposit already paid: '.$deposit : '').'. <strong>Balance to pay: '.$balance.'</strong>.'
                : 'Prix total : '.$total.($deposit !== null ? ', acompte déjà réglé : '.$deposit : '').'. <strong>Solde à régler : '.$balance.'</strong>.').'</p>'
            .$this->button($url, $en ? 'Pay the balance online' : 'Régler le solde en ligne')
            .'<p style="font-size:13px;color:#6b5f50">'.($en ? 'Your invoice will be sent to you as soon as the payment is received. A question? Simply reply to this e-mail.'
                : 'Votre facture vous sera envoyée dès réception du paiement. Une question ? Répondez simplement à cet e-mail.').'</p>');
        $text = ($en
            ? "Hello {$q->getName()},\n\nYour mural $ref is finished, thank you for your trust!\n".($message !== null ? "\n$message\n" : '')
                ."\nTotal price: $total".($deposit !== null ? ", deposit already paid: $deposit" : '').".\nBalance to pay: $balance\n\nPay online: $url\n"
            : "Bonjour {$q->getName()},\n\nVotre fresque $ref est terminée, merci pour votre confiance !\n".($message !== null ? "\n$message\n" : '')
                ."\nPrix total : $total".($deposit !== null ? ", acompte déjà réglé : $deposit" : '').".\nSolde à régler : $balance\n\nRégler en ligne : $url\n");

        return $this->send($q->getEmail(), $q->getName(), ($en ? 'Balance of your mural ' : 'Solde de votre fresque ').$ref, $text, $html);
    }

    /** Solde reçu : remerciement au client avec la facture de solde, et alerte à la boutique. */
    public function sendBalanceReceived(QuoteRequest $q, string $shopEmail, ?array $invoicePdf = null): bool
    {
        $this->push?->notify('orders', '🎨 Solde payé', $q->getReference().' – '.$q->getName().' – '.$this->eur(($q->balanceCents() ?? 0) / 100), '/admin/devis?q='.$q->getReference().'&open='.$q->getReference());
        $lang = $q->getLang();
        $en = $lang === 'en';
        $ref = $q->getReference();
        $balance = $this->eur(($q->balanceCents() ?? 0) / 100, $lang);
        $attached = $invoicePdf !== null;

        $html = $this->layout($en ? 'Payment received, thank you!' : 'Paiement reçu, merci !',
            '<p>'.($en ? 'Hello '.$this->e($q->getName()).', I have received the balance of <strong>'.$balance.'</strong> for the mural <strong>'.$ref.'</strong>. Thank you so much, I hope it will bring you joy for a long time!'
                : 'Bonjour '.$this->e($q->getName()).', j’ai bien reçu le solde de <strong>'.$balance.'</strong> pour la fresque <strong>'.$ref.'</strong>. Merci infiniment, j’espère qu’elle vous apportera de la joie longtemps !').'</p>'
            .($attached ? '<p style="font-size:13px;color:#6b5f50">'.($en ? 'Your invoice is attached (French invoice with English labels).' : 'Vous trouverez votre facture en pièce jointe.').'</p>' : ''));
        $text = $en
            ? "Hello {$q->getName()},\n\nI have received the balance of $balance for the mural $ref. Thank you so much!\n".($attached ? "\nYour invoice is attached.\n" : '')
            : "Bonjour {$q->getName()},\n\nJ'ai bien reçu le solde de $balance pour la fresque $ref. Merci infiniment !\n".($attached ? "\nVotre facture est en pièce jointe.\n" : '');
        $ok = $this->send($q->getEmail(), $q->getName(), ($en ? 'Payment received – ' : 'Paiement reçu – ').$ref, $text, $html, null, $invoicePdf);

        $shopBalance = $this->eur(($q->balanceCents() ?? 0) / 100);
        $number = $q->getBalanceInvoiceNumber();
        $this->send($shopEmail, 'Les galets d’Ambre', '[Solde payé] '.$ref.' – '.$shopBalance,
            "Solde de $shopBalance reçu pour le devis $ref ({$q->getName()} <{$q->getEmail()}>).\n".($number ? "Facture de solde $number envoyée au client (copie jointe).\n" : ''),
            $this->layout('Solde payé : '.$ref, '<p><strong>'.$this->e($q->getName()).'</strong> &lt;'.$this->e($q->getEmail()).'&gt; a réglé le solde de <strong>'.$shopBalance.'</strong>.</p>'
                .($number ? '<p>Facture de solde <strong>'.$number.'</strong> envoyée au client (copie jointe).</p>' : '')),
            new Address($q->getEmail(), $q->getName()), $invoicePdf);

        return $ok;
    }

    // « Mot de passe oublié » : lien vers la page du site ; le jeton est dans le FRAGMENT (#…), jamais envoyé à un serveur
    public function sendPasswordReset(User $user, string $token, string $lang = 'fr'): bool
    {
        $url = $this->siteUrl($lang, '/nouveau-mot-de-passe', '/en/reset-password').'#token='.$token;
        $name = $this->e($user->getName());
        if ($lang === 'en') {
            $html = $this->layout("Hello $name,", '<p>You asked to reset the password of your Les galets d’Ambre account.</p>'
                .$this->button($url, 'Choose a new password')
                .'<p style="font-size:13px;color:#6b5f50">This link is valid for 1 hour and can only be used once. If the button does not work, copy this address into your browser:<br>'.$this->e($url).'</p>'
                .'<p style="font-size:13px;color:#6b5f50">Didn’t ask for this? Ignore this message: your password stays unchanged.</p>');
            $text = "Hello {$user->getName()},\n\nTo choose a new password (link valid for 1 hour, single use):\n$url\n\nDidn't ask for this? Ignore this message: your password stays unchanged.\n";

            return $this->send($user->getEmail(), $user->getName(), 'Reset your password', $text, $html);
        }
        $html = $this->layout("Bonjour $name,", '<p>Vous avez demandé à réinitialiser le mot de passe de votre compte Les galets d’Ambre.</p>'
            .$this->button($url, 'Choisir un nouveau mot de passe')
            .'<p style="font-size:13px;color:#6b5f50">Ce lien est valable 1 heure et ne peut servir qu’une fois. Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur :<br>'.$this->e($url).'</p>'
            .'<p style="font-size:13px;color:#6b5f50">Vous n’êtes pas à l’origine de cette demande ? Ignorez ce message : votre mot de passe reste inchangé.</p>');
        $text = "Bonjour {$user->getName()},\n\nPour choisir un nouveau mot de passe (lien valable 1 heure, usage unique) :\n$url\n\nVous n'êtes pas à l'origine de cette demande ? Ignorez ce message : votre mot de passe reste inchangé.\n";

        return $this->send($user->getEmail(), $user->getName(), 'Réinitialisation de votre mot de passe', $text, $html);
    }

    // Colis expédié : transporteur, numéro de suivi et lien (si renseignés dans le back-office)
    public function sendShipped(Order $order): bool
    {
        $lang = $order->getLocale();
        $en = $lang === 'en';
        [$lines, $textLines] = $this->orderLines($order, $lang);
        [$addressTitle, $address] = $this->delivery($order, $en);
        $carrier = (string) $order->getCarrier();
        $number = (string) $order->getTrackingNumber();
        $url = (string) $order->getTrackingUrl();
        $ref = $order->getReference();
        $colon = $en ? ':' : ' :';
        [$certHtml, $certText] = $this->certificateLinks($order, $lang);

        $track = '';
        $trackText = '';
        if ($number !== '') {
            $carrierName = $carrier !== '' ? $carrier : ($en ? 'parcel' : 'colis');
            $track = '<p><strong>'.($en ? 'Carrier' : 'Transporteur').$colon.'</strong> '.$this->e($carrierName).'<br><strong>'.($en ? 'Tracking number' : 'Numéro de suivi').$colon.'</strong> '.$this->e($number).'</p>';
            $trackText = ($en ? 'Carrier' : 'Transporteur')."$colon $carrierName\n".($en ? 'Tracking number' : 'Numéro de suivi')."$colon $number\n";
            if ($url !== '') {
                $track .= $this->button($url, $en ? 'Track my parcel' : 'Suivre mon colis');
                $trackText .= ($en ? 'Track my parcel' : 'Suivre mon colis')."$colon $url\n";
            }
        }
        $html = $this->layout($en ? 'Your order is on its way!' : 'Votre commande est en route !',
            '<p>'.($en ? 'Hello '.$this->e($order->getCustomerName()).', your order <strong>'.$ref.'</strong> has just been shipped.'
                : 'Bonjour '.$this->e($order->getCustomerName()).', votre commande <strong>'.$ref.'</strong> vient d’être expédiée.').'</p>'.$track
            .'<table style="border-collapse:collapse;font-size:15px">'.$lines.'</table>'
            .($address === [] ? '' : '<p style="margin-top:20px"><strong>'.$addressTitle.'</strong><br>'.implode('<br>', array_map($this->e(...), $address)).'</p>')
            .$certHtml
            .'<p style="font-size:13px;color:#6b5f50">'.($en ? 'Each pebble is carefully packed. A problem on delivery? Simply reply to this e-mail.' : 'Chaque galet est emballé avec soin. Un problème à la réception ? Répondez simplement à cet e-mail.').'</p>');
        $text = ($en ? "Hello {$order->getCustomerName()},\n\nYour order $ref has just been shipped.\n\n" : "Bonjour {$order->getCustomerName()},\n\nVotre commande $ref vient d'être expédiée.\n\n")
            ."$trackText\n$textLines"
            .($address === [] ? '' : "\n$addressTitle".($en ? ':' : ' :')."\n".implode("\n", $address)."\n")
            .$certText;

        return $this->send($order->getCustomerEmail(), $order->getCustomerName(), $en ? "Your order $ref has shipped" : "Votre commande $ref est expédiée", $text, $html);
    }

    // Remboursement effectué
    /** @param array{0: string, 1: string}|null $creditNotePdf [contenu, nom du fichier] : avoir joint */
    public function sendRefund(Order $order, ?array $creditNotePdf = null): bool
    {
        $lang = $order->getLocale();
        $ref = $order->getReference();
        $amount = $this->eur($order->getFinalRefundCents() / 100, $lang); // après des remboursements partiels : le solde
        $w = $order->getWorkshop();
        if ($w !== null) {
            $why = $w->getCancelledAt() !== null
                ? ($lang === 'en' ? 'We are sorry: we had to cancel the workshop “'.$w->getTitle().'” on '.$w->whenLabel('en').'. Your booking is fully refunded.'
                    : 'Nous sommes désolés : nous avons dû annuler l’atelier « '.$w->getTitle().' » du '.$w->whenLabel('fr').'. Votre réservation est entièrement remboursée.')
                : ($lang === 'en' ? 'Your booking for the workshop “'.$w->getTitle().'” on '.$w->whenLabel('en').' is cancelled.'
                    : 'Votre réservation pour l’atelier « '.$w->getTitle().' » du '.$w->whenLabel('fr').' est annulée.');
        }
        if ($lang === 'en') {
            $html = $this->layout($w !== null ? 'Your booking has been refunded' : 'Your order has been refunded',
                ($w !== null ? '<p>'.$this->e($why).'</p>' : '')
                .'<p>Hello '.$this->e($order->getCustomerName()).', we have refunded your order <strong>'.$ref.'</strong>: <strong>'.$amount.'</strong>.</p>'
                .'<p>The amount will be credited back to your original payment method within 5 to 10 working days, depending on your bank.</p>'
                .($creditNotePdf !== null ? '<p>The corresponding credit note is attached (French document with English labels).</p>' : '')
                .'<p style="font-size:13px;color:#6b5f50">A question? Simply reply to this e-mail.</p>');
            $text = "Hello {$order->getCustomerName()},\n\nWe have refunded your order $ref: $amount.\nThe amount will be credited back to your original payment method within 5 to 10 working days, depending on your bank.\n";

            return $this->send($order->getCustomerEmail(), $order->getCustomerName(), 'Refund of your order '.$ref, $text, $html, null, $creditNotePdf);
        }
        $html = $this->layout($w !== null ? 'Votre réservation a été remboursée' : 'Votre commande a été remboursée',
            ($w !== null ? '<p>'.$this->e($why).'</p>' : '')
            .'<p>Bonjour '.$this->e($order->getCustomerName()).', nous avons remboursé votre commande <strong>'.$ref.'</strong> : <strong>'.$amount.'</strong>.</p>'
            .'<p>Le montant revient sur votre moyen de paiement d’origine sous 5 à 10 jours ouvrés, selon votre banque.</p>'
            .($creditNotePdf !== null ? '<p>Vous trouverez l’avoir correspondant en pièce jointe.</p>' : '')
            .'<p style="font-size:13px;color:#6b5f50">Une question ? Répondez simplement à cet e-mail.</p>');
        $text = "Bonjour {$order->getCustomerName()},\n\nNous avons remboursé votre commande $ref : $amount.\nLe montant revient sur votre moyen de paiement d'origine sous 5 à 10 jours ouvrés, selon votre banque.\n";

        return $this->send($order->getCustomerEmail(), $order->getCustomerName(), 'Remboursement de votre commande '.$ref, $text, $html, null, $creditNotePdf);
    }

    /** Langue du site pendant la requête en cours (le React envoie Accept-Language : fr ou en) ; « fr » hors requête (tâches planifiées). */
    private function requestLang(): string
    {
        return $this->requests->getCurrentRequest()?->getPreferredLanguage(['fr', 'en']) === 'en' ? 'en' : 'fr';
    }

    /** Adresse d'une page du site dans la bonne langue */
    private function siteUrl(string $lang, string $frPath, string $enPath): string
    {
        return rtrim($this->frontendUrl, '/').($lang === 'en' ? $enPath : $frPath);
    }

    private function button(string $url, string $label): string
    {
        return '<p style="margin:24px 0"><a href="'.$this->e($url).'" style="background:#0f2a6b;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">'.$this->e($label).'</a></p>';
    }


    // Prévient la boutique qu'une commande vient d'être payée (à préparer et expédier)
    public function sendNewOrderNotification(Order $order, string $shopEmail): bool
    {
        $this->push?->notify('orders', '📦 Nouvelle commande', $order->getReference().' – '.$order->getCustomerName().' – '.$this->eur($order->getTotalCents() / 100),
            '/admin/commandes?q='.$order->getReference().'&open='.$order->getReference());
        [$lines, $textLines] = $this->orderLines($order);
        $total = $this->eur($order->getTotalCents() / 100);
        $address = $order->isRelay() ? $order->relayLines() : $this->addressLines($order->getShippingAddress());
        $shipTo = $order->isRelay() ? 'À expédier en point relais Mondial Relay'.($order->getPhone() ? ' (tél. client : '.$order->getPhone().')' : '') : 'À expédier à';
        $html = $this->layout('Nouvelle commande payée : '.$order->getReference(),
            '<p><strong>'.$this->e($order->getCustomerName()).'</strong> &lt;'.$this->e($order->getCustomerEmail()).'&gt;</p>'
            .'<table style="border-collapse:collapse;font-size:15px">'.$lines
            .'<tr><td style="padding-top:10px"><strong>Total payé</strong></td><td style="text-align:right;padding-top:10px"><strong>'.$total.'</strong></td></tr></table>'
            .($address === [] ? '' : '<p style="margin-top:20px"><strong>'.$this->e($shipTo).'</strong><br>'.implode('<br>', array_map($this->e(...), $address)).'</p>')
            .$this->giftMessageHtml($order));
        $text = "Nouvelle commande payée {$order->getReference()}\n{$order->getCustomerName()} <{$order->getCustomerEmail()}>\n\n$textLines\nTotal payé : $total\n"
            .($address === [] ? '' : "\n$shipTo :\n".implode("\n", $address)."\n")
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

    /** @return string[] */
    /**
     * Liens vers les certificats d'authenticité de la commande (e-mail d'expédition), s'il y en a.
     *
     * @return array{0: string, 1: string}
     */
    private function certificateLinks(Order $order, string $lang): array
    {
        $list = array_filter($this->certificates?->forOrder($order->getReference()) ?? [], static fn ($c) => !$c->isRevoked());
        if ($list === []) {
            return ['', ''];
        }
        $en = $lang === 'en';
        $links = array_map(fn ($c) => [$c->getPieceName().' — n° '.$c->getNumber(), $this->siteUrl($lang, '/certificat/', '/en/certificate/').$c->getCode()], $list);
        $title = $en ? 'Certificate of authenticity' : (\count($list) > 1 ? 'Vos certificats d’authenticité' : 'Votre certificat d’authenticité');

        return [
            '<p style="margin-top:20px"><strong>'.$title.'</strong><br>'.implode('<br>', array_map(fn ($l) => '<a href="'.$this->e($l[1]).'">'.$this->e($l[0]).'</a>', $links)).'</p>',
            "\n$title".($en ? ':' : ' :')."\n".implode("\n", array_map(static fn ($l) => $l[0].' : '.$l[1], $links))."\n",
        ];
    }

    /** Titre et lignes du bloc « livraison » : point relais choisi, sinon adresse saisie chez Stripe. @return array{0: string, 1: string[]} */
    private function delivery(Order $order, bool $en): array
    {
        if ($order->isRelay() && $order->relayLines() !== []) {
            return [$en ? 'Your Mondial Relay pick-up point' : 'Votre point relais Mondial Relay', $order->relayLines()];
        }

        return [$en ? 'Delivery address' : 'Adresse de livraison', $this->addressLines($order->getShippingAddress())];
    }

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
        $this->push?->notify('messages', '✉️ Nouveau message', $m->getName().' – '.$m->getSubjectLabel(), '/admin/messages');
        $html = $this->layout('Nouveau message : '.$this->e($m->getSubjectLabel()),
            '<p><strong>'.$this->e($m->getName()).'</strong> &lt;'.$this->e($m->getEmail()).'&gt;</p>'
            .'<p style="white-space:pre-line">'.$this->e($m->getMessage()).'</p>'
            .'<p style="font-size:13px;color:#6b5f50">Répondez simplement à cet e-mail pour écrire au visiteur.</p>');
        $text = "Nouveau message ({$m->getSubjectLabel()})\nDe : {$m->getName()} <{$m->getEmail()}>\n\n{$m->getMessage()}\n";

        return $this->send($shopEmail, 'Les galets d’Ambre', '[Contact] '.$m->getSubjectLabel().' – '.$m->getName(), $text, $html,
            new Address($m->getEmail(), $m->getName()));
    }

    // ---- Devis de fresque -------------------------------------------------------------------------------------------------

    /** Prévient la boutique d'une nouvelle demande (la réponse va directement au client). */
    public function sendQuoteNotification(QuoteRequest $q, string $shopEmail): bool
    {
        $this->push?->notify('quotes', '🖌️ Demande de devis', $q->getReference().' – '.$q->getName(), '/admin/devis?q='.$q->getReference().'&open='.$q->getReference());
        $html = $this->layout('Nouvelle demande de devis '.$q->getReference(),
            '<p><strong>'.$this->e($q->getName()).'</strong> &lt;'.$this->e($q->getEmail()).'&gt;'.($q->getPhone() ? ' — '.$this->e($q->getPhone()) : '').'</p>'
            .$this->quoteSummary($q, true));
        $text = "Nouvelle demande de devis {$q->getReference()}\n{$q->getName()} <{$q->getEmail()}>\n\n{$q->getDescription()}\n\n".implode("\n", $q->getPhotos())."\n";

        return $this->send($shopEmail, 'Les galets d’Ambre', '[Devis] '.$q->getReference().' – '.$q->getName(), $text, $html, new Address($q->getEmail(), $q->getName()));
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
    /** Parrainage : le filleul a commandé, le parrain reçoit son bon d'achat (carte cadeau) */
    public function sendReferralReward(GiftCard $card, User $referrer, Order $order): bool
    {
        $amount = $this->eur($card->getInitialCents() / 100);
        $friend = Review::displayName($order->getCustomerName());
        $expires = $card->getExpiresAt()?->setTimezone(new \DateTimeZone('Europe/Paris'))->format('d/m/Y');
        $url = rtrim($this->frontendUrl, '/').'/produits';
        $html = $this->layout('Merci pour votre parrainage !',
            '<p>Bonjour '.$this->e($referrer->getName()).', <strong>'.$this->e($friend).'</strong> vient de passer sa première commande grâce à votre code de parrainage. Merci de faire connaître mes galets !</p>'
            .'<p>Voici votre bon d’achat de <strong>'.$amount.'</strong>, à saisir dans le panier (champ « code promo ou carte cadeau ») :</p>'
            .'<p style="font-size:22px;font-weight:700;letter-spacing:2px;text-align:center;padding:14px;border:2px dashed #c9a96e;border-radius:12px">'.$this->e($card->getCode()).'</p>'
            .($expires ? '<p style="font-size:13px;color:#6b5f50">Valable jusqu’au '.$expires.', en une ou plusieurs fois.</p>' : '')
            .$this->button($url, 'Découvrir la boutique'));
        $text = "Bonjour {$referrer->getName()},\n\n$friend vient de passer sa première commande grâce à votre code de parrainage. Merci !\n\n"
            ."Votre bon d'achat de $amount : {$card->getCode()}\n".($expires ? "Valable jusqu'au $expires.\n" : '')."\nBoutique : $url\n";

        return $this->send($referrer->getEmail(), $referrer->getName(), 'Merci pour votre parrainage : votre bon d’achat de '.$amount, $text, $html);
    }

    /** Vote du prochain motif : le galet gagnant est en vente (votants qui l'ont demandé) */
    public function sendPollWinner(PollVote $vote, Poll $poll, Product $product): bool
    {
        $email = $vote->getEmail();
        if ($email === null) {
            return false;
        }
        $en = $vote->getLang() === 'en';
        $winner = '';
        $max = -1;
        foreach ($poll->getOptions() as $o) {
            if ($o->getVotes() > $max) {
                $max = $o->getVotes();
                $winner = ($en ? ($o->getLabelEn() ?: $o->getLabel()) : $o->getLabel());
            }
        }
        $chose = $vote->getOption()->getVotes() === $max;
        $url = $this->siteUrl($vote->getLang(), '/produits/'.$product->getId(), '/en/shop/'.$product->getId());
        $image = null;
        foreach ($product->getImages() as $img) {
            if (!empty($img['src'])) {
                $image = (string) $img['src'];
                break;
            }
        }
        $title = $en ? 'The pebble you voted for is here!' : 'Le galet choisi par les votes est en vente !';
        $intro = $en
            ? ($chose ? 'You voted for it, and it won: « '.$this->e($winner).' » is now painted and on sale.' : 'The votes have spoken: « '.$this->e($winner).' » is now painted and on sale.')
            : ($chose ? 'Vous avez voté pour lui, et il a gagné : « '.$this->e($winner).' » est peint et en vente.' : 'Les votes ont parlé : « '.$this->e($winner).' » est peint et en vente.');
        $html = $this->layout($title, '<p>'.$intro.'</p>'
            .($image !== null ? '<p><img src="'.$this->e($image).'" alt="" style="max-width:100%;width:280px;border-radius:12px"></p>' : '')
            .'<p>'.($en ? 'As promised, you are among the first to know. Each piece is unique: don’t wait too long!' : 'Comme promis, vous êtes parmi les premiers prévenus. Chaque pièce est unique : ne tardez pas trop !').'</p>'
            .$this->button($url, $en ? 'See the pebble' : 'Voir le galet')
            .'<p style="font-size:13px;color:#6b5f50">'.($en ? 'You asked to be notified when voting. This is the only e-mail: your address has now been deleted.' : 'Vous avez demandé à être prévenu·e en votant. C’est le seul e-mail : votre adresse est maintenant effacée.').'</p>');
        $text = strip_tags(str_replace('&amp;', '&', $intro))."\n\n$url\n";

        return $this->send($email, '', $title, $text, $html);
    }

    /** « Ma collection » : palier franchi (5 ou 10 galets), avec le bon d'achat offert */
    public function sendCollectionReward(User $user, string $badge, string $emoji, int $pebbles, ?GiftCard $card): bool
    {
        if ($card === null) {
            return false;
        }
        $amount = $this->eur($card->getInitialCents() / 100);
        $title = $badge === 'bigCollector' ? 'Grand collectionneur' : 'Collectionneur';
        $expires = $card->getExpiresAt()?->setTimezone(new \DateTimeZone('Europe/Paris'))->format('d/m/Y');
        $url = rtrim($this->frontendUrl, '/').'/mon-compte?onglet=collection';
        $html = $this->layout($emoji.' Bravo, vous êtes '.$title.' !',
            '<p>Bonjour '.$this->e($user->getName()).', votre collection compte maintenant <strong>'.$pebbles.' galets</strong> peints à la main. Merci pour votre fidélité !</p>'
            .'<p>Pour fêter ça, voici un bon d’achat de <strong>'.$amount.'</strong>, à saisir dans le panier (champ « code promo ou carte cadeau ») :</p>'
            .'<p style="font-size:22px;font-weight:700;letter-spacing:2px;text-align:center;padding:14px;border:2px dashed #c9a96e;border-radius:12px">'.$this->e($card->getCode()).'</p>'
            .($expires ? '<p style="font-size:13px;color:#6b5f50">Valable jusqu’au '.$expires.', en une ou plusieurs fois.</p>' : '')
            .$this->button($url, 'Voir ma collection'));
        $text = "Bonjour {$user->getName()},\n\nVotre collection compte maintenant $pebbles galets : bravo, vous êtes $title !\n\n"
            ."Votre bon d'achat de $amount : {$card->getCode()}\n".($expires ? "Valable jusqu'au $expires.\n" : '')."\nMa collection : $url\n";

        return $this->send($user->getEmail(), $user->getName(), $emoji.' Bravo, vous êtes '.$title.' : un bon d’achat de '.$amount.' pour vous', $text, $html);
    }

    /** Défi ricochets : le bon d'achat d'un gagnant du mois ($month = AAAA-MM) */
    public function sendRicochetReward(User $user, string $code, float $amount, float $minOrder, \DateTimeImmutable $endsAt, int $score, int $rank, string $month, bool $direct = false, string $lang = 'fr'): bool
    {
        $en = $lang === 'en';
        [$y, $m] = array_map('intval', explode('-', $month));
        $names = $en ? ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']
            : ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $label = ($names[$m - 1] ?? $month).' '.$y;
        $a = $this->eur($amount, $lang);
        $min = $minOrder > 0 ? $this->eur($minOrder, $lang) : null;
        $until = $endsAt->setTimezone(new \DateTimeZone('Europe/Paris'))->format($en ? 'd M Y' : 'd/m/Y');
        $url = rtrim($this->frontendUrl, '/').($en ? '/en/shop' : '/produits');
        $title = $en ? 'Stone-skipping challenge: you won!' : 'Défi ricochets : vous avez gagné !';
        $place = $rank === 1 ? ($en ? 'first place' : 'la première place') : ($en ? "place no. $rank" : "la place n° $rank");
        $intro = $en
            ? 'Hello '.$this->e($user->getName()).', with <strong>'.$score.' skips</strong> you took '.$place.' in the '.$label.' challenge. Here is your <strong>'.$a.'</strong> voucher, to enter in the cart (“promo code or gift card” field):'
            : 'Bonjour '.$this->e($user->getName()).', avec <strong>'.$score.' ricochets</strong>, vous avez pris '.$place.' du défi de '.$label.'. Voici votre bon de <strong>'.$a.'</strong>, à saisir dans le panier (champ « code promo ou carte cadeau ») :';
        $terms = $en
            ? 'Single use'.($min ? ', from '.$min.' of items' : '').', valid until '.$until.'. A new challenge has already started…'
            : 'Valable une fois'.($min ? ', dès '.$min.' d’articles' : '').', jusqu’au '.$until.'. Le défi du mois a déjà recommencé…';
        $html = $this->layout('🏆 '.$title,
            '<p>'.$intro.'</p>'
            .'<p style="font-size:22px;font-weight:700;letter-spacing:2px;text-align:center;padding:14px;border:2px dashed #c9a96e;border-radius:12px">'.$this->e($code).'</p>'
            .'<p style="font-size:13px;color:#6b5f50">'.$terms.'</p>'
            .$this->button($url, $en ? 'Visit the shop' : 'Découvrir la boutique'));
        $text = strip_tags(html_entity_decode($intro))."\n\n$code\n".strip_tags($terms)."\n\n$url\n";

        return $this->send($user->getEmail(), $user->getName(), '🏆 '.$title.' '.($en ? "Your $a voucher" : "Votre bon de $a"), $text, $html, direct: $direct);
    }

    /** Galet caché trouvé : le bon d'achat du gagnant (montant fixe, minimum d'articles, date de fin) */
    public function sendHiddenPebbleReward(User $user, string $code, float $amount, float $minOrder, \DateTimeImmutable $endsAt, string $lang = 'fr', bool $direct = false): bool
    {
        $en = $lang === 'en';
        $a = $this->eur($amount, $lang);
        $min = $minOrder > 0 ? $this->eur($minOrder, $lang) : null;
        $until = $endsAt->setTimezone(new \DateTimeZone('Europe/Paris'))->format($en ? 'd M Y' : 'd/m/Y');
        $url = rtrim($this->frontendUrl, '/').($en ? '/en/shop' : '/produits');
        $title = $en ? 'You found the hidden pebble!' : 'Vous avez trouvé le galet caché !';
        $intro = $en
            ? 'Hello '.$this->e($user->getName()).', well spotted! Here is your <strong>'.$a.'</strong> voucher, to enter in the cart (“promo code or gift card” field):'
            : 'Bonjour '.$this->e($user->getName()).', bien vu ! Voici votre bon de <strong>'.$a.'</strong>, à saisir dans le panier (champ « code promo ou carte cadeau ») :';
        $terms = $en
            ? 'Single use'.($min ? ', from '.$min.' of items' : '').', valid until '.$until.'. A new pebble hides every Monday…'
            : 'Valable une fois'.($min ? ', dès '.$min.' d’articles' : '').', jusqu’au '.$until.'. Un nouveau galet se cache chaque lundi…';
        $html = $this->layout('🔎 '.$title,
            '<p>'.$intro.'</p>'
            .'<p style="font-size:22px;font-weight:700;letter-spacing:2px;text-align:center;padding:14px;border:2px dashed #c9a96e;border-radius:12px">'.$this->e($code).'</p>'
            .'<p style="font-size:13px;color:#6b5f50">'.$terms.'</p>'
            .$this->button($url, $en ? 'Visit the shop' : 'Découvrir la boutique'));
        $text = strip_tags(html_entity_decode($intro))."\n\n$code\n".strip_tags($terms)."\n\n$url\n";

        return $this->send($user->getEmail(), $user->getName(), '🔎 '.$title.' '.($en ? "Your $a voucher" : "Votre bon de $a"), $text, $html, direct: $direct);
    }

    /** Galet voyageur trouvé : prévient l'atelier (photo éventuelle à valider) */
    public function sendPebbleSighting(PebbleSighting $s, string $shopEmail): bool
    {
        $this->push?->notify('community', '🧭 Galet voyageur trouvé', $s->getPebble()->getName().' à '.$s->getCity(), '/admin/galets-voyageurs');
        $p = $s->getPebble();
        $url = rtrim($this->frontendUrl, '/').'/admin/galets-voyageurs';
        $photo = $s->getPhoto() !== null;
        $html = $this->layout('Galet voyageur trouvé : '.$p->getName(),
            '<p><strong>'.$this->e($s->getFinderName()).'</strong> a trouvé <strong>'.$this->e($p->getName()).'</strong> ('.$p->getCode().') à <strong>'.$this->e($s->getCity()).'</strong>.</p>'
            .($s->getMessage() ? '<p style="white-space:pre-line">« '.$this->e($s->getMessage()).' »</p>' : '')
            .($photo ? '<p><img src="'.$this->e((string) $s->getPhoto()).'" alt="" style="max-width:100%;width:320px;border-radius:12px"></p><p>La photo sera visible après votre validation.</p>' : '')
            .$this->button($url, $photo ? 'Valider la photo' : 'Voir dans le back-office'));
        $text = "{$s->getFinderName()} a trouvé {$p->getName()} ({$p->getCode()}) à {$s->getCity()}.\n".($s->getMessage() ? "\n« {$s->getMessage()} »\n" : '')
            .($photo ? "\nPhoto à valider : {$s->getPhoto()}\n" : '')."\n$url\n";

        return $this->send($shopEmail, 'Les galets d’Ambre', '[Galet voyageur] '.$p->getName().' trouvé à '.$s->getCity(), $text, $html);
    }

    /** Rétractation en ligne : accusé de réception au client (contenu de la déclaration, date et heure d'envoi) */
    public function sendWithdrawalAck(WithdrawalDeclaration $w): bool
    {
        $en = $w->getLang() === 'en';
        $title = $en ? 'Acknowledgement of your withdrawal' : 'Accusé de réception de votre rétractation';
        $rows = $this->withdrawalRows($w, $en);
        $html = $this->layout($title,
            '<p>'.($en ? 'Hello '.$this->e($w->getFirstName()).',' : 'Bonjour '.$this->e($w->getFirstName()).',').'</p>'
            .'<p>'.($en ? 'We have received your withdrawal declaration, sent on <strong>'.$this->e($w->submittedLabel(true)).'</strong>. Here is its content:'
                : 'Nous avons bien reçu votre déclaration de rétractation, envoyée le <strong>'.$this->e($w->submittedLabel()).'</strong>. En voici le contenu :').'</p>'
            .'<table style="border-collapse:collapse;width:100%;font-size:14px">'.implode('', array_map(fn ($r) => '<tr><td style="padding:6px 10px;border:1px solid #e6dccb;color:#6b5f50;white-space:nowrap">'.$this->e($r[0]).'</td><td style="padding:6px 10px;border:1px solid #e6dccb;white-space:pre-line">'.$this->e($r[1]).'</td></tr>', $rows)).'</table>'
            .'<p>'.($en ? 'Next steps: send the item(s) back in good condition within 14 days of your declaration; we will send you the return address if needed. Your refund, including the initial standard delivery costs, will be made within 14 days, possibly once we have received the item or proof of shipment.'
                : 'La suite : renvoyez le ou les articles en bon état dans les 14 jours suivant votre déclaration ; nous vous communiquons l’adresse de retour si besoin. Vous serez remboursé, frais de livraison initiaux (tarif standard) compris, sous 14 jours, éventuellement après réception de l’article ou de la preuve de son expédition.').'</p>'
            .'<p style="font-size:13px;color:#6b5f50">'.($en ? 'Keep this e-mail: it proves the date and time of your withdrawal.' : 'Conservez cet e-mail : il atteste de la date et de l’heure de votre rétractation.').'</p>');
        $text = ($en ? "We have received your withdrawal declaration, sent on {$w->submittedLabel(true)}.

" : "Nous avons bien reçu votre déclaration de rétractation, envoyée le {$w->submittedLabel()}.

")
            .implode("\n", array_map(static fn ($r) => $r[0].' : '.$r[1], $rows))."\n\n"
            .($en ? "Keep this e-mail: it proves the date and time of your withdrawal.\n" : "Conservez cet e-mail : il atteste de la date et de l'heure de votre rétractation.\n");

        return $this->send($w->getEmail(), $w->getFullName(), $title.' ('.$w->getOrderRef().')', $text, $html);
    }

    /** Rétractation en ligne : alerte à la boutique */
    public function sendWithdrawalNotification(WithdrawalDeclaration $w, string $shopEmail): bool
    {
        $this->push?->notify('returns', '⚠️ Rétractation', $w->getOrderRef().' – '.$w->getFullName(), '/admin/retractations');
        $url = rtrim($this->frontendUrl, '/').'/admin/retractations';
        $rows = $this->withdrawalRows($w, false);
        $warn = $w->getOrder() === null ? '<p><strong>⚠️ Commande non retrouvée</strong> avec ce numéro et cet e-mail : vérifiez avec le client.</p>' : '';
        $html = $this->layout('Nouvelle rétractation',
            '<p>Un client a envoyé une déclaration de rétractation le <strong>'.$this->e($w->submittedLabel()).'</strong>.</p>'.$warn
            .'<table style="border-collapse:collapse;width:100%;font-size:14px">'.implode('', array_map(fn ($r) => '<tr><td style="padding:6px 10px;border:1px solid #e6dccb;color:#6b5f50">'.$this->e($r[0]).'</td><td style="padding:6px 10px;border:1px solid #e6dccb;white-space:pre-line">'.$this->e($r[1]).'</td></tr>', $rows)).'</table>'
            .$this->button($url, 'Voir dans le back-office'));
        $text = "Nouvelle rétractation ({$w->submittedLabel()})\n\n".implode("\n", array_map(static fn ($r) => $r[0].' : '.$r[1], $rows))."\n\n$url\n";

        return $this->send($shopEmail, 'Les galets d’Ambre', 'Rétractation : '.$w->getOrderRef().' ('.$w->getFullName().')', $text, $html);
    }

    /** @return list<array{0: string, 1: string}> */
    private function withdrawalRows(WithdrawalDeclaration $w, bool $en): array
    {
        return [
            [$en ? 'Withdrawal number' : 'Numéro de rétractation', $w->getReference()],
            [$en ? 'Name' : 'Nom', $w->getFullName()],
            [$en ? 'Order' : 'Commande', $w->getOrderRef()],
            [$en ? 'Items concerned' : 'Articles concernés', $w->getItems() ?? ($en ? 'The whole order' : 'Toute la commande')],
            [$en ? 'Message' : 'Message', $w->getMessage() ?? '—'],
            [$en ? 'Acknowledgement sent to' : 'Accusé de réception envoyé à', $w->getEmail()],
            [$en ? 'Sent on' : 'Envoyée le', $w->submittedLabel($en)],
        ];
    }

    /** Rappel de date importante : « {date} approche », avec un lien vers le trouveur de cadeau (ou la boutique) */
    public function sendDateReminder(DateReminder $r, \DateTimeImmutable $date, int $inDays, string $intro, bool $giftFinder, bool $test = false): bool
    {
        $lang = $r->getLang();
        $en = $lang === 'en';
        $months = $en
            ? ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']
            : ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $when = $en ? $months[(int) $date->format('n') - 1].' '.$date->format('j') : $date->format('j').($date->format('j') === '1' ? 'er' : '').' '.$months[(int) $date->format('n') - 1];
        $label = $r->getLabel();
        $subject = ($test ? '[Test] ' : '').($en ? "📅 Coming up: {$label} on {$when}" : "📅 {$label} approche : le {$when}");
        $ideas = $giftFinder ? $this->siteUrl($lang, '/trouver-un-cadeau', '/en/gift-finder') : $this->siteUrl($lang, '/produits', '/en/products');
        $card = $this->siteUrl($lang, '/carte-cadeau', '/en/gift-card');
        $manage = $this->siteUrl($lang, '/mon-compte', '/en/account').'?onglet=dates';
        $name = $this->e(explode(' ', trim($r->getUser()->getName()))[0] ?? '');
        $html = $this->layout($subject,
            '<p>'.($en ? 'Hello '.$name.',' : 'Bonjour '.$name.',').'</p>'
            .'<p style="font-size:18px"><strong>'.$this->e($label).'</strong> '.($en ? 'is on <strong>'.$when.'</strong>, in '.$inDays.' days.' : 'tombe le <strong>'.$when.'</strong>, dans '.$inDays.' jours.').'</p>'
            .($intro !== '' ? '<p>'.nl2br($this->e($intro)).'</p>' : '')
            .$this->button($ideas, $giftFinder ? ($en ? 'Find a gift idea' : 'Trouver une idée cadeau') : ($en ? 'See the shop' : 'Voir la boutique'))
            .'<p>'.($en ? 'Short on time? A <a href="'.$this->e($card).'">gift card</a> is sent by e-mail in a few minutes.' : 'Pas le temps ? Une <a href="'.$this->e($card).'">carte cadeau</a> part par e-mail en quelques minutes.').'</p>'
            .'<p style="font-size:13px;color:#6b5f50">'.($en ? 'You receive this reminder because you added this date to your account. <a href="'.$this->e($manage).'">Manage my dates</a>' : 'Vous recevez ce rappel parce que vous avez noté cette date dans votre compte. <a href="'.$this->e($manage).'">Gérer mes dates</a>').'</p>');
        $text = ($en ? "{$label} is on {$when}, in {$inDays} days.

" : "{$label} tombe le {$when}, dans {$inDays} jours.

").($intro !== '' ? $intro."

" : '')
            .($en ? 'Gift ideas: ' : 'Idées cadeaux : ').$ideas."
".($en ? 'Gift card: ' : 'Carte cadeau : ').$card."

".($en ? 'Manage my dates: ' : 'Gérer mes dates : ').$manage."
";

        return $this->send($r->getUser()->getEmail(), $r->getUser()->getName(), $subject, $text, $html);
    }

    /** Carnet de suivi : nouvelle étape de fabrication, avec la photo et le lien vers le carnet */
    public function sendProgressEntry(ProgressEntry $entry): bool
    {
        $book = $entry->getBook();
        $en = $book->getLang() === 'en';
        $labels = $en
            ? ['sketch' => '✏️ Sketch', 'paint' => '🎨 Painting', 'posca' => '✨ Posca details', 'varnish' => '🛡️ Varnish', 'ready' => '📦 Ready to go', 'note' => '💬 A little note']
            : ['sketch' => '✏️ Esquisse', 'paint' => '🎨 Peinture', 'posca' => '✨ Détails au Posca', 'varnish' => '🛡️ Vernis', 'ready' => '📦 Prêt à partir', 'note' => '💬 Un petit mot'];
        $step = $labels[$entry->getStep()] ?? $entry->getStep();
        $url = $this->siteUrl($book->getLang(), '/carnet/', '/en/progress/').$book->getToken();
        $title = $en ? 'News from the workshop: '.$book->displayTitle() : 'Des nouvelles de l’atelier : '.$book->displayTitle();
        $html = $this->layout($title,
            '<p>'.($en ? 'Hello '.$this->e($book->getCustomerName()).', your creation is moving forward!' : 'Bonjour '.$this->e($book->getCustomerName()).', votre création avance !').'</p>'
            .'<p style="font-size:18px;font-weight:bold;margin:16px 0 8px">'.$this->e($step).'</p>'
            .($entry->getImage() !== null ? '<p><img src="'.$this->e($entry->getImage()).'" alt="" style="max-width:100%;width:420px;border-radius:12px"></p>' : '')
            .($entry->getMessage() !== null ? '<p style="white-space:pre-line">« '.$this->e($entry->getMessage()).' »</p>' : '')
            .$this->button($url, $en ? 'See my progress book' : 'Voir mon carnet de suivi')
            .'<p style="font-size:13px;color:#6b5f50">'.($en ? 'Reference '.$book->getReference().'. You will receive an e-mail at each new step.' : 'Référence '.$book->getReference().'. Vous recevrez un e-mail à chaque nouvelle étape.').'</p>');
        $text = ($en ? "Your creation is moving forward!

" : "Votre création avance !

").$step."
"
            .($entry->getMessage() !== null ? "
« {$entry->getMessage()} »
" : '').($entry->getImage() !== null ? "
{$entry->getImage()}
" : '')
            ."
".($en ? 'See my progress book: ' : 'Voir mon carnet de suivi : ').$url."
";

        // envoi immédiat (geste du back-office, résultat affiché) plutôt que par la file d'attente
        return $this->send($book->getEmail(), $book->getCustomerName(), $title, $text, $html, direct: true);
    }

    /** « Vos galets chez vous » : nouvelle photo de client à valider */
    public function sendCustomerPhotoNotification(CustomerPhoto $p, string $shopEmail): bool
    {
        $this->push?->notify('community', '📸 Photo de client à valider', $p->getDisplayName(), '/admin/photos-clients');
        $url = rtrim($this->frontendUrl, '/').'/admin/photos-clients';
        $html = $this->layout('Nouvelle photo de client à valider',
            '<p><strong>'.$this->e($p->getDisplayName()).'</strong> a partagé une photo'.($p->getProduct() ? ' de <strong>'.$this->e($p->getProduct()->getName()).'</strong>' : '').' :</p>'
            .'<p><img src="'.$this->e($p->getImage()).'" alt="" style="max-width:100%;width:320px;border-radius:12px"></p>'
            .($p->getCaption() ? '<p style="white-space:pre-line">« '.$this->e($p->getCaption()).' »</p>' : '')
            .$this->button($url, 'Valider ou refuser la photo')
            .'<p style="font-size:13px;color:#6b5f50">Elle ne sera visible sur le site qu’après votre validation.</p>');
        $text = "Nouvelle photo de {$p->getDisplayName()}".($p->getProduct() ? ' ('.$p->getProduct()->getName().')' : '')." :\n{$p->getImage()}\n"
            .($p->getCaption() ? "\n« {$p->getCaption()} »\n" : '')."\nValider ou refuser : $url\n";

        return $this->send($shopEmail, 'Les galets d’Ambre', 'Nouvelle photo de client à valider', $text, $html);
    }

    /** Photo validée : remerciement au client, avec le lien vers la galerie */
    public function sendCustomerPhotoApproved(CustomerPhoto $p): bool
    {
        $user = $p->getUser();
        if ($user === null) {
            return false;
        }
        $en = $p->getLang() === 'en';
        $url = $this->siteUrl($p->getLang(), '/vos-galets', '/en/your-pebbles');
        $html = $this->layout($en ? 'Your photo is online, thank you!' : 'Votre photo est en ligne, merci !',
            '<p>'.($en ? 'Hello '.$this->e($p->getDisplayName()).', thank you for sharing your pebble in its new home: your photo now appears in the « Your pebbles at home » gallery.'
                : 'Bonjour '.$this->e($p->getDisplayName()).', merci d’avoir partagé votre galet dans son nouveau foyer : votre photo apparaît maintenant dans la galerie « Vos galets chez vous ».').'</p>'
            .$this->button($url, $en ? 'See the gallery' : 'Voir la galerie')
            .'<p style="font-size:13px;color:#6b5f50">'.($en ? 'You can delete it at any time from your account.' : 'Vous pouvez la supprimer à tout moment depuis votre compte.').'</p>');
        $text = $en
            ? "Hello {$p->getDisplayName()},\n\nThank you for sharing your pebble: your photo is now online.\n$url\n\nYou can delete it at any time from your account.\n"
            : "Bonjour {$p->getDisplayName()},\n\nMerci d'avoir partagé votre galet : votre photo est maintenant en ligne.\n$url\n\nVous pouvez la supprimer à tout moment depuis votre compte.\n";

        return $this->send($user->getEmail(), $user->getName(), $en ? 'Your photo is online' : 'Votre photo est en ligne', $text, $html);
    }

    /** « Vos galets chez vous » : l'artiste a répondu à la photo du client */
    public function sendCustomerPhotoReply(CustomerPhoto $p): bool
    {
        $user = $p->getUser();
        if ($user === null || $p->getReply() === null) {
            return false;
        }
        $en = $p->getLang() === 'en';
        $url = $this->siteUrl($p->getLang(), '/vos-galets', '/en/your-pebbles');
        $title = $en ? 'A reply to your photo' : 'Une réponse à votre photo';
        $html = $this->layout($title,
            '<p>'.($en ? 'Hello '.$this->e($p->getDisplayName()).', I replied to the photo of your pebble:' : 'Bonjour '.$this->e($p->getDisplayName()).', j’ai répondu à la photo de votre galet :').'</p>'
            .'<p><img src="'.$this->e($p->getImage()).'" alt="" style="max-width:100%;width:280px;border-radius:12px"></p>'
            .'<p style="white-space:pre-line;font-style:italic">« '.$this->e($p->getReply()).' »</p>'
            .$this->button($url, $en ? 'See the gallery' : 'Voir la galerie'));
        $text = ($en ? "Hello {$p->getDisplayName()},

I replied to the photo of your pebble:

" : "Bonjour {$p->getDisplayName()},

J'ai répondu à la photo de votre galet :

")
            ."« {$p->getReply()} »

$url
";

        return $this->send($user->getEmail(), $user->getName(), $title, $text, $html);
    }

    public function sendReviewNotification(Review $r, string $shopEmail): bool
    {
        $this->push?->notify('reviews', '⭐ Avis à modérer', $r->getAuthorName().' – '.$r->getProduct()->getName().' – '.$r->getRating().'/5', '/admin/avis');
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

    /**
     * Remboursement PARTIEL : ce qui est rendu (articles et/ou autre montant), avec l'avoir correspondant en pièce jointe.
     *
     * @param array<string, mixed> $refund un élément de Order::getRefunds()
     * @param array{0: string, 1: string}|null $creditNotePdf
     */
    public function sendPartialRefund(Order $order, array $refund, ?array $creditNotePdf = null): bool
    {
        $lang = $order->getLocale();
        $en = $lang === 'en';
        $ref = $order->getReference();
        $amount = $this->eur(((int) $refund['amountCents']) / 100, $lang);
        $items = $order->getItems();
        $rows = [];
        foreach ($refund['items'] ?? [] as $i) {
            $rows[] = (int) $i['qty'].' × '.self::itemName($items[$i['index']] ?? ['name' => $i['name']], $lang);
        }
        if (($refund['otherCents'] ?? 0) > 0) {
            $rows[] = ($en ? 'Other amount' : 'Autre montant').(($refund['reason'] ?? null) ? ' ('.$refund['reason'].')' : '').' : '.$this->eur(((int) $refund['otherCents']) / 100, $lang);
        }
        $list = $rows === [] ? '' : '<ul style="padding-left:20px">'.implode('', array_map(fn (string $r) => '<li>'.$this->e($r).'</li>', $rows)).'</ul>';
        $listText = $rows === [] ? '' : '- '.implode("\n- ", $rows)."\n";

        if ($en) {
            $html = $this->layout('Partial refund of your order',
                '<p>Hello '.$this->e($order->getCustomerName()).', we have refunded <strong>'.$amount.'</strong> on your order <strong>'.$ref.'</strong>.</p>'.$list
                .'<p>The amount will be credited back to your original payment method within 5 to 10 working days, depending on your bank. The rest of your order is unchanged.</p>'
                .($creditNotePdf !== null ? '<p>The corresponding credit note is attached (French document with English labels).</p>' : '')
                .'<p style="font-size:13px;color:#6b5f50">A question? Simply reply to this e-mail.</p>');
            $text = "Hello {$order->getCustomerName()},\n\nWe have refunded $amount on your order $ref.\n$listText\nThe amount will be credited back to your original payment method within 5 to 10 working days, depending on your bank.\n";

            return $this->send($order->getCustomerEmail(), $order->getCustomerName(), 'Partial refund of your order '.$ref, $text, $html, null, $creditNotePdf);
        }
        $html = $this->layout('Remboursement partiel de votre commande',
            '<p>Bonjour '.$this->e($order->getCustomerName()).', nous vous avons remboursé <strong>'.$amount.'</strong> sur votre commande <strong>'.$ref.'</strong>.</p>'.$list
            .'<p>Le montant revient sur votre moyen de paiement d’origine sous 5 à 10 jours ouvrés, selon votre banque. Le reste de votre commande est inchangé.</p>'
            .($creditNotePdf !== null ? '<p>Vous trouverez l’avoir correspondant en pièce jointe.</p>' : '')
            .'<p style="font-size:13px;color:#6b5f50">Une question ? Répondez simplement à cet e-mail.</p>');
        $text = "Bonjour {$order->getCustomerName()},\n\nNous vous avons remboursé $amount sur votre commande $ref.\n$listText\nLe montant revient sur votre moyen de paiement d'origine sous 5 à 10 jours ouvrés, selon votre banque.\n";

        return $this->send($order->getCustomerEmail(), $order->getCustomerName(), 'Remboursement partiel de votre commande '.$ref, $text, $html, null, $creditNotePdf);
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
    /** Dernière erreur d'envoi (affichée dans le back-office après un envoi direct, ex. « Renvoyer l'e-mail ») */
    private ?string $lastError = null;

    public function lastError(): ?string
    {
        return $this->lastError;
    }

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
            $this->lastError = $e->getMessage();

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

    /** Montant : « 25,00 € » en français, « €25.00 » en anglais */
    private function eur(int|float $n, string $lang = 'fr'): string
    {
        return $lang === 'en' ? '€'.number_format((float) $n, 2, '.', ',') : number_format((float) $n, 2, ',', ' ').' €';
    }
}
