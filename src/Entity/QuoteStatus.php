<?php

namespace App\Entity;

// Mêmes valeurs que QUOTE_STATUSES côté React (back-office)
enum QuoteStatus: string
{
    case New = 'nouvelle';
    case Quoted = 'devis envoyé';
    case DepositPaid = 'acompte payé';
    case BalanceDue = 'solde demandé';   // fresque terminée : le solde est à régler en ligne
    case Paid = 'soldée';                // solde réglé : facture de solde émise
    case Declined = 'refusée';
    case Archived = 'archivée';
}
