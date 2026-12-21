<?php

namespace App\Service;

use App\Entity\QuoteRequest;
use App\Entity\QuoteStatus;
use App\Repository\QuoteRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

// Demandes de devis : photos du mur, paiement de l'acompte puis du solde par Stripe, factures, purge.
final class QuoteService
{
    public const MAX_PHOTOS = 4;
    private const MAX_BYTES = 8 * 1024 * 1024;
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly QuoteRequestRepository $quotes,
        private readonly StripeGateway $stripe,
        private readonly AppMailer $mailer,
        private readonly ImageOptimizer $optimizer,
        private readonly InvoiceService $invoices,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%/public/uploads/quotes')] private readonly string $dir,
        #[Autowire('%env(API_PUBLIC_URL)%')] private readonly string $apiUrl,
        #[Autowire('%env(CONTACT_EMAIL)%')] private readonly string $shopEmail,
    ) {
    }

    /** @param array<int, mixed> $files @throws ValidationFailedException */
    public function checkPhotos(array $files): void
    {
        if (\count($files) > self::MAX_PHOTOS) {
            throw new ValidationFailedException(['photos' => 'Quatre photos au maximum.']);
        }
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                throw new ValidationFailedException(['photos' => 'Une photo n’a pas pu être envoyée. Réessayez avec un fichier plus léger.']);
            }
            if ($file->getSize() > self::MAX_BYTES) {
                throw new ValidationFailedException(['photos' => 'Une photo dépasse 8 Mo.']);
            }
            if (!isset(self::TYPES[(string) $file->getMimeType()])) {
                throw new ValidationFailedException(['photos' => 'Formats acceptés : JPEG, PNG ou WebP.']);
            }
        }
    }

    /**
     * Enregistre les photos du mur (optimisées si possible) et renvoie leurs adresses.
     *
     * @param UploadedFile[] $files
     * @return string[]
     */
    public function storePhotos(array $files): array
    {
        $base = rtrim($this->apiUrl, '/').'/uploads/quotes/';
        $urls = [];
        foreach ($files as $file) {
            $ext = self::TYPES[(string) $file->getMimeType()] ?? 'jpg';
            if ($this->optimizer->isAvailable()) {
                try {
                    $urls[] = $base.$this->optimizer->process($file->getPathname(), $this->dir, false)['name'];
                    continue;
                } catch (\Throwable $e) {
                    $this->logger->warning('Photo de devis non optimisée : '.$e->getMessage());
                }
            }
            $name = bin2hex(random_bytes(16)).'.'.$ext;
            $file->move($this->dir, $name);
            $urls[] = $base.$name;
        }

        return $urls;
    }

    /** Retour de Stripe pour une session d'acompte ou de solde (webhook). Renvoie false si la session n'est celle d'aucun devis. */
    public function handleSession(array $session): bool
    {
        $id = $session['id'] ?? null;
        $balance = false;
        $quote = \is_string($id) ? $this->quotes->findOneBy(['depositSessionId' => $id]) : null;
        if ($quote === null && \is_string($id)) {
            $quote = $this->quotes->findOneBy(['balanceSessionId' => $id]);
            $balance = $quote !== null;
        }
        // Repli : si le client a ouvert deux pages de paiement, la première payée garde sa trace grâce aux métadonnées
        if ($quote === null && \is_string($session['metadata']['quote_id'] ?? null) && ctype_digit($session['metadata']['quote_id'])) {
            $quote = $this->quotes->find((int) $session['metadata']['quote_id']);
            $balance = ($session['metadata']['quote_part'] ?? null) === 'balance';
        }
        if ($quote === null) {
            return false;
        }
        if (($session['status'] ?? null) === 'complete' && \in_array($session['payment_status'] ?? null, ['paid', 'no_payment_required'], true)) {
            $balance ? $this->markBalancePaid($quote, $session) : $this->markDepositPaid($quote, $session);
        }

        return true;
    }

    /** Rattrape un webhook en retard : demande à Stripe où en est la page de paiement (acompte ou solde). */
    public function syncDeposit(QuoteRequest $quote): void
    {
        if (!$this->stripe->isEnabled()) {
            return;
        }
        $pending = array_filter([
            $quote->getDepositPaidAt() === null ? $quote->getDepositSessionId() : null,
            $quote->getBalancePaidAt() === null ? $quote->getBalanceSessionId() : null,
        ]);
        foreach ($pending as $sessionId) {
            try {
                $this->handleSession($this->stripe->retrieveSession($sessionId));
            } catch (\Throwable $e) {
                $this->logger->warning('Stripe : session de paiement de devis illisible ('.$e->getMessage().')', ['quote' => $quote->getReference()]);
            }
        }
    }

    /** Crée la page de paiement de l'acompte et renvoie son adresse. */
    public function createDepositCheckout(QuoteRequest $quote): string
    {
        $cents = $quote->depositCents() ?? 0;
        if ($quote->getStatus() !== QuoteStatus::Quoted || $quote->getAmountCents() === null || $cents < StripeGateway::MIN_CENTS) {
            throw new ConflictHttpException('Aucun acompte n’est à régler pour ce devis.');
        }
        if ($quote->getDepositPaidAt() !== null) {
            throw new ConflictHttpException('L’acompte de ce devis est déjà réglé. Merci !');
        }
        $session = $this->stripeSession($quote, $cents, 'deposit');
        $quote->setDepositSessionId($session['id']);
        $this->em->flush();

        return $session['url'];
    }

    /** Crée la page de paiement du solde (fresque terminée) et renvoie son adresse. */
    public function createBalanceCheckout(QuoteRequest $quote): string
    {
        $cents = $quote->balanceCents() ?? 0;
        if ($quote->getBalancePaidAt() !== null) {
            throw new ConflictHttpException('Le solde de ce devis est déjà réglé. Merci !');
        }
        if ($quote->getStatus() !== QuoteStatus::BalanceDue || $cents < StripeGateway::MIN_CENTS) {
            throw new ConflictHttpException('Aucun solde n’est à régler pour ce devis.');
        }
        $session = $this->stripeSession($quote, $cents, 'balance');
        $quote->setBalanceSessionId($session['id']);
        $this->em->flush();

        return $session['url'];
    }

    /** Page du devis : règle l'acompte ou le solde, selon l'avancement. */
    public function createCheckout(QuoteRequest $quote): string
    {
        return $quote->getStatus() === QuoteStatus::BalanceDue ? $this->createBalanceCheckout($quote) : $this->createDepositCheckout($quote);
    }

    /**
     * Fresque terminée (back-office) : le solde devient payable en ligne et le client reçoit le lien par e-mail.
     * Peut être renvoyé (relance) tant que le solde n'est pas réglé.
     */
    public function requestBalance(QuoteRequest $quote, ?string $message): void
    {
        if (!$quote->canRequestBalance()) {
            throw new ConflictHttpException($quote->getBalancePaidAt() !== null ? 'Le solde est déjà réglé.'
                : 'Le solde ne peut être demandé qu’une fois le devis envoyé et l’acompte réglé.');
        }
        if (($quote->balanceCents() ?? 0) < StripeGateway::MIN_CENTS) {
            throw new ConflictHttpException('Il ne reste rien à régler sur ce devis.');
        }
        if (!$this->stripe->isEnabled()) {
            throw new ServiceUnavailableHttpException(null, 'Le paiement en ligne n’est pas activé (clé Stripe manquante).');
        }
        $quote->requestBalance();
        $this->em->flush();
        $this->mailer->sendBalanceRequest($quote, $message);
    }

    private function stripeSession(QuoteRequest $quote, int $cents, string $part): array
    {
        if (!$this->stripe->isEnabled()) {
            throw new ServiceUnavailableHttpException(null, 'Le paiement en ligne n’est pas disponible pour le moment. Répondez simplement à l’e-mail du devis.');
        }
        try {
            return $this->stripe->createQuoteDeposit($quote, $cents, $part);
        } catch (\Throwable $e) {
            $this->logger->error('Stripe : page de paiement de devis impossible à créer ('.$e->getMessage().')', ['quote' => $quote->getReference(), 'part' => $part]);
            throw new ServiceUnavailableHttpException(30, 'Le paiement en ligne est momentanément indisponible. Réessayez dans quelques instants.');
        }
    }

    /**
     * Supprime des demandes (RGPD) : leurs photos et leurs données.
     *
     * @param QuoteRequest[] $quotes
     */
    public function purge(array $quotes): void
    {
        foreach ($quotes as $quote) {
            foreach ([...$quote->getPhotos(), ...($quote->getSimulation() !== null ? [$quote->getSimulation()] : [])] as $url) {
                $file = basename((string) parse_url((string) $url, \PHP_URL_PATH));
                if (preg_match('~^[a-f0-9]{32}(-opt)?\.(webp|jpg|png)$~', $file) && is_file($this->dir.'/'.$file)) {
                    @unlink($this->dir.'/'.$file);
                }
            }
            $this->em->remove($quote);
        }
        $this->em->flush();
    }

    private function markDepositPaid(QuoteRequest $quote, array $session): void
    {
        if (!$this->quotes->claimDepositPaid($quote)) {
            return; // déjà enregistré (webhook ou page de retour)
        }
        $this->em->refresh($quote);
        $quote->setDepositPaymentIntentId($this->intentId($session));
        $quote->setDepositPaidCents(\is_int($session['amount_total'] ?? null) ? $session['amount_total'] : $quote->depositCents());
        $quote->setBillingAddress($this->billingFrom($session) ?? $quote->getBillingAddress());
        $this->em->flush();

        $pdf = $this->invoicePdf($quote, InvoiceService::QUOTE_DEPOSIT);
        $this->mailer->sendDepositReceived($quote, $this->shopEmail, $pdf);
    }

    private function markBalancePaid(QuoteRequest $quote, array $session): void
    {
        if (!$this->quotes->claimBalancePaid($quote)) {
            return;
        }
        $this->em->refresh($quote);
        $quote->setBalancePaymentIntentId($this->intentId($session));
        $quote->setBillingAddress($this->billingFrom($session) ?? $quote->getBillingAddress());
        $this->em->flush();

        $pdf = $this->invoicePdf($quote, InvoiceService::QUOTE_BALANCE);
        $this->mailer->sendBalanceReceived($quote, $this->shopEmail, $pdf);
    }

    /**
     * Facture jointe à l'e-mail (numéro attribué au passage). Si le PDF échoue, l'e-mail part quand même :
     * la facture reste téléchargeable depuis la page du devis et le back-office.
     *
     * @return array{0: string, 1: string}|null
     */
    private function invoicePdf(QuoteRequest $quote, string $kind): ?array
    {
        try {
            return [$this->invoices->renderQuote($quote, $kind), $this->invoices->quoteFileName($quote, $kind)];
        } catch (\Throwable $e) {
            $this->logger->error('Facture de devis impossible à créer ('.$e->getMessage().')', ['quote' => $quote->getReference(), 'kind' => $kind]);

            return null;
        }
    }

    private function intentId(array $session): ?string
    {
        $intent = $session['payment_intent'] ?? null;

        return \is_array($intent) ? ($intent['id'] ?? null) : (\is_string($intent) ? $intent : null);
    }

    /** Nom et adresse de facturation saisis sur la page de paiement Stripe. */
    private function billingFrom(array $session): ?array
    {
        $details = $session['customer_details'] ?? null;
        $address = \is_array($details) ? ($details['address'] ?? null) : null;
        if (!\is_array($address) || trim((string) ($address['line1'] ?? '').($address['city'] ?? '')) === '') {
            return null;
        }

        return [
            'name' => $details['name'] ?? null,
            'line1' => $address['line1'] ?? null,
            'line2' => $address['line2'] ?? null,
            'postalCode' => $address['postal_code'] ?? null,
            'city' => $address['city'] ?? null,
            'state' => $address['state'] ?? null,
            'country' => $address['country'] ?? null,
        ];
    }
}
