<?php

namespace App\Entity;

use App\Repository\BlogPostRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Article du blog de l'atelier. Texte au format « Markdown simple » (titres ##, **gras**, *italique*, listes -, liens, images),
 * mis en forme par le site. Visible si publié, à partir de sa date de publication, et si le blog est activé (Contenu du site).
 */
#[ORM\Entity(repositoryClass: BlogPostRepository::class)]
#[ORM\Table(name: 'blog_post')]
#[ORM\Index(columns: ['published_at'], name: 'idx_blog_post_published')]
class BlogPost
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // Adresse de l'article : /blog/{slug}
    #[ORM\Column(length: 120, unique: true)]
    private string $slug = '';

    #[ORM\Column(length: 160)]
    private string $title = '';

    #[ORM\Column(length: 160, nullable: true)]
    private ?string $titleEn = null;

    // Résumé : liste des articles, description pour Google et les réseaux sociaux
    #[ORM\Column(length: 300, nullable: true)]
    private ?string $excerpt = null;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $excerptEn = null;

    #[ORM\Column(type: Types::TEXT)]
    private string $body = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $bodyEn = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $cover = null;

    #[ORM\Column]
    private bool $published = false;

    // Date affichée et ordre de la liste ; un article publié avec une date future n'apparaît qu'à cette date
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getSlug(): string { return $this->slug; }
    public function setSlug(string $slug): static { $this->slug = $slug; return $this; }
    public function getTitle(): string { return $this->title; }
    public function isPublished(): bool { return $this->published; }
    public function getPublishedAt(): ?\DateTimeImmutable { return $this->publishedAt; }

    public function fill(string $title, ?string $titleEn, ?string $excerpt, ?string $excerptEn, string $body, ?string $bodyEn, ?string $cover,
        bool $published, ?\DateTimeImmutable $publishedAt): static
    {
        $this->title = $title;
        $this->titleEn = $titleEn;
        $this->excerpt = $excerpt;
        $this->excerptEn = $excerptEn;
        $this->body = $body;
        $this->bodyEn = $bodyEn;
        $this->cover = $cover;
        $this->published = $published;
        // Première publication sans date choisie : maintenant
        $this->publishedAt = $publishedAt ?? ($published ? ($this->publishedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) : $this->publishedAt);
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $this;
    }

    /** Visible sur le site (publié, date atteinte) ? */
    public function isVisible(?\DateTimeImmutable $now = null): bool
    {
        return $this->published && $this->publishedAt !== null && $this->publishedAt <= ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    /** Liste des articles : sans le texte complet. */
    public function toSummary(): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'titleEn' => $this->titleEn,
            'excerpt' => $this->excerpt,
            'excerptEn' => $this->excerptEn,
            'cover' => $this->cover,
            'published' => $this->published,
            'publishedAt' => $this->publishedAt?->format(\DATE_ATOM),
            'updatedAt' => $this->updatedAt->format(\DATE_ATOM),
            'readingMinutes' => max(1, (int) round(\count(preg_split('/\s+/u', trim($this->body), -1, \PREG_SPLIT_NO_EMPTY) ?: []) / 200)),
        ];
    }

    public function toArray(): array
    {
        return $this->toSummary() + ['body' => $this->body, 'bodyEn' => $this->bodyEn];
    }
}
