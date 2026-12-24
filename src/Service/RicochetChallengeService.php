<?php

namespace App\Service;

use App\Entity\PromoCode;
use App\Entity\RicochetScore;
use App\Entity\RicochetWinner;
use App\Entity\User;
use App\Repository\PromoCodeRepository;
use App\Repository\RicochetScoreRepository;
use App\Repository\RicochetWinnerRepository;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Défi ricochets du mois (option « ricochetChallenge »).
 *
 * Chaque lancer d'un client connecté est calculé ici : le navigateur envoie seulement la force (0 à 1) au moment du lâcher,
 * le serveur ajoute sa part de chance et renvoie le nombre de ricochets. Un nombre de lancers par jour et un délai minimal
 * entre deux lancers limitent les essais en rafale. À la fin du mois, les meilleurs (à égalité : le premier arrivé)
 * reçoivent un bon d'achat ; l'attribution se fait d'elle-même au premier passage du mois suivant, sans tâche planifiée.
 */
class RicochetChallengeService
{
    private const TZ = 'Europe/Paris';
    /** Délai minimal entre deux lancers comptés (le vol du galet dure 2 à 4 s) */
    private const MIN_GAP_SECONDS = 2;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RicochetScoreRepository $scores,
        private readonly RicochetWinnerRepository $winners,
        private readonly PromoCodeRepository $promos,
        private readonly SiteContent $content,
        private readonly AppMailer $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->content->isEnabled('ricochetChallenge');
    }

    /** @return array{winners: int, amount: float, minOrder: float, validDays: int, dailyThrows: int} */
    public function settings(): array
    {
        $s = array_replace(SiteContent::DEFAULTS['ricochetChallenge'], (array) ($this->content->get()['ricochetChallenge'] ?? []));

        return ['winners' => (int) $s['winners'], 'amount' => (float) $s['amount'], 'minOrder' => (float) $s['minOrder'],
            'validDays' => (int) $s['validDays'], 'dailyThrows' => (int) $s['dailyThrows']];
    }

    public static function monthKey(\DateTimeImmutable $now): string
    {
        return $now->setTimezone(new \DateTimeZone(self::TZ))->format('Y-m');
    }

    public static function previousMonth(\DateTimeImmutable $now): string
    {
        return $now->setTimezone(new \DateTimeZone(self::TZ))->modify('first day of last month')->format('Y-m');
    }

    /** Premier jour du mois suivant à minuit (heure de Paris) : fin du défi en cours */
    public static function monthEnds(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->setTimezone(new \DateTimeZone(self::TZ))->modify('first day of next month')->setTime(0, 0);
    }

    /** Plafond théorique (lâcher parfait et meilleure chance) */
    public const MAX_SKIPS = 20;

    /**
     * Ricochets d'un lancer (même formule que le jeu du site, la chance étant tirée ici) :
     * - précision : courbe raide autour de l'idéal (0,8 de force), jusqu'à 17 ;
     * - bonus : +2 à moins de 0,015 du trait, +1 à moins de 0,035 ;
     * - chance : ±1 ; au-delà de 0,97 de force, le galet plonge (0).
     */
    public static function skipsFor(float $power, float $luck): int
    {
        if ($power > 0.97 || $power < 0) {
            return 0;
        }
        $d = abs($power - 0.8);
        $quality = max(0.0, 1 - $d / 0.75);
        $bonus = $d < 0.015 ? 2 : ($d < 0.035 ? 1 : 0);

        return min(self::MAX_SKIPS, max(0, (int) round($quality ** 2.2 * 17 + $bonus + ($luck - 0.5) * 2)));
    }

    /** « Julie Martin » → « Julie M. » (classement public : jamais le nom complet ni l'e-mail) */
    public static function displayName(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $first = $parts[0] ?? '';
        if ($first === '') {
            return 'Anonyme';
        }
        $last = \count($parts) > 1 ? mb_strtoupper(mb_substr((string) end($parts), 0, 1)).'.' : '';

        return trim(mb_convert_case(mb_strtolower($first), \MB_CASE_TITLE).' '.$last);
    }

    /**
     * Un lancer compté.
     *
     * @return array{skips: int, best: int, rank: ?int, throwsLeft: int, record: bool}
     * @throws \DomainException 'disabled' | 'power' | 'limit' | 'fast'
     */
    public function throw(User $user, mixed $power, ?\DateTimeImmutable $now = null): array
    {
        if (!$this->isEnabled()) {
            throw new \DomainException('disabled');
        }
        if (!is_numeric($power) || (float) $power < 0 || (float) $power > 1) {
            throw new \DomainException('power');
        }
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->awardPending($now);
        $month = self::monthKey($now);
        $day = $now->setTimezone(new \DateTimeZone(self::TZ))->format('Y-m-d');
        $s = $this->settings();
        $score = $this->scores->findFor($user, $month);
        if ($score === null) {
            $score = new RicochetScore($user, $month);
            $this->em->persist($score);
        }
        if ($score->throwsOn($day) >= $s['dailyThrows']) {
            throw new \DomainException('limit');
        }
        $last = $score->getLastThrowAt();
        if ($last !== null && $now->getTimestamp() - $last->getTimestamp() < self::MIN_GAP_SECONDS) {
            throw new \DomainException('fast');
        }
        $before = $score->getBest();
        $skips = self::skipsFor((float) $power, random_int(0, 1_000_000) / 1_000_000);
        $score->record($skips, $day, $now);
        $this->em->flush();

        return ['skips' => $skips, 'best' => $score->getBest(), 'rank' => $this->scores->rankOf($score),
            'throwsLeft' => max(0, $s['dailyThrows'] - $score->throwsOn($day)), 'record' => $skips > $before && $skips > 0];
    }

    /** Vue publique : classement du mois (10 premiers), mon score, les gagnants du mois dernier */
    public function summary(?User $user, ?\DateTimeImmutable $now = null): array
    {
        if (!$this->isEnabled()) {
            return ['enabled' => false];
        }
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->awardPending($now);
        $month = self::monthKey($now);
        $day = $now->setTimezone(new \DateTimeZone(self::TZ))->format('Y-m-d');
        $s = $this->settings();
        $mine = $user !== null ? $this->scores->findFor($user, $month) : null;
        $board = [];
        foreach ($this->scores->top($month, 10) as $i => $row) {
            $board[] = ['rank' => $i + 1, 'name' => self::displayName($row->getUser()->getName()), 'best' => $row->getBest(), 'me' => $user !== null && $row->getUser()->getId() === $user->getId()];
        }
        $prev = self::previousMonth($now);

        return [
            'enabled' => true,
            'month' => $month,
            'monthEnds' => self::monthEnds($now)->format(\DATE_ATOM),
            'winners' => $s['winners'], 'amount' => $s['amount'], 'minOrder' => $s['minOrder'], 'validDays' => $s['validDays'], 'dailyThrows' => $s['dailyThrows'],
            'players' => $this->scores->countPlayers($month),
            'leaderboard' => $board,
            'mine' => $user === null ? null : ['best' => $mine?->getBest() ?? 0, 'rank' => $mine !== null ? $this->scores->rankOf($mine) : null,
                'throwsLeft' => max(0, $s['dailyThrows'] - ($mine?->throwsOn($day) ?? 0))],
            'lastMonth' => ['month' => $prev, 'winners' => array_map(static fn (RicochetWinner $w) => ['rank' => $w->getRank(), 'name' => self::displayName($w->getUser()->getName()), 'score' => $w->getScore()], $this->winners->forMonth($prev))],
        ];
    }

    /**
     * Attribue les bons du mois précédent s'ils ne l'ont pas encore été (appelé à chaque passage : une seule requête
     * légère tant que tout est attribué). Renvoie le nombre de gagnants créés.
     */
    public function awardPending(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $month = self::previousMonth($now);
        if ($this->winners->count(['month' => $month]) > 0 || $this->scores->countPlayers($month) === 0) {
            return 0;
        }
        $s = $this->settings();
        $conn = $this->em->getConnection();
        $lock = $conn->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        if ($lock) {
            $conn->executeQuery("SELECT GET_LOCK('dab_ricochet_award', 10)");
        }
        $created = [];
        try {
            if ($this->winners->count(['month' => $month]) > 0) {
                return 0; // un autre passage vient de le faire
            }
            $endsAt = $now->setTimezone(new \DateTimeZone(self::TZ))->modify('+'.$s['validDays'].' days')->setTime(23, 59, 59);
            foreach ($this->scores->top($month, $s['winners']) as $i => $row) {
                do {
                    $code = 'RICOCHET-'.substr(str_shuffle(str_repeat('ABCDEFGHJKMNPQRSTUVWXYZ23456789', 2)), 0, 5);
                } while ($this->promos->findByCode($code) !== null);
                $this->em->persist((new PromoCode())->setCode($code)->setKind(PromoCode::FIXED)->setValue((int) round($s['amount'] * 100))
                    ->setMinOrderCents((int) round($s['minOrder'] * 100))->setMaxUses(1)->setOnePerCustomer(true)
                    ->setEndsAt($endsAt->setTimezone(new \DateTimeZone('UTC')))->setActive(true));
                $winner = new RicochetWinner($row->getUser(), $month, $i + 1, $row->getBest(), $code);
                $this->em->persist($winner);
                $created[] = $winner;
            }
            $this->em->flush();
        } finally {
            if ($lock) {
                $conn->executeQuery("SELECT RELEASE_LOCK('dab_ricochet_award')");
            }
        }
        foreach ($created as $w) {
            try {
                $this->mailer->sendRicochetReward($w->getUser(), $w->getPromoCode(), $s['amount'], $s['minOrder'], $endsAt, $w->getScore(), $w->getRank(), $month);
            } catch (\Throwable $e) {
                $this->logger->warning('Défi ricochets : e-mail du bon non envoyé', ['error' => $e->getMessage()]);
            }
        }

        return \count($created);
    }

    /**
     * Back-office : renvoie tout de suite l'e-mail d'un gagnant.
     *
     * @return array{sent: bool, email: string, error: ?string}
     */
    public function resend(string $month, int $rank): array
    {
        $w = $this->winners->findOneBy(['month' => $month, 'rank' => $rank]);
        $promo = $w !== null ? $this->promos->findByCode($w->getPromoCode()) : null;
        if ($w === null || $promo === null) {
            throw new \DomainException('unknown');
        }
        $sent = $this->mailer->sendRicochetReward($w->getUser(), $promo->getCode(), $promo->getValue() / 100, $promo->getMinOrderCents() / 100,
            $promo->getEndsAt() ?? new \DateTimeImmutable('+30 days'), $w->getScore(), $w->getRank(), $w->getMonth(), true);

        return ['sent' => $sent, 'email' => $w->getUser()->getEmail(), 'error' => $sent ? null : $this->mailer->lastError()];
    }

    /** Back-office : classement complet du mois (avec e-mails) et gagnants des mois passés */
    public function admin(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->awardPending($now);
        $month = self::monthKey($now);
        $board = [];
        foreach ($this->scores->top($month, 30) as $i => $r) {
            $board[] = ['rank' => $i + 1, 'name' => $r->getUser()->getName(), 'email' => $r->getUser()->getEmail(),
                'best' => $r->getBest(), 'bestAt' => $r->getBestAt()?->format(\DATE_ATOM), 'throws' => $r->getThrowsTotal()];
        }
        $winners = array_map(function (RicochetWinner $w) {
            $promo = $this->promos->findByCode($w->getPromoCode());

            return ['month' => $w->getMonth(), 'rank' => $w->getRank(), 'name' => $w->getUser()->getName(), 'email' => $w->getUser()->getEmail(),
                'score' => $w->getScore(), 'code' => $w->getPromoCode(), 'used' => $promo !== null && $promo->getUsedCount() > 0];
        }, $this->winners->recent());

        return ['enabled' => $this->isEnabled(), 'settings' => $this->settings(), 'month' => $month, 'monthEnds' => self::monthEnds($now)->format(\DATE_ATOM),
            'players' => $this->scores->countPlayers($month), 'leaderboard' => $board, 'winners' => $winners];
    }
}
