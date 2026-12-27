<?php

namespace App\Service;

use App\Entity\Setting;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Mises en scène (back-office) : décors photographiés par l'atelier (étagère, rebord de fenêtre, jardin…) sur lesquels un
 * galet détouré est posé automatiquement. Chaque décor indique où poser le galet (x, y = point de contact, en % de la
 * photo), la largeur d'un galet de 8 cm (en % de la largeur de la photo, l'échelle suit ensuite la largeur du produit) et
 * le côté d'où vient la lumière (ombre). Réglage « staging_scenes » ; jamais visible du public.
 */
final class StagingSceneService
{
    private const KEY = 'staging_scenes';
    private const MAX = 12;
    public const LIGHTS = ['left', 'top', 'right'];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return list<array{id: string, name: string, src: string, x: float, y: float, size: float, light: string, active: bool}> */
    public function all(): array
    {
        $setting = $this->em->find(Setting::class, self::KEY);

        return array_values($setting?->getValue()['items'] ?? []);
    }

    /** Remplace toute la liste (ordre conservé) */
    public function save(mixed $items): array
    {
        if (!\is_array($items) || !array_is_list($items)) {
            throw new ValidationFailedException(['items' => 'Liste de décors attendue.']);
        }
        if (\count($items) > self::MAX) {
            throw new ValidationFailedException(['items' => self::MAX.' décors au maximum.']);
        }
        $out = [];
        $err = [];
        foreach ($items as $i => $s) {
            $s = \is_array($s) ? $s : [];
            $name = trim((string) ($s['name'] ?? ''));
            $src = (string) ($s['src'] ?? '');
            $id = preg_match('/^[a-z0-9-]{4,40}$/', (string) ($s['id'] ?? '')) ? (string) $s['id'] : bin2hex(random_bytes(6));
            if ($name === '' || mb_strlen($name) > 60) {
                $err["items[$i].name"] = 'Nom obligatoire (60 caractères au plus).';
            }
            if (!preg_match('#^(https?://[^/\s]+)?/uploads/[A-Za-z0-9_\-/]+\.(?:jpe?g|png|webp)$#', $src)) {
                $err["items[$i].src"] = 'Photo du décor manquante.';
            }
            $num = static fn ($v, float $min, float $max, float $def) => is_numeric($v) ? max($min, min($max, round((float) $v, 2))) : $def;
            $out[] = [
                'id' => $id, 'name' => $name, 'src' => $src,
                'x' => $num($s['x'] ?? null, 0, 100, 50), 'y' => $num($s['y'] ?? null, 0, 100, 70),
                'size' => $num($s['size'] ?? null, 3, 80, 22),
                'light' => \in_array($s['light'] ?? null, self::LIGHTS, true) ? $s['light'] : 'left',
                'active' => (bool) ($s['active'] ?? true),
            ];
        }
        if ($err !== []) {
            throw new ValidationFailedException($err);
        }
        $setting = $this->em->find(Setting::class, self::KEY) ?? new Setting(self::KEY);
        $setting->setValue(['items' => $out]);
        $this->em->persist($setting);
        $this->em->flush();

        return $this->all();
    }
}
