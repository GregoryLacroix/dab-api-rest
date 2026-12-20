<?php

namespace App\Service;

use App\Entity\DateReminder;
use App\Entity\User;
use App\Repository\DateReminderRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Rappels des dates importantes : enregistrement par le client, puis envoi quotidien (commande app:send-date-reminders)
 * de l'e-mail « {date} approche » N jours avant chaque occurrence annuelle.
 */
final class DateReminderService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DateReminderRepository $reminders,
        private readonly SiteContent $content,
        private readonly AppMailer $mailer,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->content->isEnabled('reminders');
    }

    public function create(User $user, array $d, string $lang): DateReminder
    {
        if ($this->reminders->countForUser($user) >= DateReminder::MAX_PER_USER) {
            throw new ValidationFailedException(['label' => 'Vous avez déjà '.DateReminder::MAX_PER_USER.' dates enregistrées.']);
        }
        [$label, $day, $month, $before] = $this->validate($d);
        $r = new DateReminder($user, $label, $day, $month, $before, $lang);
        $this->em->persist($r);
        $this->em->flush();

        return $r;
    }

    public function update(DateReminder $r, array $d): void
    {
        [$label, $day, $month, $before] = $this->validate($d);
        $r->edit($label, $day, $month, $before);
        $this->em->flush();
    }

    public function delete(DateReminder $r): void
    {
        $this->em->remove($r);
        $this->em->flush();
    }

    /** Prochaine occurrence (aujourd'hui compris) ; 29 février -> 28 février les années non bissextiles */
    public static function nextOccurrence(int $day, int $month, \DateTimeImmutable $today): \DateTimeImmutable
    {
        $today = $today->setTime(0, 0);
        $year = (int) $today->format('Y');
        foreach ([$year, $year + 1] as $y) {
            $d = min($day, (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $month)))->format('t'));
            $date = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $month, $d), $today->getTimezone());
            if ($date >= $today) {
                return $date;
            }
        }

        return $today; // inatteignable
    }

    /**
     * Rappels à envoyer aujourd'hui : on est entre « N jours avant » et la veille de la date, et rien n'est parti cette année-là.
     * (La fenêtre rattrape un jour où la tâche planifiée n'aurait pas tourné.)
     *
     * @return list<array{0: DateReminder, 1: \DateTimeImmutable}>
     */
    public function due(\DateTimeImmutable $today): array
    {
        $due = [];
        foreach ($this->reminders->findAll() as $r) {
            $next = self::nextOccurrence($r->getDay(), $r->getMonth(), $today);
            $days = (int) $today->setTime(0, 0)->diff($next)->format('%a');
            if ($days >= 1 && $days <= $r->getDaysBefore() && $r->getLastSentYear() !== (int) $next->format('Y')) {
                $due[] = [$r, $next];
            }
        }

        return $due;
    }

    /** @return array{sent: int, failed: int, details: list<array{0: string, 1: string}>} */
    public function run(\DateTimeImmutable $today, bool $dryRun): array
    {
        $res = ['sent' => 0, 'failed' => 0, 'details' => []];
        if (!$this->isEnabled()) {
            $res['details'][] = ['—', 'Option « Rappel des dates » désactivée : rien n’est envoyé.'];

            return $res;
        }
        foreach ($this->due($today) as [$r, $next]) {
            $who = $r->getUser()->getEmail().' · '.$r->getLabel().' · '.$next->format('d/m/Y');
            if ($dryRun) {
                $res['details'][] = [$who, 'à envoyer'];
                ++$res['sent'];
                continue;
            }
            if ($this->send($r, $next, $today)) {
                $r->markSent((int) $next->format('Y'));
                $this->em->flush();
                $res['details'][] = [$who, 'envoyé'];
                ++$res['sent'];
            } else {
                $res['details'][] = [$who, 'échec (nouvel essai demain)'];
                ++$res['failed'];
            }
        }

        return $res;
    }

    /** E-mail de test pour l'admin (un rappel fictif « Anniversaire de Julie » dans 14 jours) */
    public function sendTest(User $admin): bool
    {
        $today = new \DateTimeImmutable('today');
        $date = $today->modify('+14 days');
        $fake = new DateReminder($admin, 'Anniversaire de Julie', (int) $date->format('j'), (int) $date->format('n'), 14, 'fr');

        return $this->send($fake, $date, $today, true);
    }

    private function send(DateReminder $r, \DateTimeImmutable $date, \DateTimeImmutable $today, bool $test = false): bool
    {
        $settings = $this->content->get()['reminders'] ?? [];
        $en = $r->getLang() === 'en';

        return $this->mailer->sendDateReminder(
            $r,
            $date,
            (int) $today->setTime(0, 0)->diff($date)->format('%a'),
            (string) (($en ? ($settings['introEn'] ?? '') : '') ?: ($settings['intro'] ?? '')),
            $this->content->isEnabled('giftFinder'),
            $test,
        );
    }

    /** @return array{0: string, 1: int, 2: int, 3: int} */
    private function validate(array $d): array
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', (string) ($d['label'] ?? '')));
        $day = filter_var($d['day'] ?? null, FILTER_VALIDATE_INT);
        $month = filter_var($d['month'] ?? null, FILTER_VALIDATE_INT);
        $before = filter_var($d['daysBefore'] ?? 14, FILTER_VALIDATE_INT);
        $errors = [];
        if ($label === '') {
            $errors['label'] = 'Indiquez ce que vous fêtez (ex. : anniversaire de Julie).';
        } elseif (mb_strlen($label) > 60) {
            $errors['label'] = '60 caractères au maximum.';
        }
        if ($month === false || $month < 1 || $month > 12) {
            $errors['month'] = 'Choisissez un mois.';
        } elseif ($day === false || $day < 1 || $day > [31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][$month - 1]) {
            $errors['day'] = 'Ce jour n’existe pas dans ce mois.';
        }
        if (!\in_array($before, DateReminder::DAYS_BEFORE, true)) {
            $errors['daysBefore'] = 'Choisissez quand être prévenu.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        return [$label, (int) $day, (int) $month, (int) $before];
    }
}
