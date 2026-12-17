<?php

namespace App\Controller;

use App\Entity\BlogPost;
use App\Repository\BlogPostRepository;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\AsciiSlugger;

// Blog de l'atelier : articles publics (si le blog est activé dans le back-office) et gestion des articles
final class BlogController extends ApiController
{
    public function __construct(
        private readonly BlogPostRepository $posts,
        private readonly EntityManagerInterface $em,
        private readonly SiteContent $content,
    ) {
    }

    // Public : ?page=1&perPage=12 -> { enabled, data: [résumés], meta } ; blog désactivé -> liste vide
    #[Route('/api/blog', name: 'api_blog', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        if (!$this->content->isEnabled('blog')) {
            return new JsonResponse(['enabled' => false, 'data' => [], 'meta' => ['page' => 1, 'perPage' => 12, 'total' => 0, 'pageCount' => 1]]);
        }
        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = min(100, max(1, (int) $request->query->get('perPage', 12)));
        $paginator = new Paginator($this->posts->visible()->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage), false);
        $total = \count($paginator);

        return new JsonResponse([
            'enabled' => true,
            'data' => array_map(static fn (BlogPost $p) => $p->toSummary(), iterator_to_array($paginator, false)),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'pageCount' => max(1, (int) ceil($total / $perPage))],
        ], 200, ['Cache-Control' => 'no-cache']); // toujours à jour : un article publié ou une date ajoutée apparaît tout de suite
    }

    // Public : un article visible, avec les deux suivants à lire
    #[Route('/api/blog/{slug}', name: 'api_blog_show', requirements: ['slug' => '[a-z0-9-]{1,120}'], methods: ['GET'])]
    public function show(string $slug): JsonResponse
    {
        $post = $this->posts->findOneBy(['slug' => $slug]);
        if ($post === null || !$post->isVisible() || !$this->content->isEnabled('blog')) {
            throw new NotFoundHttpException('Article introuvable.');
        }
        $others = array_values(array_filter($this->posts->visible()->setMaxResults(3)->getQuery()->getResult(), static fn (BlogPost $p) => $p->getId() !== $post->getId()));

        return new JsonResponse($post->toArray() + ['more' => array_map(static fn (BlogPost $p) => $p->toSummary(), \array_slice($others, 0, 2))],
            200, ['Cache-Control' => 'no-cache']); // toujours à jour : un article publié ou une date ajoutée apparaît tout de suite
    }

    // --- Back-office

    #[Route('/api/admin/blog', name: 'api_admin_blog', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminIndex(): JsonResponse
    {
        return new JsonResponse(['enabled' => $this->content->isEnabled('blog'), 'data' => array_map(static fn (BlogPost $p) => $p->toSummary() + ['visible' => $p->isVisible()], $this->posts->forAdmin())]);
    }

    #[Route('/api/admin/blog/{id}', name: 'api_admin_blog_get', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminGet(int $id): JsonResponse
    {
        return new JsonResponse($this->find($id)->toArray());
    }

    #[Route('/api/admin/blog', name: 'api_admin_blog_create', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function create(Request $request): JsonResponse
    {
        $post = new BlogPost();
        $this->fill($post, $this->body($request));
        $this->em->persist($post);
        $this->em->flush();

        return new JsonResponse($post->toArray(), 201);
    }

    #[Route('/api/admin/blog/{id}', name: 'api_admin_blog_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function update(int $id, Request $request): JsonResponse
    {
        $post = $this->find($id);
        $this->fill($post, $this->body($request));
        $this->em->flush();

        return new JsonResponse($post->toArray());
    }

    #[Route('/api/admin/blog/{id}', name: 'api_admin_blog_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(int $id): Response
    {
        $this->em->remove($this->find($id));
        $this->em->flush();

        return new Response(null, 204);
    }

    private function find(int $id): BlogPost
    {
        return $this->posts->find($id) ?? throw new NotFoundHttpException('Article introuvable.');
    }

    private function fill(BlogPost $post, array $d): void
    {
        $text = static fn (string $key) => trim(\is_string($d[$key] ?? null) ? str_replace("\r\n", "\n", $d[$key]) : '');
        $errors = [];
        foreach (['title' => [160, true], 'titleEn' => [160, false], 'excerpt' => [300, false], 'excerptEn' => [300, false], 'body' => [50000, true], 'bodyEn' => [50000, false]] as $key => [$max, $required]) {
            $v = $text($key);
            if ($required && $v === '') {
                $errors[$key] = $key === 'title' ? 'Titre obligatoire.' : 'Le texte de l’article est vide.';
            } elseif (mb_strlen($v) > $max) {
                $errors[$key] = $max.' caractères au maximum.';
            }
        }
        $cover = $text('cover');
        if ($cover !== '' && (mb_strlen($cover) > 500 || !preg_match('~^https?://\S+$~', $cover))) {
            $errors['cover'] = 'Adresse d’image invalide.';
        }
        // Adresse de l'article : choisie, sinon tirée du titre ; unique
        $slug = strtolower((string) (new AsciiSlugger('fr'))->slug($text('slug') !== '' ? $text('slug') : $text('title')));
        $slug = trim(mb_substr($slug, 0, 100), '-');
        if ($slug === '' && !isset($errors['title'])) {
            $errors['slug'] = 'Adresse invalide : lettres, chiffres et tirets.';
        }
        $publishedAt = null;
        if (($d['publishedAt'] ?? '') !== '' && $d['publishedAt'] !== null) {
            try {
                $publishedAt = (new \DateTimeImmutable((string) $d['publishedAt'], new \DateTimeZone('Europe/Paris')))->setTimezone(new \DateTimeZone('UTC'));
            } catch (\Exception) {
                $errors['publishedAt'] = 'Date invalide.';
            }
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        $base = $slug;
        for ($n = 2; ($other = $this->posts->findOneBy(['slug' => $slug])) !== null && $other !== $post; ++$n) {
            $slug = $base.'-'.$n;
        }
        $orNull = static fn (string $v) => $v === '' ? null : $v;
        $post->setSlug($slug)->fill($text('title'), $orNull($text('titleEn')), $orNull($text('excerpt')), $orNull($text('excerptEn')), $text('body'),
            $orNull($text('bodyEn')), $orNull($cover), ($d['published'] ?? false) === true, $publishedAt);
    }
}
