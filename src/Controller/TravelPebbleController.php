<?php

namespace App\Controller;

use App\Entity\PebbleSighting;
use App\Entity\TravelPebble;
use App\Repository\PebbleSightingRepository;
use App\Repository\TravelPebbleRepository;
use App\Service\SiteContent;
use App\Service\TravelPebbleService;
use App\Service\ValidationFailedException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Galets voyageurs : pages publiques (si la rubrique est activée), découvertes, gestion dans le back-office
final class TravelPebbleController extends ApiController
{
    public function __construct(
        private readonly TravelPebbleRepository $pebbles,
        private readonly PebbleSightingRepository $sightings,
        private readonly TravelPebbleService $service,
        private readonly SiteContent $content,
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'limiter.review')] private readonly RateLimiterFactory $limiter,
    ) {
    }

    // Public : tous les galets, avec leur voyage (pour la grande carte) -> { enabled, data: [galet + points] }
    #[Route('/api/travelers', name: 'api_travelers', methods: ['GET'])]
    public function index(): JsonResponse
    {
        if (!$this->content->isEnabled('travelers')) {
            return new JsonResponse(['enabled' => false, 'data' => []], 200, ['Cache-Control' => 'no-cache']);
        }
        $list = $this->pebbles->listed();
        $by = $this->sightings->visibleFor($list);

        return new JsonResponse(['enabled' => true, 'data' => array_map(static fn (TravelPebble $p) => $p->toArray($by[$p->getId()] ?? []) + [
            'points' => array_values(array_filter(array_map(static fn (PebbleSighting $s) => $s->getLat() === null ? null : ['lat' => $s->getLat(), 'lng' => $s->getLng(), 'city' => $s->getCity()], $by[$p->getId()] ?? []))),
        ], $list)], 200, ['Cache-Control' => 'no-cache']);
    }

    /** Accueil : chiffres du voyage et dernière découverte { enabled, pebbles, km, cities, sightings, latest } (rien si aucune découverte) */
    #[Route('/api/travelers/summary', name: 'api_travelers_summary', methods: ['GET'], priority: 1)]
    public function summary(): JsonResponse
    {
        if (!$this->content->isEnabled('travelers')) {
            return new JsonResponse(['enabled' => false], 200, ['Cache-Control' => 'no-cache']);
        }
        $list = $this->pebbles->listed();
        $by = $this->sightings->visibleFor($list);
        $km = 0;
        $cities = [];
        $count = 0;
        $latest = null;
        foreach ($list as $p) {
            $all = $by[$p->getId()] ?? [];
            $km += $p->toArray($all)['km'];
            $count += \count($all);
            foreach ($all as $s) {
                if ($s->getCity() !== null && $s->getCity() !== '') {
                    $cities[mb_strtolower(trim($s->getCity()))] = true;
                }
                if ($latest === null || $s->getCreatedAt() > $latest->getCreatedAt()) {
                    $latest = $s;
                }
            }
        }
        $latestPebble = $latest?->getPebble();

        return new JsonResponse([
            'enabled' => true,
            'pebbles' => \count($list),
            'km' => $km,
            'cities' => \count($cities),
            'sightings' => $count,
            'latest' => $latest === null ? null : [
                'city' => $latest->getCity(),
                'date' => $latest->getCreatedAt()->format(\DATE_ATOM),
                'photo' => $latest->toPublicArray()['photo'],
                'pebble' => array_intersect_key($latestPebble->toArray(), array_flip(['code', 'name', 'nameEn', 'image'])),
            ],
        ], 200, ['Cache-Control' => 'no-cache']);
    }

    // Public : un galet (page du QR code) et toutes ses découvertes
    #[Route('/api/travelers/{code}', name: 'api_traveler', requirements: ['code' => '[A-Za-z0-9]{4,12}'], methods: ['GET'])]
    public function show(string $code): JsonResponse
    {
        $p = $this->find($code);
        $list = $this->sightings->visibleFor([$p])[$p->getId()] ?? [];

        return new JsonResponse($p->toArray($list) + ['sightings' => array_map(static fn (PebbleSighting $s) => $s->toPublicArray(), $list)], 200, ['Cache-Control' => 'no-cache']);
    }

    // Public, multipart/form-data : name, city, lat?, lng?, message?, photo?, consent (si photo), website (piège à robots)
    #[Route('/api/travelers/{code}/sightings', name: 'api_traveler_sighting', requirements: ['code' => '[A-Za-z0-9]{4,12}'], methods: ['POST'])]
    public function addSighting(string $code, Request $request): JsonResponse
    {
        $p = $this->find($code);
        $this->throttle($this->limiter, 'traveler'.($request->getClientIp() ?? 'unknown'));
        if (trim((string) $request->request->get('website', '')) !== '') {
            return new JsonResponse(['ok' => true], 201); // robot : on fait comme si
        }
        $lang = $request->getPreferredLanguage(['fr', 'en']) === 'en' ? 'en' : 'fr';
        $s = $this->service->addSighting($p, $request->request->all(), $request->files->get('photo'), $lang);

        return new JsonResponse($s->toPublicArray() + ['photoPending' => $s->getPhotoStatus() === PebbleSighting::PHOTO_PENDING], 201);
    }

    // --- Back-office

    #[Route('/api/admin/travelers', name: 'api_admin_travelers', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminIndex(): JsonResponse
    {
        $list = $this->pebbles->listed(false);
        $by = $this->sightings->visibleFor($list);

        return new JsonResponse([
            'enabled' => $this->content->isEnabled('travelers'),
            'pendingPhotos' => $this->sightings->countPendingPhotos(),
            'data' => array_map(static fn (TravelPebble $p) => $p->toArray($by[$p->getId()] ?? [], true), $list),
        ]);
    }

    #[Route('/api/admin/travelers', name: 'api_admin_travelers_create', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function create(Request $request): JsonResponse
    {
        $p = new TravelPebble($this->service->newCode());
        $this->service->fill($p, $this->body($request));
        $this->em->persist($p);
        $this->em->flush();

        return new JsonResponse($p->toArray([], true), 201);
    }

    #[Route('/api/admin/travelers/{id}', name: 'api_admin_travelers_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function update(int $id, Request $request): JsonResponse
    {
        $p = $this->pebbles->find($id) ?? throw new NotFoundHttpException('Galet introuvable.');
        $this->service->fill($p, $this->body($request));
        $this->em->flush();

        return new JsonResponse($p->toArray([], true));
    }

    #[Route('/api/admin/travelers/{id}', name: 'api_admin_travelers_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(int $id): Response
    {
        $p = $this->pebbles->find($id) ?? throw new NotFoundHttpException('Galet introuvable.');
        foreach ($this->sightings->findBy(['pebble' => $p]) as $s) {
            $this->service->deleteSighting($s); // supprime aussi les photos
        }
        $this->em->remove($p);
        $this->em->flush();

        return new Response(null, 204);
    }

    // ?pending=1 : seulement les photos à valider
    #[Route('/api/admin/travelers/sightings', name: 'api_admin_traveler_sightings', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminSightings(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => array_map(static fn (PebbleSighting $s) => $s->toAdminArray(), $this->sightings->forAdmin($request->query->getBoolean('pending')))]);
    }

    // { hidden?: bool, photoStatus?: approved | rejected }
    #[Route('/api/admin/travelers/sightings/{id}', name: 'api_admin_traveler_sightings_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[IsGranted('ROLE_ADMIN')]
    public function updateSighting(int $id, Request $request): JsonResponse
    {
        $s = $this->sightings->find($id) ?? throw new NotFoundHttpException('Découverte introuvable.');
        $d = $this->body($request);
        if (\array_key_exists('hidden', $d)) {
            $s->setHidden((bool) $d['hidden']);
        }
        if (\array_key_exists('photoStatus', $d)) {
            if ($s->getPhoto() === null || !\in_array($d['photoStatus'], [PebbleSighting::PHOTO_APPROVED, PebbleSighting::PHOTO_REJECTED], true)) {
                throw new ValidationFailedException(['photoStatus' => 'Statut de photo invalide.']);
            }
            $s->setPhotoStatus($d['photoStatus']);
        }
        $this->em->flush();

        return new JsonResponse($s->toAdminArray());
    }

    #[Route('/api/admin/travelers/sightings/{id}', name: 'api_admin_traveler_sightings_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    public function deleteSighting(int $id): Response
    {
        $this->service->deleteSighting($this->sightings->find($id) ?? throw new NotFoundHttpException('Découverte introuvable.'));

        return new Response(null, 204);
    }

    private function find(string $code): TravelPebble
    {
        $p = $this->pebbles->findOneBy(['code' => strtoupper($code)]);
        if ($p === null || !$p->isPublished() || !$this->content->isEnabled('travelers')) {
            throw new NotFoundHttpException('Galet voyageur introuvable.');
        }

        return $p;
    }
}
