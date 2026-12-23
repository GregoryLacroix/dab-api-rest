<?php

namespace App\Command;

use App\Repository\ProductRepository;
use App\Service\ProductColors;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// Calcule les couleurs de tous les produits existants (une fois après la mise en place du filtre ; ensuite, c'est automatique
// à chaque enregistrement d'un produit)
#[AsCommand(name: 'app:products:colors', description: 'Calcule les couleurs dominantes des photos de produits (filtre par couleur)')]
final class ProductColorsCommand extends Command
{
    public function __construct(private readonly ProductRepository $products, private readonly ProductColors $colors, private readonly EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rows = [];
        foreach ($this->products->findAll() as $p) {
            $this->colors->refresh($p);
            $rows[] = [$p->getId(), mb_strimwidth($p->getName(), 0, 40, '…'), implode(', ', $p->getColors()) ?: '—'];
        }
        $this->em->flush();
        $io->table(['#', 'Produit', 'Couleurs'], $rows);
        $io->success(\count($rows).' produit(s) analysé(s). Corrigez au besoin la photo principale d’un produit puis enregistrez-le : ses couleurs sont recalculées.');

        return Command::SUCCESS;
    }
}
