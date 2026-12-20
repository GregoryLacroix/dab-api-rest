<?php

namespace App\Controller;

use App\Entity\MonthlyPebble;
use App\Repository\MonthlyPebbleRepository;
use App\Repository\ProductRepository;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Galet du mois : la pièce du mois en cours (accueil, fiche produit) et la programmation des mois dans le back-office
final class MonthlyPebbleController extends ApiController
{
    public function __construct(
        private readonly MonthlyPebbleRepository $pebbles,
        private readonly ProductRepository $products,
        private readonly SiteContent $content,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** Mois en cours (heure de Paris) : { enabled, data: galet du mois | null } ; rien si la pièce n'est pas publiée */
    #[Route('/api/pebble-of-the-month', name: 'api_pebble_of_month', methods: ['GET'])]
    public function current(): JsonResponse
    {
        if (!$this->content->isEnabled('monthlyPebble')) {
            return new JsonResponse(['enabled' => false, 'data' => null], 200, ['Cache-Control' => 'no-cache']);
        }
        $p = $this->pebbles->forMonth(self::thisMonth());

        return new JsonResponse(['enabled' => true, 'data' => $p !== null && $p->getProduct()->isPublished() ? $p->toArray() : null], 200, ['Cache-Control' => 'no-cache']);
    }

    #[Route('/api/admin/pebble-of-the-month', name: 'api_admin_pebble_of_month', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function list(): JsonResponse
    {
        return new JsonResponse([
            'enabled' => $this->content->isEnabled('monthlyPebble'),
            'currentMonth' => self::thisMonth(),
            'data' => array_map(static fn (MonthlyPebble $p) => $p->toArray(), $this->pebbles->allByMonth()),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** { month: "2027-01", productId, title, titleEn, story, storyEn } */
    #[Route('/api/admin/pebble-of-the-month', name: 'api_admin_pebble_of_month_create', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function create(Request $request): JsonResponse
    {
        $d = $this->validate($this->body($request), null);
        $p = new MonthlyPebble($d[0], $d[1]);
        $p->edit(...$d);
        $this->em->persist($p);
        $this->em->flush();

        return new JsonResponse($p->toArray(), 201);
    }

    #[Route('/api/admin/pebble-of-the-month/{id}', name: 'api_admin_pebble_of_month_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function update(int $id, Request $request): JsonResponse
    {
        $p = $this->pebbles->find($id) ?? throw new NotFoundHttpException('Galet du mois introuvable.');
        $p->edit(...$this->validate($this->body($request), $p));
        $this->em->flush();

        return new JsonResponse($p->toArray());
    }

    #[Route('/api/admin/pebble-of-the-month/{id}', name: 'api_admin_pebble_of_month_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(int $id): JsonResponse
    {
        $p = $this->pebbles->find($id) ?? throw new NotFoundHttpException('Galet du mois introuvable.');
        $this->em->remove($p);
        $this->em->flush();

        return new JsonResponse(null, 204);
    }

    public static function thisMonth(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('Y-m');
    }

    /** @return array{0: string, 1: \App\Entity\Product, 2: ?string, 3: ?string, 4: ?string, 5: ?string} */
    private function validate(array $d, ?MonthlyPebble $current): array
    {
        $txt = static fn (string $k) => \is_string($d[$k] ?? null) && trim($d[$k]) !== '' ? trim($d[$k]) : null;
        $month = \is_string($d['month'] ?? null) ? trim($d['month']) : '';
        $product = isset($d['productId']) && is_numeric($d['productId']) ? $this->products->find((int) $d['productId']) : null;
        $errors = [];
        if (!preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $month)) {
            $errors['month'] = 'Choisissez un mois.';
        } elseif (($other = $this->pebbles->forMonth($month)) !== null && $other !== $current) {
            $errors['month'] = 'Ce mois a déjà son galet : modifiez-le plutôt.';
        }
        if ($product === null) {
            $errors['productId'] = 'Choisissez le galet mis en avant.';
        }
        foreach (['title' => 120, 'titleEn' => 120, 'story' => 2000, 'storyEn' => 2000] as $k => $max) {
            if (mb_strlen((string) $txt($k)) > $max) {
                $errors[$k] = $max.' caractères au maximum.';
            }
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        return [$month, $product, $txt('title'), $txt('titleEn'), $txt('story'), $txt('storyEn')];
    }
}
