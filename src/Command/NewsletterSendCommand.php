<?php

namespace App\Command;

use App\Repository\SubscriberRepository;
use App\Service\NewsletterService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// Envoie la newsletter par petits lots (les hébergeurs limitent le nombre d'e-mails par heure) et nettoie les inscriptions jamais confirmées.
// À planifier toutes les 10 minutes :  */10 * * * *  cd ~/dab.api && php bin/console app:newsletter-send --env=prod
//   --limit : nombre de messages par passage (défaut 30)
#[AsCommand(name: 'app:newsletter-send', description: 'Envoie le prochain lot de la newsletter en cours')]
final class NewsletterSendCommand extends Command
{
    public function __construct(private readonly NewsletterService $newsletter, private readonly SubscriberRepository $subscribers)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Messages par passage', '30');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $purged = $this->subscribers->purgePending(7);
        if ($purged > 0) {
            $io->writeln("$purged inscription(s) jamais confirmée(s) supprimée(s).");
        }

        $campaign = $this->newsletter->nextRunning();
        if ($campaign === null) {
            $io->success('Aucun envoi en cours.');

            return Command::SUCCESS;
        }
        [$sent, $failed, $done] = $this->newsletter->sendBatch($campaign, max(1, min(200, (int) $input->getOption('limit'))));
        $io->success(sprintf('Envoi n°%d : %d message(s) envoyé(s), %d échec(s)%s.', $campaign->getId(), $sent, $failed, $done ? ', envoi terminé' : ''));

        return Command::SUCCESS;
    }
}
