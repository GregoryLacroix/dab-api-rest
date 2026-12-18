<?php

namespace App\Tests\Unit;

use App\Entity\Category;
use App\Entity\Product;
use App\Service\GiftFinderService;
use PHPUnit\Framework\TestCase;

// Trouveur de cadeau : mots-clés, normalisation et calcul des points (sans base de données)
final class GiftFinderServiceTest extends TestCase
{
    private function product(string $name, string $description, string $categoryId = 'galets', string $categoryName = 'Galets'): Product
    {
        $category = (new Category())->setId($categoryId)->setName($categoryName);

        return (new Product())->setName($name)->setDescription($description)->setCategory($category);
    }

    public function testKeywordsAreNormalizedAndDeduplicated(): void
    {
        self::assertSame(['fleur', 'coeur', 'ete'], GiftFinderService::keywords('Fleur, Cœur ; été, fleur, a'));
        self::assertSame([], GiftFinderService::keywords(''));
    }

    public function testKeywordMatchesStartOfWords(): void
    {
        $p = $this->product('Galet aux fleurs', 'Un bouquet coloré pour maman.');
        self::assertSame(2, GiftFinderService::score($p, [['categories' => [], 'keywords' => ['fleur']]]));
        self::assertSame(3, GiftFinderService::score($p, [['categories' => [], 'keywords' => ['fleur', 'maman']]]));
        // « eur » n'est pas un début de mot : aucun point
        self::assertSame(0, GiftFinderService::score($p, [['categories' => [], 'keywords' => ['eur']]]));
    }

    public function testCategoryAndSeveralAnswersAddUp(): void
    {
        $p = $this->product('Renard roux', 'Animal de la forêt', 'animaux', 'Animaux');
        $score = GiftFinderService::score($p, [
            ['categories' => ['animaux'], 'keywords' => []],       // catégorie : +3
            ['categories' => [], 'keywords' => ['renard', 'foret']], // 2 mots-clés : +3
            ['categories' => ['noel'], 'keywords' => ['sapin']],    // rien
        ]);
        self::assertSame(6, $score);
    }

    public function testKeywordBonusIsCapped(): void
    {
        $p = $this->product('Chat chien hibou renard oiseau', '');
        self::assertSame(4, GiftFinderService::score($p, [['categories' => [], 'keywords' => ['chat', 'chien', 'hibou', 'renard', 'oiseau']]]));
    }
}
