<?php

namespace App\Command;

use App\Entity\PebbleSighting;
use App\Entity\TravelPebble;
use App\Service\Geocoder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// Galets voyageurs : retrouve la position approximative (d'après le lieu indiqué) des points de départ et des découvertes
// enregistrés sans position. À lancer une fois :  php bin/console app:travelers:locate --env=prod
#[AsCommand(name: 'app:travelers:locate', description: 'Positionne sur la carte les galets voyageurs et découvertes sans coordonnées')]
final class LocateTravelersCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Geocoder $geocoder)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rows = [];
        foreach ($this->em->getRepository(TravelPebble::class)->findAll() as $p) {
            if ($p->hasStartPosition()) {
                continue;
            }
            if (($pos = $this->geocoder->locate($p->getStartPlace())) !== null) {
                $p->setStartPosition(...$pos);
                $rows[] = ['Départ « '.$p->getName().' »', $p->getStartPlace(), implode(', ', $pos)];
            }
            usleep(1_100_000); // Nominatim : une requête par seconde au plus
        }
        foreach ($this->em->getRepository(PebbleSighting::class)->findBy(['lat' => null]) as $s) {
            if (($pos = $this->geocoder->locate($s->getCity())) !== null) {
                $s->setPosition(...$pos);
                $rows[] = ['Découverte de « '.$s->getPebble()->getName().' »', $s->getCity(), implode(', ', $pos)];
            }
            usleep(1_100_000);
        }
        $this->em->flush();
        if ($rows !== []) {
            $io->table(['Quoi', 'Lieu', 'Position'], $rows);
        }
        $io->success(\count($rows).' position(s) retrouvée(s).');

        return Command::SUCCESS;
    }
}
