<?php

namespace App\Entity;

use App\Repository\FavoriteRepository;
use Doctrine\ORM\Mapping as ORM;

// Favori : un produit mis de côté par une personne connectée. Pas de clé étrangère (voir docs/*.sql) :
// si le produit est supprimé, la ligne est simplement ignorée ; elle est supprimée avec le compte.
#[ORM\Entity(repositoryClass: FavoriteRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_favorite', columns: ['user_id', 'product_id'])]
class Favorite
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private int $userId;

    #[ORM\Column]
    private int $productId;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(int $userId, int $productId)
    {
        $this->userId = $userId;
        $this->productId = $productId;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getProductId(): int { return $this->productId; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
