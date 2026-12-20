<?php

namespace App\Command;

use App\Service\DateReminderService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// Rappel des dates importantes : e-mail « … approche » N jours avant chaque date notée par les clients (une fois par an et par date).
// À planifier une fois par jour :  15 9 * * *  cd ~/dab.api && php bin/console app:send-date-reminders --env=prod
//   --dry-run : liste ce qui serait envoyé, sans rien envoyer
#[AsCommand(name: 'app:send-date-reminders', description: 'Envoie les rappels des dates importantes du jour')]
final class SendDateRemindersCommand extends Command
{
    public function __construct(private readonly DateReminderService $service)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Ne rien envoyer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dry = (bool) $input->getOption('dry-run');
        $res = $this->service->run(new \DateTimeImmutable('today', new \DateTimeZone('Europe/Paris')), $dry);
        if ($res['details'] !== []) {
            $io->table(['Rappel', 'Résultat'], $res['details']);
        }
        $io->success(sprintf('%d rappel(s) %s, %d échec(s).', $res['sent'], $dry ? 'à envoyer' : 'envoyé(s)', $res['failed']));

        return $res['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
