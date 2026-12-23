<?php

namespace App\Service;

use App\Entity\Product;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Couleurs dominantes d'un galet, lues sur sa photo principale (pour le filtre « par couleur » de la boutique).
 * On regarde le centre de la photo (le galet, pas le fond), en petit : chaque teinte qui couvre une part suffisante
 * des pixels colorés devient une étiquette. Les fonds de photo (sable, bois, mur clair) sont en grande partie ignorés.
 */
final class ProductColors
{
    /** Étiquettes possibles, dans l'ordre d'affichage des pastilles */
    public const COLORS = ['rouge', 'orange', 'jaune', 'vert', 'turquoise', 'bleu', 'violet', 'rose', 'noir', 'blanc'];

    public function __construct(#[Autowire('%kernel.project_dir%/public')] private readonly string $publicDir)
    {
    }

    /** Recalcule les couleurs du produit (aucune si la photo n'est pas sur ce serveur ou illisible) */
    public function refresh(Product $product): void
    {
        $src = (string) ($product->getImages()[0]['src'] ?? '');
        $product->setColors($src === '' ? [] : $this->fromFile($this->path($src)));
    }

    /** @return list<string> */
    public function fromFile(?string $path): array
    {
        if ($path === null || !is_file($path) || !\function_exists('imagecreatefromstring')) {
            return [];
        }
        $img = @imagecreatefromstring((string) file_get_contents($path));
        if ($img === false) {
            return [];
        }
        // Centre de la photo (70 %), réduit à 48 × 48 : rapide, et le fond compte peu
        $w = imagesx($img);
        $h = imagesy($img);
        $small = imagecreatetruecolor(48, 48);
        imagecopyresampled($small, $img, 0, 0, (int) ($w * .15), (int) ($h * .15), 48, 48, (int) ($w * .7), (int) ($h * .7));
        imagedestroy($img);

        $counts = array_fill_keys(self::COLORS, 0);
        $total = 48 * 48;
        for ($y = 0; $y < 48; ++$y) {
            for ($x = 0; $x < 48; ++$x) {
                $rgb = imagecolorat($small, $x, $y);
                $name = self::name(($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF);
                if ($name !== null) {
                    ++$counts[$name];
                }
            }
        }
        imagedestroy($small);

        return self::pick($counts, $total);
    }

    /**
     * Teintes retenues : les plus présentes, au plus 3. Une teinte vive compte à partir de 7 % de l'image, le noir et le blanc
     * (souvent le fond ou la pierre) seulement au-delà de 35 %.
     *
     * @param array<string, int> $counts
     *
     * @return list<string>
     */
    public static function pick(array $counts, int $total): array
    {
        arsort($counts);
        $out = [];
        foreach ($counts as $name => $n) {
            $share = $n / max(1, $total);
            if ($share >= (\in_array($name, ['noir', 'blanc'], true) ? .35 : .07)) {
                $out[] = $name;
            }
        }

        return \array_slice($out, 0, 3);
    }

    /** Nom de couleur d'un pixel, ou null pour les teintes neutres sans intérêt (gris, beige, brun pâle) */
    public static function name(int $r, int $g, int $b): ?string
    {
        $max = max($r, $g, $b) / 255;
        $min = min($r, $g, $b) / 255;
        $v = $max;
        $s = $max == 0 ? 0 : ($max - $min) / $max;
        if ($v < .28) {
            return 'noir';
        }
        if ($s < .3) {
            return ($s < .12 && $v > .85) ? 'blanc' : null; // gris, beige, sable : fond de photo le plus souvent
        }
        if ($s < .35 && $v < .55) {
            return null; // brun, gris coloré : fond ou ombre
        }
        $d = ($max - $min) ?: 1e-9;
        $rf = $r / 255;
        $gf = $g / 255;
        $bf = $b / 255;
        $hue = match (true) {
            $max === $rf => 60 * fmod((($gf - $bf) / $d), 6),
            $max === $gf => 60 * ((($bf - $rf) / $d) + 2),
            default => 60 * ((($rf - $gf) / $d) + 4),
        };
        if ($hue < 0) {
            $hue += 360;
        }

        return match (true) {
            $hue < 12 || $hue >= 345 => ($s < .5 && $v > .7) ? 'rose' : 'rouge',
            $hue < 40 => 'orange',
            $hue < 68 => 'jaune',
            $hue < 160 => 'vert',
            $hue < 195 => 'turquoise',
            $hue < 255 => 'bleu',
            $hue < 290 => 'violet',
            default => 'rose',
        };
    }

    /** Chemin du fichier pour une photo envoyée sur ce serveur (/uploads/…), null pour une adresse externe */
    private function path(string $src): ?string
    {
        $path = parse_url($src, PHP_URL_PATH);
        if (!\is_string($path) || !str_starts_with($path, '/uploads/') || str_contains($path, '..')) {
            return null;
        }

        return $this->publicDir.$path;
    }
}
