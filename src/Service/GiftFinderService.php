<?php

namespace App\Service;

use App\Entity\Product;
use App\Repository\ProductRepository;

/**
 * Trouveur de cadeau : classe les pièces disponibles selon les réponses du visiteur.
 * Chaque réponse choisie rapporte des points à un produit : +3 si sa catégorie est reliée à la réponse,
 * +2 pour le premier mot-clé trouvé dans son nom, sa description ou sa catégorie (+1 par mot-clé suivant, 2 au plus).
 * Le budget et la personnalisation sont des filtres stricts. Aucun produit ne marque de point : les dernières créations du budget.
 */
final class GiftFinderService
{
    /** Tranches de budget, en centimes : [minimum inclus, maximum exclu] */
    public const BUDGETS = ['u15' => [0, 1500], '15-30' => [1500, 3000], '30-50' => [3000, 5000], '50+' => [5000, null]];

    public function __construct(
        private readonly SiteContent $content,
        private readonly ProductRepository $products,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->content->isEnabled('giftFinder');
    }

    /**
     * @param array<int, int|null> $picks index de la réponse choisie pour chaque question (null = « peu importe »)
     * @return array{products: Product[], fallback: bool}
     */
    public function suggest(array $picks, ?string $budget, bool $personalized, int $limit = 6): array
    {
        $questions = $this->content->get()['giftFinder']['questions'] ?? [];
        $chosen = [];
        foreach ($questions as $i => $q) {
            $a = $picks[$i] ?? null;
            if (\is_int($a) && isset($q['answers'][$a])) {
                $answer = $q['answers'][$a];
                $chosen[] = [
                    'categories' => array_map('strval', $answer['categories'] ?? []),
                    'keywords' => self::keywords($answer['keywords'] ?? ''),
                ];
            }
        }

        $range = self::BUDGETS[$budget ?? ''] ?? null;
        $candidates = array_values(array_filter($this->products->findPublished($this->content->isEnabled('mystery')), static fn (Product $p) => $p->getStock() > 0
            && ($range === null || ($p->getUnitCents() >= $range[0] && ($range[1] === null || $p->getUnitCents() < $range[1])))
            && (!$personalized || $p->hasCustomName())));

        $scored = [];
        foreach ($candidates as $rank => $p) {
            $score = self::score($p, $chosen);
            if ($score > 0) {
                $scored[] = ['p' => $p, 'score' => $score, 'rank' => $rank];
            }
        }
        // Meilleur score d'abord ; à égalité, l'ordre du catalogue (les plus récents d'abord)
        usort($scored, static fn ($a, $b) => [$b['score'], $a['rank']] <=> [$a['score'], $b['rank']]);

        if ($scored === []) {
            return ['products' => \array_slice($candidates, 0, $limit), 'fallback' => true];
        }

        return ['products' => array_map(static fn ($x) => $x['p'], \array_slice($scored, 0, $limit)), 'fallback' => false];
    }

    /** @param list<array{categories: string[], keywords: string[]}> $chosen */
    public static function score(Product $p, array $chosen): int
    {
        $category = $p->getCategory();
        $text = ' '.self::normalize(implode(' ', [$p->getName(), $p->getNameEn() ?? '', $p->getDescription(), $category->getName(), $category->getNameEn() ?? ''])).' ';
        $score = 0;
        foreach ($chosen as $answer) {
            if (\in_array($category->getId(), $answer['categories'], true)) {
                $score += 3;
            }
            $hits = 0;
            foreach ($answer['keywords'] as $kw) {
                // Début de mot : « fleur » trouve aussi « fleurs » et « fleuri »
                if (preg_match('/[^a-z0-9]'.preg_quote($kw, '/').'/', $text)) {
                    ++$hits;
                }
            }
            if ($hits > 0) {
                $score += 2 + min($hits - 1, 2);
            }
        }

        return $score;
    }

    /** « Fleur, Cœur ; été » -> ['fleur', 'coeur', 'ete'] */
    public static function keywords(string $raw): array
    {
        $list = array_filter(array_map(static fn ($k) => self::normalize(trim($k)), preg_split('/[,;\n]+/', $raw) ?: []), static fn ($k) => mb_strlen($k) >= 2);

        return array_values(array_unique($list));
    }

    /** Minuscules sans accents, pour comparer les mots-clés aux fiches produits */
    public static function normalize(string $s): string
    {
        return strtr(mb_strtolower($s), [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
            'ÿ' => 'y', 'ñ' => 'n', 'œ' => 'oe', 'æ' => 'ae', '’' => "'",
        ]);
    }
}
