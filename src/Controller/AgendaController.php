<?php

namespace App\Controller;

use App\Entity\MarketEvent;
use App\Repository\MarketEventRepository;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Agenda des marchés, foires et salons : page publique /agenda, encart de l'accueil, gestion dans le back-office
final class AgendaController extends ApiController
{
    public function __construct(
        private readonly MarketEventRepository $events,
        private readonly EntityManagerInterface $em,
        private readonly SiteContent $content,
    ) {
    }

    // Public : { enabled, data: [événements à venir ou en cours] } ; agenda désactivé -> liste vide
    #[Route('/api/agenda', name: 'api_agenda', methods: ['GET'])]
    public function index(): JsonResponse
    {
        $enabled = $this->content->isEnabled('agenda');

        return new JsonResponse([
            'enabled' => $enabled,
            'data' => $enabled ? array_map(static fn (MarketEvent $e) => $e->toArray(), $this->events->upcoming()) : [],
        ], 200, ['Cache-Control' => 'no-cache']); // toujours à jour : un article publié ou une date ajoutée apparaît tout de suite
    }

    // Back-office : à venir (et non publiés), ou passés avec ?past=1
    #[Route('/api/admin/agenda', name: 'api_admin_agenda', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminIndex(Request $request): JsonResponse
    {
        $list = $request->query->getBoolean('past') ? $this->events->past() : $this->events->upcoming(false);

        return new JsonResponse(['enabled' => $this->content->isEnabled('agenda'), 'data' => array_map(static fn (MarketEvent $e) => $e->toArray(), $list)]);
    }

    #[Route('/api/admin/agenda', name: 'api_admin_agenda_create', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function create(Request $request): JsonResponse
    {
        $event = new MarketEvent();
        $this->fill($event, $this->body($request));
        $this->em->persist($event);
        $this->em->flush();

        return new JsonResponse($event->toArray(), 201);
    }

    #[Route('/api/admin/agenda/{id}', name: 'api_admin_agenda_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function update(int $id, Request $request): JsonResponse
    {
        $event = $this->events->find($id) ?? throw new NotFoundHttpException('Événement introuvable.');
        $this->fill($event, $this->body($request));
        $this->em->flush();

        return new JsonResponse($event->toArray());
    }

    #[Route('/api/admin/agenda/{id}', name: 'api_admin_agenda_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(int $id): Response
    {
        $event = $this->events->find($id) ?? throw new NotFoundHttpException('Événement introuvable.');
        $this->em->remove($event);
        $this->em->flush();

        return new Response(null, 204);
    }

    private function fill(MarketEvent $event, array $d): void
    {
        $text = static fn (string $key, int $max) => mb_substr(trim(\is_string($d[$key] ?? null) ? $d[$key] : ''), 0, $max + 1);
        $errors = [];
        $name = $text('name', 120);
        if ($name === '' || mb_strlen($name) > 120) {
            $errors['name'] = 'Nom obligatoire (120 caractères au maximum).';
        }
        $date = static fn (string $key) => \is_string($d[$key] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d[$key])
            ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $d[$key], new \DateTimeZone('Europe/Paris')) ?: null) : null;
        $startsOn = $date('startsOn');
        $endsOn = $date('endsOn');
        if ($startsOn === null) {
            $errors['startsOn'] = 'Date obligatoire.';
        }
        if (($d['endsOn'] ?? '') !== '' && $d['endsOn'] !== null && $endsOn === null) {
            $errors['endsOn'] = 'Date invalide.';
        } elseif ($startsOn !== null && $endsOn !== null && $endsOn < $startsOn) {
            $errors['endsOn'] = 'Le dernier jour doit être après le premier.';
        } elseif ($startsOn !== null && $endsOn !== null && $startsOn->diff($endsOn)->days > 31) {
            $errors['endsOn'] = 'Un mois au maximum.';
        }
        $placeName = $text('placeName', 120);
        if ($placeName === '' || mb_strlen($placeName) > 120) {
            $errors['placeName'] = 'Lieu obligatoire (ex. « Place du marché »).';
        }
        $address = $text('address', 255);
        if ($address === '' || mb_strlen($address) > 255) {
            $errors['address'] = 'Adresse ou ville obligatoire.';
        }
        foreach (['nameEn' => 120, 'hours' => 120, 'description' => 3000, 'descriptionEn' => 3000] as $key => $max) {
            if (mb_strlen($text($key, $max)) > $max) {
                $errors[$key] = $max.' caractères au maximum.';
            }
        }
        foreach (['image', 'url'] as $key) {
            $v = $text($key, 500);
            if ($v !== '' && (mb_strlen($v) > 500 || !preg_match('~^https?://\S+$~', $v))) {
                $errors[$key] = 'Adresse http(s)://… attendue.';
            }
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        $orNull = static fn (string $v) => $v === '' ? null : $v;
        $event->fill($name, $orNull($text('nameEn', 120)), $startsOn, $endsOn, $orNull($text('hours', 120)), $placeName, $address,
            $orNull($text('description', 3000)), $orNull($text('descriptionEn', 3000)), $orNull($text('image', 500)), $orNull($text('url', 500)),
            ($d['published'] ?? true) !== false);
    }
}
