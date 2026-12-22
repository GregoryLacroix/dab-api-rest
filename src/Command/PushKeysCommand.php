<?php

namespace App\Command;

use App\Service\Push\WebPushCrypto;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Crée les clés VAPID des notifications du back-office et les ajoute à .env.local (jamais dans Git). La clé privée n'est pas
 * affichée. À lancer une seule fois : changer de clés désabonne tous les appareils (il suffit alors de réactiver sur chacun).
 */
#[AsCommand(name: 'app:push:keys', description: 'Crée les clés des notifications du back-office (VAPID) dans .env.local')]
final class PushKeysCommand extends Command
{
    public function __construct(#[Autowire('%kernel.project_dir%')] private readonly string $projectDir)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Remplacer des clés existantes (tous les appareils devront se réabonner)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = $this->projectDir.'/.env.local';
        $current = is_file($file) ? (string) file_get_contents($file) : '';
        $has = preg_match('/^VAPID_PRIVATE_KEY=.+$/m', $current) === 1;
        if ($has && !$input->getOption('force')) {
            $io->success('Les clés existent déjà dans .env.local : rien à faire.');

            return Command::SUCCESS;
        }

        [$public, $private] = WebPushCrypto::createKeys();
        $lines = "VAPID_PUBLIC_KEY=".WebPushCrypto::b64($public)."\nVAPID_PRIVATE_KEY=".WebPushCrypto::b64($private)."\n";
        $kept = preg_replace('/^VAPID_(PUBLIC|PRIVATE)_KEY=.*\R?/m', '', $current);
        $content = rtrim((string) $kept)."\n\n# Notifications du back-office (app:push:keys)\n".$lines;
        if (file_put_contents($file, ltrim($content), LOCK_EX) === false) {
            $io->error('Impossible d’écrire dans '.$file);

            return Command::FAILURE;
        }
        @chmod($file, 0600);

        $io->success(['Clés ajoutées à .env.local (droits 600).', 'Lancez maintenant : php bin/console cache:clear --env=prod']);

        return Command::SUCCESS;
    }
}
