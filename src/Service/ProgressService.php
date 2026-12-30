<?php

namespace App\Service;

use App\Entity\Order;
use App\Entity\ProgressBook;
use App\Entity\ProgressEntry;
use App\Entity\QuoteRequest;
use App\Repository\OrderRepository;
use App\Repository\ProgressBookRepository;
use App\Repository\QuoteRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Carnet de suivi : étapes de fabrication (photo + petit mot) d'une commande (CMD-…) ou d'un devis (DEV-…).
 * Le carnet est créé à la première étape ; le client est prévenu par e-mail si l'admin le souhaite.
 */
final class ProgressService
{
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const MAX_ENTRIES = 40;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProgressBookRepository $books,
        private readonly OrderRepository $orders,
        private readonly QuoteRequestRepository $quotes,
        private readonly SiteContent $content,
        private readonly ImageOptimizer $optimizer,
        private readonly AppMailer $mailer,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(API_PUBLIC_URL)%')] private readonly string $apiUrl,
        #[Autowire('%kernel.project_dir%/public/uploads/progress')] private readonly string $dir,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->content->isEnabled('progress');
    }

    /**
     * « CMD-1042 » ou « DEV-1007 » -> [commande, devis] (l'un des deux).
     *
     * @return array{0: ?Order, 1: ?QuoteRequest}
     */
    public function resolve(string $ref): array
    {
        $ref = strtoupper(trim($ref));
        if (preg_match('/^CMD-(\d{1,9})$/', $ref, $m)) {
            $id = (int) $m[1] - Order::REF_OFFSET;
            $order = $id > 0 ? $this->orders->find($id) : null;
            if ($order === null) {
                throw new ValidationFailedException(['ref' => 'Commande introuvable.']);
            }
            if ($order->getPaidAt() === null) {
                throw new ValidationFailedException(['ref' => 'Cette commande n’est pas payée.']);
            }

            return [$order, null];
        }
        if (preg_match('/^DEV-(\d{1,9})$/', $ref, $m)) {
            $id = (int) $m[1] - QuoteRequest::REF_OFFSET;
            $quote = $id > 0 ? $this->quotes->find($id) : null;

            return $quote !== null ? [null, $quote] : throw new ValidationFailedException(['ref' => 'Devis introuvable.']);
        }

        throw new ValidationFailedException(['ref' => 'Numéro invalide : CMD-1042 pour une commande, DEV-1007 pour un devis.']);
    }

    public function find(string $ref): ?ProgressBook
    {
        [$order, $quote] = $this->resolve($ref);

        return $order !== null ? $this->books->forOrder($order) : $this->books->forQuote($quote);
    }

    /**
     * « Making-of » pour la page publique du certificat d'authenticité : les photos du carnet de la commande,
     * avec l'étape et la date seulement (les petits mots s'adressent au client : ils restent dans son carnet).
     *
     * @return list<array{step: string, image: string, createdAt: string}>
     */
    public function makingOf(?string $orderRef): array
    {
        if ($orderRef === null || !$this->isEnabled()) {
            return [];
        }
        try {
            $book = $this->find($orderRef);
        } catch (ValidationFailedException) {
            return []; // commande supprimée ou remboursée entre-temps
        }
        $photos = array_filter($book?->getEntries() ?? [], static fn (ProgressEntry $e) => $e->getImage() !== null);

        return array_values(array_map(static fn (ProgressEntry $e) => [
            'step' => $e->getStep(), 'image' => (string) $e->getImage(), 'createdAt' => $e->getCreatedAt()->format(\DATE_ATOM),
        ], $photos));
    }

    /** Ajoute une étape (le carnet est créé s'il n'existe pas) ; e-mail au client si $notify */
    public function addEntry(string $ref, array $d, ?UploadedFile $file, bool $notify): ProgressEntry
    {
        [$order, $quote] = $this->resolve($ref);
        $book = ($order !== null ? $this->books->forOrder($order) : $this->books->forQuote($quote)) ?? new ProgressBook($order, $quote);
        [$step, $message] = $this->validate($d);
        $errors = [];
        if ($file !== null) {
            if (!$file->isValid()) {
                $errors['photo'] = 'L’envoi de la photo a échoué (fichier trop lourd ?).';
            } elseif ($file->getSize() > self::MAX_BYTES) {
                $errors['photo'] = 'La photo dépasse 10 Mo.';
            } elseif (!isset(self::TYPES[(string) $file->getMimeType()])) {
                $errors['photo'] = 'Formats acceptés : JPEG, PNG ou WebP.';
            }
        } elseif ($message === null) {
            $errors['message'] = 'Ajoutez une photo ou un petit mot.';
        }
        if (\count($book->getEntries()) >= self::MAX_ENTRIES) {
            $errors['step'] = 'Ce carnet a déjà '.self::MAX_ENTRIES.' étapes.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        $name = $file !== null ? $this->store($file) : null;
        $entry = new ProgressEntry($book, $step, $message, $name !== null ? rtrim($this->apiUrl, '/').'/uploads/progress/'.$name : null, $name);
        $book->touch();
        $this->em->persist($book);
        $this->em->persist($entry);
        $this->em->flush();
        $this->em->refresh($book); // liste des étapes à jour
        if ($notify) {
            $this->notify($entry);
        }

        return $entry;
    }

    /** Raison du dernier échec d'envoi (affichée dans le back-office) */
    public function lastMailError(): ?string
    {
        return $this->mailer->lastError();
    }

    /** E-mail « nouvelle étape » au client (envoi immédiat : le résultat est connu tout de suite) */
    public function notify(ProgressEntry $entry): bool
    {
        $ok = $this->mailer->sendProgressEntry($entry);
        if ($ok) {
            $entry->markNotified();
            $this->em->flush();
        }

        return $ok;
    }

    public function editEntry(ProgressEntry $entry, array $d): void
    {
        [$step, $message] = $this->validate($d);
        if ($message === null && $entry->getImage() === null) {
            throw new ValidationFailedException(['message' => 'Une étape sans photo a besoin d’un petit mot.']);
        }
        $entry->edit($step, $message);
        $this->em->flush();
    }

    public function deleteEntry(ProgressEntry $entry): void
    {
        $book = $entry->getBook();
        $file = $entry->getFile();
        $this->em->remove($entry);
        $this->em->flush();
        $this->unlink($file);
        $this->em->refresh($book);
        if ($book->getEntries() === []) { // carnet vide : il disparaît pour le client
            $this->em->remove($book);
            $this->em->flush();
        }
    }

    public function setTitle(ProgressBook $book, mixed $title): void
    {
        $title = \is_string($title) ? trim($title) : '';
        if (mb_strlen($title) > 120) {
            throw new ValidationFailedException(['title' => '120 caractères au maximum.']);
        }
        $book->setTitle($title);
        $this->em->flush();
    }

    /** @return array{0: string, 1: ?string} */
    private function validate(array $d): array
    {
        $step = (string) ($d['step'] ?? '');
        $message = trim((string) ($d['message'] ?? ''));
        $errors = [];
        if (!\in_array($step, ProgressEntry::STEPS, true)) {
            $errors['step'] = 'Choisissez une étape.';
        }
        if (mb_strlen($message) > 1000) {
            $errors['message'] = '1000 caractères au maximum.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        return [$step, $message === '' ? null : $message];
    }

    /** Photo réduite et réenregistrée si possible (retire aussi la position GPS), sinon copiée. Nom aléatoire. */
    private function store(UploadedFile $file): string
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        if ($this->optimizer->isAvailable()) {
            try {
                return $this->optimizer->process($file->getPathname(), $this->dir, false)['name'];
            } catch (\Throwable $e) {
                $this->logger->warning('Carnet de suivi : optimisation impossible ('.$e->getMessage().'), copie telle quelle.');
            }
        }
        $name = bin2hex(random_bytes(16)).'.'.(self::TYPES[(string) $file->getMimeType()] ?? 'jpg');
        $file->move($this->dir, $name);

        return $name;
    }

    private function unlink(?string $file): void
    {
        $path = $this->dir.'/'.basename((string) $file);
        if ($file !== null && $file !== '' && is_file($path)) {
            @unlink($path);
        }
    }
}
