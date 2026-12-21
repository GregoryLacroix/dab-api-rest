<?php

namespace App\Command;

use App\Service\CollectionService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// « Ma collection » : à lancer une fois après l'activation, pour enregistrer les badges déjà mérités par les clients existants
// (statistiques du back-office à jour). Aucun bon d'achat ni e-mail : les récompenses ne partent qu'au paiement d'une commande.
//   php bin/console app:collection:sync --env=prod
#[AsCommand(name: 'app:collection:sync', description: 'Enregistre les badges de collectionneur déjà mérités (sans bon d’achat ni e-mail)')]
final class CollectionSyncCommand extends Command
{
    public function __construct(private readonly CollectionService $service)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->service->isEnabled()) {
            $io->warning('« Ma collection » est désactivée dans le back-office : rien à faire.');

            return Command::SUCCESS;
        }
        $io->success($this->service->syncAll().' badge(s) enregistré(s).');

        return Command::SUCCESS;
    }
}
