<?php

namespace App\Service;

use App\Entity\Order;
use App\Entity\WithdrawalDeclaration;
use App\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * « Renoncer au contrat ici » : enregistre la déclaration de rétractation, envoie l'accusé de réception au client
 * (contenu de la déclaration, date et heure d'envoi) et prévient la boutique.
 */
final class WithdrawalService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OrderRepository $orders,
        private readonly AppMailer $mailer,
        #[Autowire('%env(CONTACT_EMAIL)%')] private readonly string $shopEmail,
    ) {
    }

    /** { firstName, lastName, email, orderRef, items, message } */
    public function declare(array $d, string $lang): WithdrawalDeclaration
    {
        $str = static fn (string $k, int $max) => mb_substr(trim((string) preg_replace('/[ \t]+/u', ' ', \is_string($d[$k] ?? null) ? $d[$k] : '')), 0, $max + 1);
        $first = $str('firstName', 80);
        $last = $str('lastName', 80);
        $email = mb_strtolower($str('email', 180));
        $ref = strtoupper(str_replace(' ', '', $str('orderRef', 40)));
        $items = $str('items', 1000);
        $message = $str('message', 1000);

        $errors = [];
        if ($first === '') {
            $errors['firstName'] = 'Saisissez votre prénom.';
        } elseif (mb_strlen($first) > 80) {
            $errors['firstName'] = '80 caractères au maximum.';
        }
        if ($last === '') {
            $errors['lastName'] = 'Saisissez votre nom.';
        } elseif (mb_strlen($last) > 80) {
            $errors['lastName'] = '80 caractères au maximum.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
            $errors['email'] = 'Saisissez une adresse e-mail valide : l’accusé de réception y sera envoyé.';
        }
        if ($ref === '') {
            $errors['orderRef'] = 'Indiquez le numéro de la commande (exemple : CMD-1042).';
        } elseif (mb_strlen($ref) > 40) {
            $errors['orderRef'] = '40 caractères au maximum.';
        }
        if (mb_strlen($items) > 1000) {
            $errors['items'] = '1000 caractères au maximum.';
        }
        if (mb_strlen($message) > 1000) {
            $errors['message'] = '1000 caractères au maximum.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        $decl = new WithdrawalDeclaration($this->find($ref, $email), $ref, $first, $last, $email, $items ?: null, $message ?: null, $lang);
        $this->em->persist($decl);
        $this->em->flush();

        // Les e-mails ne bloquent jamais la déclaration, déjà enregistrée (un échec est journalisé)
        if ($this->mailer->sendWithdrawalAck($decl)) {
            $decl->markAckSent();
            $this->em->flush();
        }
        $this->mailer->sendWithdrawalNotification($decl, $this->shopEmail);

        return $decl;
    }

    /** Commande retrouvée si le numéro et l'e-mail concordent (sinon la déclaration est tout de même enregistrée) */
    private function find(string $ref, string $email): ?Order
    {
        if (!preg_match('/^CMD-(\d{1,9})$/', $ref, $m)) {
            return null;
        }
        $order = $this->orders->find((int) $m[1] - Order::REF_OFFSET);

        return $order !== null && mb_strtolower($order->getCustomerEmail()) === $email ? $order : null;
    }
}
