<?php

namespace App\Service;

use App\Entity\Workshop;
use App\Repository\WorkshopRepository;
use App\Repository\WorkshopWaitlistRepository;
use Doctrine\ORM\EntityManagerInterface;

// Liste d'attente : dès que des places se libèrent sur une session, les inscrits (pas encore prévenus) dont le nombre de places
// demandé tient dans ce qui est libre reçoivent un e-mail. Les places ne sont pas bloquées pour eux : le premier qui réserve les a.
final class WorkshopWaitlistNotifier
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly WorkshopRepository $workshops,
        private readonly WorkshopWaitlistRepository $waitlist,
        private readonly AppMailer $mailer,
    ) {
    }

    /** @return int nombre de personnes prévenues */
    public function notify(Workshop $workshop): int
    {
        if (!$workshop->isBookable() || $workshop->getId() === null) {
            return 0;
        }
        $left = $workshop->getCapacity() - $this->workshops->bookedNow($workshop->getId());
        if ($left <= 0) {
            return 0;
        }
        $sent = 0;
        foreach ($this->waitlist->waiting($workshop) as $entry) {
            if ($entry->getSeats() <= $left && $this->mailer->sendWaitlistSeatFree($entry, $left)) {
                $entry->markNotified();
                ++$sent;
            }
        }
        if ($sent > 0) {
            $this->em->flush();
        }

        return $sent;
    }
}
