<?php

namespace App\Command;

use App\Service\ReminderService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// Rappel UNIQUE par e-mail pour les commandes non payées, aux clients qui ont coché la case lors de la commande.
// À planifier toutes les heures :  0 * * * *  cd ~/dab.api && php bin/console app:remind-abandoned --env=prod
//   --after : minutes d'attente après la commande (défaut 120)    --within : ne pas relancer au-delà de N heures (défaut 48)
//   --dry-run : liste ce qui serait envoyé, sans rien envoyer
#[AsCommand(name: 'app:remind-abandoned', description: 'Envoie le rappel unique des commandes non finalisées (avec accord du client)')]
final class RemindAbandonedCommand extends Command
{
    public function __construct(private readonly ReminderService $reminders)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('after', null, InputOption::VALUE_REQUIRED, 'Minutes après la commande', '120')
            ->addOption('within', null, InputOption::VALUE_REQUIRED, 'Heures maximum après la commande', '48')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Ne rien envoyer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $after = max(45, (int) $input->getOption('after')); // jamais avant l'expiration de la page de paiement
        $within = max(1, (int) $input->getOption('within'));
        $res = $this->reminders->run(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $after, $within, (bool) $input->getOption('dry-run'));

        if ($res['details'] !== []) {
            $io->table(['Commande', 'Résultat'], $res['details']);
        }
        $io->success(sprintf('%d rappel(s) %s, %d ignoré(s).', $res['sent'], $input->getOption('dry-run') ? 'à envoyer' : 'envoyé(s)', $res['skipped']));

        return Command::SUCCESS;
    }
}
