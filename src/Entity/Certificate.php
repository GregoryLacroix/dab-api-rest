<?php

namespace App\Entity;

use App\Repository\CertificateRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Certificat d'authenticité d'une pièce vendue : créé au paiement de la commande (une pièce = un certificat),
 * consultable en ligne par son code (/certificat/{code}, lien du QR code de la carte glissée dans le colis).
 * Les informations sont figées à la création (nom, photo) ; l'histoire et la technique se modifient dans le back-office.
 */
#[ORM\Entity(repositoryClass: CertificateRepository::class)]
#[ORM\Table(name: 'certificate')]
#[ORM\Index(columns: ['order_ref'], name: 'idx_certificate_order')]
class Certificate
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // Code de vérification (8 caractères sans ambiguïté), dans l'adresse et le QR code
    #[ORM\Column(length: 12, unique: true)]
    private string $code = '';

    // Numéro d'ordre lisible : « N° 2026-0042 »
    #[ORM\Column(length: 20, unique: true)]
    private string $number = '';

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $orderRef = null;

    #[ORM\Column(nullable: true)]
    private ?int $productId = null;

    #[ORM\Column]
    private int $itemIndex = 0;

    #[ORM\Column(length: 160)]
    private string $pieceName = '';

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $image = null;

    // Personnalisation peinte (prénom, couleur), si la pièce était personnalisée
    #[ORM\Column(length: 200, nullable: true)]
    private ?string $custom = null;

    // « Marie D. » : le propriétaire, prénom et initiale seulement (page publique)
    #[ORM\Column(length: 60)]
    private string $ownerName = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $technique = null;

    // Inspiration, anecdote de création (facultatif, rédigé dans le back-office)
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $story = null;

    // Commande remboursée, erreur… : la page indique que le certificat n'est plus valable
    #[ORM\Column]
    private bool $revoked = false;

    #[ORM\Column]
    private \DateTimeImmutable $issuedAt;

    public function __construct(string $code, string $number, Order $order, int $itemIndex, string $pieceName, ?int $productId, ?string $image, ?string $custom, string $ownerName, ?string $technique)
    {
        $this->code = $code;
        $this->number = $number;
        $this->orderRef = $order->getReference();
        $this->itemIndex = $itemIndex;
        $this->pieceName = $pieceName;
        $this->productId = $productId;
        $this->image = $image;
        $this->custom = $custom;
        $this->ownerName = $ownerName;
        $this->technique = $technique;
        $this->issuedAt = $order->getPaidAt() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getCode(): string { return $this->code; }
    public function getNumber(): string { return $this->number; }
    public function getOrderRef(): ?string { return $this->orderRef; }
    public function getItemIndex(): int { return $this->itemIndex; }
    public function getPieceName(): string { return $this->pieceName; }
    public function isRevoked(): bool { return $this->revoked; }

    public function edit(?string $technique, ?string $story, string $ownerName, bool $revoked): static
    {
        $this->technique = $technique;
        $this->story = $story;
        $this->ownerName = $ownerName;
        $this->revoked = $revoked;

        return $this;
    }

    public function toPublicArray(): array
    {
        return [
            'code' => $this->code,
            'number' => $this->number,
            'piece' => $this->pieceName,
            'productId' => $this->productId,
            'image' => $this->image,
            'custom' => $this->custom,
            'owner' => $this->ownerName,
            'technique' => $this->technique,
            'story' => $this->story,
            'issuedAt' => $this->issuedAt->format(\DATE_ATOM),
            'revoked' => $this->revoked,
        ];
    }

    public function toAdminArray(): array
    {
        return ['id' => $this->id, 'order' => $this->orderRef] + $this->toPublicArray();
    }
}
