<?php

namespace App\Entity;

use App\Repository\CustomerPhotoRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * « Vos galets chez vous » : photo envoyée par un client (acheteur vérifié) de son galet dans son nouveau foyer.
 * Visible sur le site seulement après validation dans le back-office, et si la rubrique est activée (Contenu du site).
 */
#[ORM\Entity(repositoryClass: CustomerPhotoRepository::class)]
#[ORM\Table(name: 'customer_photo')]
#[ORM\Index(columns: ['status', 'created_at'], name: 'idx_customer_photo_status')]
class CustomerPhoto
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    // Produit photographié (facultatif) : la photo apparaît aussi sur sa fiche
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Product $product = null;

    // Nom affiché : prénom et initiale (« Marie D. »)
    #[ORM\Column(length: 60)]
    private string $displayName = '';

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $caption = null;

    #[ORM\Column(length: 500)]
    private string $image = '';

    // Nom du fichier dans public/uploads/customer-photos (supprimé avec la photo)
    #[ORM\Column(length: 120)]
    private string $file = '';

    #[ORM\Column(length: 10)]
    private string $status = self::PENDING;

    // Langue du client à l'envoi : celle de l'e-mail « votre photo est en ligne »
    #[ORM\Column(length: 2, options: ['default' => 'fr'])]
    private string $lang = 'fr';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $moderatedAt = null;

    // Réponse de l'artiste, affichée sous la photo dans la galerie
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $reply = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $repliedAt = null;

    public function __construct(User $user, ?Product $product, string $displayName, ?string $caption, string $image, string $file, string $lang = 'fr')
    {
        $this->lang = $lang === 'en' ? 'en' : 'fr';
        $this->user = $user;
        $this->product = $product;
        $this->displayName = $displayName;
        $this->caption = $caption;
        $this->image = $image;
        $this->file = $file;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): ?User { return $this->user; }
    public function getProduct(): ?Product { return $this->product; }
    public function getDisplayName(): string { return $this->displayName; }
    public function getCaption(): ?string { return $this->caption; }
    public function getImage(): string { return $this->image; }
    public function getFile(): string { return $this->file; }
    public function getStatus(): string { return $this->status; }
    public function getLang(): string { return $this->lang; }
    /** Déjà modérée une fois ? (le remerciement n'est envoyé qu'à la première mise en ligne) */
    public function getModeratedAtForMail(): ?\DateTimeImmutable { return $this->moderatedAt; }

    public function getReply(): ?string { return $this->reply; }
    public function getRepliedAt(): ?\DateTimeImmutable { return $this->repliedAt; }

    /** Réponse (null pour l'effacer) ; la date est celle de la première réponse, pour ne prévenir le client qu'une fois */
    public function setReply(?string $reply): static
    {
        $this->reply = $reply;
        if ($reply !== null && $this->repliedAt === null) {
            $this->repliedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }

        return $this;
    }

    public function moderate(string $status): static
    {
        $this->status = $status;
        $this->moderatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $this;
    }

    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'image' => $this->image,
            'name' => $this->displayName,
            'caption' => $this->caption,
            'reply' => $this->reply,
            'product' => $this->product === null ? null : ['id' => $this->product->getId(), 'name' => $this->product->getName()],
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
        ];
    }

    public function toArray(): array
    {
        return $this->toPublicArray() + [
            'status' => $this->status,
            'email' => $this->user?->getEmail(),
            'moderatedAt' => $this->moderatedAt?->format(\DATE_ATOM),
        ];
    }
}
