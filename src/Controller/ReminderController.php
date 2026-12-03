<?php

namespace App\Controller;

use App\Repository\OrderRepository;
use App\Service\ReminderService;
use App\Service\ReviewRequestService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

// Lien de désinscription des rappels (dans l'e-mail) : retire l'accord de toutes les commandes de l'adresse.
final class ReminderController extends ApiController
{
    #[Route('/api/orders/reminder/optout', name: 'api_reminder_optout', methods: ['GET'])]
    public function optOut(Request $request, ReminderService $reminders, OrderRepository $orders): Response
    {
        $en = $request->query->get('lang') === 'en';
        $email = base64_decode(strtr((string) $request->query->get('e', ''), '-_', '+/'), true);
        $token = (string) $request->query->get('t', '');

        if (!\is_string($email) || $email === '' || !hash_equals($reminders->optOutToken($email), $token)) {
            return $this->htmlPage($en ? 'Invalid link' : 'Lien invalide', $en ? 'This unsubscribe link is not valid.' : 'Ce lien de désinscription n’est pas valide.', 400);
        }
        $orders->withdrawReminderConsent($email);

        return $this->htmlPage($en ? 'Unsubscribed' : 'Désinscription prise en compte', $en
            ? 'You will not receive any more cart reminders. Your orders are not affected.'
            : 'Vous ne recevrez plus de rappel de panier. Vos commandes ne sont pas concernées.');
    }

    // Lien de désinscription des demandes d'avis (dans l'e-mail)
    #[Route('/api/orders/review-optout', name: 'api_review_optout', methods: ['GET'])]
    public function reviewOptOut(Request $request, ReviewRequestService $requests, OrderRepository $orders): Response
    {
        $en = $request->query->get('lang') === 'en';
        $email = base64_decode(strtr((string) $request->query->get('e', ''), '-_', '+/'), true);
        $token = (string) $request->query->get('t', '');

        if (!\is_string($email) || $email === '' || !hash_equals($requests->optOutToken($email), $token)) {
            return $this->htmlPage($en ? 'Invalid link' : 'Lien invalide', $en ? 'This unsubscribe link is not valid.' : 'Ce lien de désinscription n’est pas valide.', 400);
        }
        $orders->withdrawReviewRequests($email);

        return $this->htmlPage($en ? 'Unsubscribed' : 'Désinscription prise en compte', $en
            ? 'You will not receive any more review requests. Your orders are not affected.'
            : 'Vous ne recevrez plus de demande d’avis. Vos commandes ne sont pas concernées.');
    }
}
