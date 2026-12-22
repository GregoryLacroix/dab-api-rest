<?php

namespace App\Service;

use App\Entity\Poll;
use App\Entity\PollOption;
use App\Entity\PollVote;
use App\Entity\User;
use App\Repository\PollRepository;
use App\Repository\ProductRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Vote du prochain motif. Les résultats restent cachés tant qu'on n'a pas voté (pour ne pas influencer),
 * puis s'affichent en direct ; le gagnant est annoncé à la date de fin.
 * Un vote par navigateur (clé aléatoire) et MAX_PER_IP au plus par connexion (famille, bureau) : un vote amical, pas une élection.
 */
final class PollService
{
    public const MAX_PER_IP = 5;
    public const MIN_OPTIONS = 2;
    public const MAX_OPTIONS = 4;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PollRepository $polls,
        private readonly ProductRepository $products,
        private readonly SiteContent $content,
        private readonly AppMailer $mailer,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->content->isEnabled('polls');
    }

    /** Page publique : vote mis en avant (avec le vote de ce navigateur) et votes passés */
    public function overview(?string $voterKey): array
    {
        if (!$this->isEnabled()) {
            return ['enabled' => false, 'poll' => null, 'history' => []];
        }
        $now = new \DateTimeImmutable();
        $featured = $this->polls->featured($now);
        $history = array_filter($this->polls->closed($now), static fn (Poll $p) => $p->getId() !== $featured?->getId());

        return [
            'enabled' => true,
            'poll' => $featured !== null ? $this->publicArray($featured, $this->myVote($featured, $voterKey)) : null,
            'history' => array_values(array_map(fn (Poll $p) => $this->publicArray($p, null), $history)),
        ];
    }

    /** @param array{option?: mixed, voter?: mixed} $d */
    public function vote(int $pollId, array $d, ?string $ip, ?User $user, string $lang): array
    {
        $poll = $this->isEnabled() ? $this->polls->find($pollId) : null;
        if ($poll === null || $poll->state() !== 'open') {
            throw new ValidationFailedException(['option' => 'Ce vote est terminé.']);
        }
        $key = $this->voterKey($d['voter'] ?? null);
        $option = null;
        foreach ($poll->getOptions() as $o) {
            if ($o->getId() === (int) ($d['option'] ?? 0)) {
                $option = $o;
            }
        }
        if ($option === null) {
            throw new ValidationFailedException(['option' => 'Choisissez une des propositions.']);
        }
        if ($this->polls->voteOf($poll, $key) !== null) {
            throw new ValidationFailedException(['option' => 'Vous avez déjà voté : merci !']);
        }
        $ipHash = $ip !== null && $ip !== '' ? hash_hmac('sha256', 'poll|'.$ip, $this->secret) : null;
        if ($ipHash !== null && $this->polls->votesFromIp($poll, $ipHash) >= self::MAX_PER_IP) {
            throw new ValidationFailedException(['option' => 'Plusieurs votes ont déjà été enregistrés depuis cette connexion : merci !']);
        }
        $vote = new PollVote($option, $key, $ipHash, $user, $lang);
        $option->addVote();
        $this->em->persist($vote);
        $this->em->flush();

        return $this->publicArray($poll, $vote);
    }

    /** « Prévenez-moi quand il sera en vente » : { voter, email, consent } sur un vote déjà enregistré */
    public function subscribe(int $pollId, array $d): void
    {
        $poll = $this->isEnabled() ? $this->polls->find($pollId) : null;
        $vote = $poll !== null ? $this->polls->voteOf($poll, $this->voterKey($d['voter'] ?? null)) : null;
        if ($vote === null || $poll->getNotifiedAt() !== null) {
            throw new ValidationFailedException(['email' => 'Votez d’abord pour être prévenu·e.']);
        }
        $email = mb_strtolower(trim((string) ($d['email'] ?? '')));
        $errors = [];
        if (!filter_var($email, \FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
            $errors['email'] = 'Saisissez une adresse e-mail valide.';
        }
        if (!filter_var($d['consent'] ?? false, \FILTER_VALIDATE_BOOLEAN)) {
            $errors['consent'] = 'Cochez la case pour accepter de recevoir cet e-mail.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        $vote->setEmail($email);
        $this->em->flush();
    }

    // --- Back-office

    /** @return array<int, array<string, mixed>> */
    public function adminList(): array
    {
        return array_map(fn (Poll $p) => $this->adminArray($p), $this->polls->latest());
    }

    /**
     * Création ou modification : { title, titleEn, intro, introEn, startsAt, endsAt, options: [{ id?, label, labelEn, image }] }.
     * Une proposition qui a déjà reçu des voix ne peut pas être retirée (les votes seraient perdus).
     */
    public function save(?Poll $poll, array $d): Poll
    {
        $poll ??= new Poll();
        $title = trim((string) ($d['title'] ?? ''));
        $errors = [];
        if ($title === '' || mb_strlen($title) > 120) {
            $errors['title'] = 'Donnez un titre au vote (120 caractères au maximum).';
        }
        foreach (['titleEn' => 120, 'intro' => 400, 'introEn' => 400] as $k => $max) {
            if (mb_strlen(trim((string) ($d[$k] ?? ''))) > $max) {
                $errors[$k] = $max.' caractères au maximum.';
            }
        }
        $starts = $this->date($d['startsAt'] ?? null) ?? ($poll->getId() !== null ? $poll->getStartsAt() : new \DateTimeImmutable());
        $ends = $this->date($d['endsAt'] ?? null);
        if ($ends === null) {
            $errors['endsAt'] = 'Indiquez la date de fin du vote.';
        } elseif ($ends <= $starts) {
            $errors['endsAt'] = 'La fin doit être après le début.';
        }

        $rows = \is_array($d['options'] ?? null) ? array_values($d['options']) : [];
        if (\count($rows) < self::MIN_OPTIONS || \count($rows) > self::MAX_OPTIONS) {
            $errors['options'] = 'Proposez de '.self::MIN_OPTIONS.' à '.self::MAX_OPTIONS.' esquisses.';
        }
        $existing = [];
        foreach ($poll->getOptions() as $o) {
            $existing[$o->getId()] = $o;
        }
        $kept = [];
        foreach ($rows as $i => $row) {
            $label = trim((string) ($row['label'] ?? ''));
            $image = trim((string) ($row['image'] ?? ''));
            if ($label === '' || mb_strlen($label) > 80) {
                $errors["options.$i.label"] = 'Nom de l’esquisse obligatoire (80 caractères au maximum).';
            }
            if (!preg_match('~^https?://\S{1,490}$~', $image)) {
                $errors["options.$i.image"] = 'Ajoutez la photo de l’esquisse.';
            }
            if (isset($row['id']) && isset($existing[(int) $row['id']])) {
                $kept[(int) $row['id']] = true;
            }
        }
        foreach ($existing as $id => $o) {
            if (!isset($kept[$id]) && $o->getVotes() > 0) {
                $errors['options'] = 'L’esquisse « '.$o->getLabel().' » a déjà reçu des voix : elle ne peut plus être retirée.';
            }
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        $poll->edit($title, trim((string) ($d['titleEn'] ?? '')), trim((string) ($d['intro'] ?? '')), trim((string) ($d['introEn'] ?? '')), $starts, $ends);
        foreach ($existing as $id => $o) {
            if (!isset($kept[$id])) {
                $poll->removeOption($o);
            }
        }
        foreach ($rows as $i => $row) {
            $option = isset($row['id']) && isset($existing[(int) $row['id']]) ? $existing[(int) $row['id']] : null;
            if ($option === null) {
                $option = new PollOption($poll);
                $poll->addOption($option);
            }
            $option->edit(trim((string) $row['label']), trim((string) ($row['labelEn'] ?? '')), trim((string) $row['image']), $i);
        }
        $this->em->persist($poll);
        $this->em->flush();

        return $poll;
    }

    public function delete(Poll $poll): void
    {
        $this->em->remove($poll);
        $this->em->flush();
    }

    /**
     * Le galet gagnant est en vente : relie le produit et prévient les votants qui l'ont demandé (une seule fois).
     * Leurs adresses sont ensuite effacées : elles ne servaient qu'à cet e-mail.
     *
     * @return int e-mails envoyés
     */
    public function announce(Poll $poll, int $productId): int
    {
        $product = $this->products->find($productId);
        if ($product === null) {
            throw new ValidationFailedException(['product' => 'Choisissez le produit du galet gagnant.']);
        }
        if ($poll->state() !== 'closed') {
            throw new ValidationFailedException(['product' => 'Le vote n’est pas encore terminé.']);
        }
        $poll->setProduct($product);
        $sent = 0;
        if ($poll->getNotifiedAt() === null) {
            foreach ($this->polls->subscribers($poll) as $vote) {
                try {
                    $sent += $this->mailer->sendPollWinner($vote, $poll, $product) ? 1 : 0;
                } catch (\Throwable $e) {
                    $this->logger->error('Vote : e-mail au votant non envoyé ('.$e->getMessage().')');
                }
                $vote->setEmail(null);
            }
            $poll->markNotified();
        }
        $this->em->flush();

        return $sent;
    }

    /** Fin de conservation : votes terminés depuis plus de N mois, empreintes de connexion et e-mails effacés. @return int votes concernés */
    public function purge(\DateTimeImmutable $cut, bool $dry = false): int
    {
        $votes = $this->em->createQueryBuilder()->select('v')->from(PollVote::class, 'v')->join('v.poll', 'p')
            ->where('p.endsAt < :cut')->andWhere('v.ipHash IS NOT NULL OR v.email IS NOT NULL')->setParameter('cut', $cut)->getQuery()->getResult();
        if (!$dry) {
            foreach ($votes as $v) {
                $v->anonymize();
            }
            $this->em->flush();
        }

        return \count($votes);
    }

    public function find(int $id): ?Poll
    {
        return $this->polls->find($id);
    }

    // ---

    /** Résultats visibles si l'on a voté ou si le vote est terminé (sinon, ils influenceraient le choix) */
    public function publicArray(Poll $poll, ?PollVote $mine): array
    {
        $state = $poll->state();
        $total = array_sum(array_map(static fn (PollOption $o) => $o->getVotes(), $poll->getOptions()));
        $show = $mine !== null || $state === 'closed';
        $max = max([0, ...array_map(static fn (PollOption $o) => $o->getVotes(), $poll->getOptions())]);
        $product = $poll->getProduct();

        return [
            'id' => $poll->getId(),
            'title' => $poll->getTitle(), 'titleEn' => $poll->getTitleEn(),
            'intro' => $poll->getIntro(), 'introEn' => $poll->getIntroEn(),
            'startsAt' => $poll->getStartsAt()->format(\DATE_ATOM),
            'endsAt' => $poll->getEndsAt()->format(\DATE_ATOM),
            'state' => $state,
            'total' => $show ? $total : null,
            'myVote' => $mine?->getOption()->getId(),
            'options' => array_map(static fn (PollOption $o) => [
                'id' => $o->getId(), 'label' => $o->getLabel(), 'labelEn' => $o->getLabelEn(), 'image' => $o->getImage(),
                'votes' => $show ? $o->getVotes() : null,
                'percent' => $show ? ($total > 0 ? (int) round($o->getVotes() * 100 / $total) : 0) : null,
                'winner' => $state === 'closed' && $total > 0 && $o->getVotes() === $max,
            ], $poll->getOptions()),
            'product' => $product !== null && $product->isPublished() ? ['id' => $product->getId(), 'name' => $product->getName()] : null,
        ];
    }

    private function adminArray(Poll $poll): array
    {
        return $this->publicArray($poll, null) + [
            'results' => array_map(static fn (PollOption $o) => ['id' => $o->getId(), 'votes' => $o->getVotes()], $poll->getOptions()),
            'votes' => array_sum(array_map(static fn (PollOption $o) => $o->getVotes(), $poll->getOptions())),
            'subscribers' => \count($this->polls->subscribers($poll)),
            'notifiedAt' => $poll->getNotifiedAt()?->format(\DATE_ATOM),
            'productId' => $poll->getProduct()?->getId(),
        ];
    }

    private function myVote(Poll $poll, ?string $voterKey): ?PollVote
    {
        return $voterKey !== null && preg_match('/^[a-f0-9]{32}$/', strtolower($voterKey)) ? $this->polls->voteOf($poll, hash('sha256', strtolower($voterKey))) : null;
    }

    private function voterKey(mixed $raw): string
    {
        $key = \is_string($raw) ? strtolower($raw) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
            throw new ValidationFailedException(['option' => 'Votre navigateur bloque l’enregistrement du vote. Réessayez sans navigation privée.']);
        }

        return hash('sha256', $key); // on ne stocke que l'empreinte de la clé du navigateur
    }

    private function date(mixed $raw): ?\DateTimeImmutable
    {
        if (!\is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($raw, new \DateTimeZone('Europe/Paris'));
        } catch (\Exception) {
            return null;
        }
    }
}
