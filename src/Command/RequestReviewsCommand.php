<?php

namespace App\Command;

use App\Service\ReviewRequestService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// Demande d'avis UNIQUE, 10 jours après l'expédition (avec lien de désinscription dans chaque e-mail).
// À planifier une fois par jour :  30 9 * * *  cd ~/dab.api && php bin/console app:request-reviews --env=prod
//   --after : jours après l'expédition (défaut 10)    --within : ne pas écrire au-delà de N jours (défaut 30)
//   --dry-run : liste ce qui serait envoyé, sans rien envoyer (à faire en premier !)
#[AsCommand(name: 'app:request-reviews', description: 'Envoie la demande d’avis (une fois) pour les commandes expédiées')]
final class RequestReviewsCommand extends Command
{
    public function __construct(private readonly ReviewRequestService $requests)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('after', null, InputOption::VALUE_REQUIRED, 'Jours après l’expédition', '10')
            ->addOption('within', null, InputOption::VALUE_REQUIRED, 'Jours maximum après l’expédition', '30')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Ne rien envoyer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $after = max(3, (int) $input->getOption('after'));
        $within = max($after + 1, (int) $input->getOption('within'));
        $res = $this->requests->run(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $after, $within, (bool) $input->getOption('dry-run'));

        if ($res['details'] !== []) {
            $io->table(['Commande', 'Résultat'], $res['details']);
        }
        $io->success(sprintf('%d demande(s) %s, %d ignorée(s).', $res['sent'], $input->getOption('dry-run') ? 'à envoyer' : 'envoyée(s)', $res['skipped']));

        return Command::SUCCESS;
    }
}
