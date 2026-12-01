<?php

namespace App\Controller;

use App\Repository\OrderRepository;
use App\Service\ReminderService;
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
            return $this->page($en ? 'Invalid link' : 'Lien invalide', $en ? 'This unsubscribe link is not valid.' : 'Ce lien de désinscription n’est pas valide.', 400);
        }
        $orders->withdrawReminderConsent($email);

        return $this->page($en ? 'Unsubscribed' : 'Désinscription prise en compte', $en
            ? 'You will not receive any more cart reminders. Your orders are not affected.'
            : 'Vous ne recevrez plus de rappel de panier. Vos commandes ne sont pas concernées.');
    }

    private function page(string $title, string $text, int $status = 200): Response
    {
        $t = htmlspecialchars($title, \ENT_QUOTES);
        $x = htmlspecialchars($text, \ENT_QUOTES);
        $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>'.$t.'</title></head>'
            .'<body style="font-family:Arial,sans-serif;background:#faf6ef;color:#4a4034;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0">'
            .'<div style="max-width:460px;background:#fff;border:1px solid #e6d9c3;border-radius:12px;padding:28px;margin:16px"><h1 style="font-size:22px;color:#0f2a6b;margin:0 0 12px">'.$t.'</h1><p>'.$x.'</p></div></body></html>';

        return new Response($html, $status, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
