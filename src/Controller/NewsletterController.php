<?php

namespace App\Controller;

use App\Entity\Campaign;
use App\Entity\Subscriber;
use App\Repository\CampaignRepository;
use App\Repository\SubscriberRepository;
use App\Service\NewsletterService;
use App\Service\ValidationFailedException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/newsletter')]
final class NewsletterController extends ApiController
{
    private const BATCH_NOW = 20; // premiers messages envoyés tout de suite ; la suite part par lots (app:newsletter-send)

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NewsletterService $newsletter,
        private readonly SubscriberRepository $subscribers,
        private readonly CampaignRepository $campaigns,
        #[Autowire(service: 'limiter.newsletter')] private readonly RateLimiterFactory $limiter,
        #[Autowire('%env(CONTACT_EMAIL)%')] private readonly string $shopEmail,
    ) {
    }

    // ---------- Public ----------

    // Formulaire du pied de page : { email, website } -> 202 (même réponse dans tous les cas)
    #[Route('', name: 'api_newsletter_subscribe', methods: ['POST'])]
    public function subscribe(Request $request): JsonResponse
    {
        $this->throttle($this->limiter, $request->getClientIp() ?? 'unknown');
        $body = $this->body($request);
        $lang = $request->getPreferredLanguage(['fr', 'en']) ?? 'fr';
        $message = $lang === 'en' ? 'Almost done! Check your inbox to confirm your subscription.' : 'Presque terminé ! Consultez votre boîte mail pour confirmer votre inscription.';
        // Champ piège rempli = robot : réponse de succès sans rien enregistrer
        if (\is_string($body['website'] ?? null) && trim($body['website']) !== '') {
            return new JsonResponse(['message' => $message], 202);
        }
        $email = \is_string($body['email'] ?? null) ? mb_strtolower(trim($body['email'])) : '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || \strlen($email) > 180) {
            throw new ValidationFailedException(['email' => 'Saisissez une adresse e-mail valide.']);
        }
        $this->newsletter->subscribe($email, $lang);

        return new JsonResponse(['message' => $message], 202);
    }

    #[Route('/confirm', name: 'api_newsletter_confirm', methods: ['GET'])]
    public function confirm(Request $request): Response
    {
        $en = $request->query->get('lang') === 'en';
        $email = NewsletterService::decodeEmail((string) $request->query->get('e', ''));
        if ($email === null || !$this->newsletter->validToken('confirm', $email, (string) $request->query->get('t', '')) || !$this->newsletter->confirm($email)) {
            return $this->htmlPage($en ? 'Invalid link' : 'Lien invalide', $en ? 'This confirmation link is invalid or has expired. Please subscribe again from the website.' : 'Ce lien de confirmation n’est pas valide ou a expiré. Inscrivez-vous de nouveau depuis le site.', 400);
        }

        return $this->htmlPage($en ? 'Subscription confirmed' : 'Inscription confirmée', $en ? 'Thank you! You will now receive our news. You can unsubscribe at any time from any e-mail.' : 'Merci ! Vous recevrez désormais nos nouveautés. Vous pouvez vous désinscrire à tout moment depuis chaque e-mail.');
    }

    // GET : lien cliqué ; POST : désinscription en un clic des messageries (List-Unsubscribe-Post)
    #[Route('/unsubscribe', name: 'api_newsletter_unsubscribe', methods: ['GET', 'POST'])]
    public function unsubscribe(Request $request): Response
    {
        $en = $request->query->get('lang') === 'en';
        $email = NewsletterService::decodeEmail((string) $request->query->get('e', ''));
        if ($email === null || !$this->newsletter->validToken('unsubscribe', $email, (string) $request->query->get('t', ''))) {
            return $this->htmlPage($en ? 'Invalid link' : 'Lien invalide', $en ? 'This unsubscribe link is not valid.' : 'Ce lien de désinscription n’est pas valide.', 400);
        }
        $this->newsletter->unsubscribe($email);

        return $this->htmlPage($en ? 'Unsubscribed' : 'Désinscription prise en compte', $en ? 'You will not receive our newsletter any more.' : 'Vous ne recevrez plus notre newsletter.');
    }

    // ---------- Back-office ----------

    // Compteurs + envoi en cours
    #[Route('/admin/summary', name: 'api_newsletter_summary', methods: ['GET'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function summary(): JsonResponse
    {
        return new JsonResponse([
            'confirmed' => $this->subscribers->countConfirmed(),
            'pending' => $this->subscribers->countPending(),
            'campaigns' => array_map(fn (Campaign $c) => $c->toArray(), $this->campaigns->latest()),
        ]);
    }

    #[Route('/admin/subscribers', name: 'api_newsletter_subscribers', methods: ['GET'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function list(Request $request): JsonResponse
    {
        $status = $request->query->get('status');

        return $this->paginate($this->subscribers->search(\is_string($status) ? $status : null, $request->query->get('q')), $request, fn (Subscriber $s) => $s->toArray(), 20);
    }

    #[Route('/admin/subscribers/{id}', name: 'api_newsletter_subscriber_delete', requirements: ['id' => '\d+'], methods: ['DELETE'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function remove(int $id): Response
    {
        $sub = $this->subscribers->find($id) ?? throw new NotFoundHttpException();
        $this->em->remove($sub);
        $this->em->flush();

        return new Response(status: 204);
    }

    // { mode: 'test' | 'send', subject, subjectEn, body, bodyEn, buttonLabel, buttonLabelEn, buttonUrl }
    #[Route('/admin/campaigns', name: 'api_newsletter_campaign_create', methods: ['POST'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function create(Request $request): JsonResponse
    {
        $d = $this->body($request);
        $str = static fn (string $k, int $max): ?string => \is_string($d[$k] ?? null) && trim($d[$k]) !== '' ? mb_substr(trim($d[$k]), 0, $max) : null;
        $errors = [];
        $subject = $str('subject', 200);
        $body = $str('body', 10000);
        if ($subject === null) {
            $errors['subject'] = 'Saisissez l’objet de l’e-mail.';
        }
        if ($body === null) {
            $errors['body'] = 'Saisissez le message.';
        }
        $label = $str('buttonLabel', 60);
        $labelEn = $str('buttonLabelEn', 60);
        $url = $str('buttonUrl', 500);
        if (($label !== null || $labelEn !== null) && ($url === null || !preg_match('~^https?://[^\s]+$~i', $url))) {
            $errors['buttonUrl'] = 'Saisissez une adresse complète commençant par https://';
        }
        if ($url !== null && !preg_match('~^https?://[^\s]+$~i', $url)) {
            $errors['buttonUrl'] = 'Saisissez une adresse complète commençant par https://';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        $campaign = (new Campaign())->setContent($subject, $str('subjectEn', 200), $body, $str('bodyEn', 10000), $label, $labelEn, $url);

        if (($d['mode'] ?? 'test') !== 'send') {
            $ok = $this->newsletter->sendTest($campaign, $this->shopEmail);

            return new JsonResponse(['sent' => $ok, 'to' => $this->shopEmail], $ok ? 200 : 502);
        }
        if ($this->subscribers->countConfirmed() === 0) {
            throw new ValidationFailedException(['form' => 'Aucun abonné confirmé pour l’instant.']);
        }
        $this->newsletter->start($campaign);
        $this->newsletter->sendBatch($campaign, self::BATCH_NOW);

        return new JsonResponse($campaign->toArray(), 201);
    }

    #[Route('/admin/campaigns/{id}/cancel', name: 'api_newsletter_campaign_cancel', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function cancel(int $id): JsonResponse
    {
        $c = $this->campaigns->find($id) ?? throw new NotFoundHttpException();
        if ($c->isRunning()) {
            $c->cancel();
            $this->em->flush();
        }

        return new JsonResponse($c->toArray());
    }
}
