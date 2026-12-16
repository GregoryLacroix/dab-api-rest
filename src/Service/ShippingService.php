<?php

namespace App\Service;

use App\Entity\Money;
use App\Entity\Setting;
use Doctrine\ORM\EntityManagerInterface;

// Frais de port réels : tarifs par zone (liste de pays) et par tranche de poids, réglables dans le back-office (Setting « shipping »).
// Tant que « enabled » est faux, rien ne change : pas de frais calculés par le site (ancien comportement, tarif Stripe éventuel).
// Modes de livraison au choix du client : Colissimo à domicile (tarifs « zones »), point relais Mondial Relay et lettre suivie
// La Poste (chacun avec ses propres zones). Chaque mode s'active séparément dans le back-office.
final class ShippingService
{
    private const KEY = 'shipping';

    public const METHODS = ['colissimo', 'relay', 'letter'];
    // Transporteur proposé par défaut dans la fenêtre « Expédier » du back-office (lien de suivi : TrackingLinks)
    public const CARRIER = ['colissimo' => 'Colissimo', 'relay' => 'Mondial Relay', 'letter' => 'Lettre suivie'];
    // Code « enseigne » de test public de Mondial Relay : la carte des points relais fonctionne, à remplacer par le vôtre
    public const RELAY_TEST_BRAND = 'BDTEST  ';

    public const METHOD_DEFAULTS = [
        'colissimo' => [
            'enabled' => true, 'label' => 'Colissimo à domicile', 'labelEn' => 'Home delivery (Colissimo)',
            'delay' => '2 à 3 jours ouvrés après l’expédition', 'delayEn' => '2–3 working days after dispatch',
        ],
        'relay' => [
            'enabled' => false, 'label' => 'Point relais Mondial Relay', 'labelEn' => 'Mondial Relay pick-up point',
            'delay' => '3 à 5 jours ouvrés après l’expédition', 'delayEn' => '3–5 working days after dispatch',
            'brand' => self::RELAY_TEST_BRAND,
            'zones' => [['name' => 'France', 'countries' => ['FR'], 'freeFrom' => null, 'brackets' => [
                ['upToG' => 500, 'price' => 4.50], ['upToG' => 1000, 'price' => 5.50], ['upToG' => 2000, 'price' => 6.90], ['upToG' => 5000, 'price' => 9.90],
            ]]],
        ],
        'letter' => [
            'enabled' => false, 'label' => 'Lettre suivie La Poste', 'labelEn' => 'Tracked letter (La Poste)',
            'delay' => '2 à 4 jours ouvrés, dans la boîte aux lettres', 'delayEn' => '2–4 working days, in the letterbox',
            'zones' => [['name' => 'France', 'countries' => ['FR'], 'freeFrom' => null, 'brackets' => [
                ['upToG' => 100, 'price' => 2.90], ['upToG' => 250, 'price' => 4.90],
            ]]],
        ],
    ];

    public const DEFAULTS = [
        'enabled' => false,
        'defaultItemWeightG' => 150,   // poids retenu pour un produit dont le poids n'est pas renseigné
        'packagingG' => 50,            // emballage ajouté au poids du colis
        'zones' => [
            ['name' => 'France', 'countries' => ['FR'], 'freeFrom' => null, 'brackets' => [
                ['upToG' => 250, 'price' => 4.95], ['upToG' => 500, 'price' => 6.50], ['upToG' => 1000, 'price' => 8.00],
                ['upToG' => 2000, 'price' => 9.50], ['upToG' => 5000, 'price' => 14.00],
            ]],
            ['name' => 'Europe', 'countries' => ['BE', 'LU', 'DE', 'NL', 'IT', 'ES', 'PT', 'AT', 'IE'], 'freeFrom' => null, 'brackets' => [
                ['upToG' => 250, 'price' => 8.00], ['upToG' => 500, 'price' => 10.00], ['upToG' => 1000, 'price' => 13.00],
                ['upToG' => 2000, 'price' => 17.00], ['upToG' => 5000, 'price' => 25.00],
            ]],
        ],
    ];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** Réglages enregistrés (complétés par les valeurs par défaut). */
    public function get(): array
    {
        $saved = $this->em->find(Setting::class, self::KEY)?->getValue() ?? [];

        $s = array_replace(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        $methods = \is_array($saved['methods'] ?? null) ? $saved['methods'] : [];
        $s['methods'] = [];
        foreach (self::METHOD_DEFAULTS as $id => $defaults) {
            $s['methods'][$id] = array_replace($defaults, array_intersect_key(\is_array($methods[$id] ?? null) ? $methods[$id] : [], $defaults));
        }

        return $s;
    }

    /** Zones (pays et tarifs) d'un mode : Colissimo utilise les zones générales, les autres modes les leurs. */
    public function zonesOf(string $method, ?array $settings = null): array
    {
        $s = $settings ?? $this->get();

        return $method === 'colissimo' ? $s['zones'] : ($s['methods'][$method]['zones'] ?? []);
    }

    /** Modes proposés au client (activés et avec au moins une zone). @return string[] */
    public function activeMethods(?array $settings = null): array
    {
        $s = $settings ?? $this->get();

        return array_values(array_filter(self::METHODS, fn (string $m) => $s['methods'][$m]['enabled'] && $this->zonesOf($m, $s) !== []));
    }

    /** Pays livrables (codes ISO), toutes zones confondues. */
    public function countries(?array $settings = null): array
    {
        $s = $settings ?? $this->get();

        $zones = [];
        foreach ($this->activeMethods($s) as $m) {
            $zones = array_merge($zones, $this->zonesOf($m, $s));
        }

        return array_values(array_unique(array_merge([], ...array_map(static fn (array $z) => $z['countries'], $zones))));
    }

    /** Vue publique : pays livrables et seuil de livraison offerte de chaque zone. */
    public function publicInfo(): array
    {
        $s = $this->get();

        $zones = static fn (array $list) => array_map(static fn (array $z) => ['name' => $z['name'], 'countries' => $z['countries'], 'freeFrom' => $z['freeFrom']], $list);

        return [
            'enabled' => $s['enabled'],
            'countries' => $this->countries($s),
            'zones' => $zones($s['zones']),
            'methods' => array_map(fn (string $m) => [
                'id' => $m,
                'label' => $s['methods'][$m]['label'], 'labelEn' => $s['methods'][$m]['labelEn'],
                'delay' => $s['methods'][$m]['delay'], 'delayEn' => $s['methods'][$m]['delayEn'],
                'zones' => $zones($this->zonesOf($m, $s)),
            ], $this->activeMethods($s)),
            'relayBrand' => $s['methods']['relay']['brand'],
        ];
    }

    /**
     * Poids d'un colis en grammes.
     *
     * @param array<int, int> $qtyById
     * @param array<int, \App\Entity\Product> $products
     */
    public function weightOf(array $qtyById, array $products): int
    {
        $s = $this->get();
        $g = $s['packagingG'];
        foreach ($qtyById as $id => $qty) {
            $product = $products[$id] ?? null;
            if ($product !== null) {
                $g += ($product->getWeightG() ?? $s['defaultItemWeightG']) * $qty;
            }
        }

        return $g;
    }

    /**
     * @param int $netItemsCents articles après remises (sert au seuil de livraison offerte)
     * @return array{cents: int, country: ?string, zone: ?string}
     */
    public function quote(int $weightG, int $netItemsCents, ?string $country, string $method = 'colissimo'): array
    {
        $s = $this->get();
        if (!$s['enabled']) {
            return ['cents' => 0, 'country' => null, 'zone' => null];
        }
        if (!\in_array($method, $this->activeMethods($s), true)) {
            throw new ValidationFailedException(['shippingMethod' => 'Ce mode de livraison n’est pas proposé pour le moment.']);
        }
        $country = strtoupper(trim((string) $country));
        foreach ($this->zonesOf($method, $s) as $zone) {
            if (!\in_array($country, $zone['countries'], true)) {
                continue;
            }
            if ($zone['freeFrom'] !== null && $netItemsCents >= Money::toCents($zone['freeFrom'])) {
                return ['cents' => 0, 'country' => $country, 'zone' => $zone['name']];
            }
            foreach ($zone['brackets'] as $b) {
                if ($weightG <= $b['upToG']) {
                    return ['cents' => Money::toCents($b['price']), 'country' => $country, 'zone' => $zone['name']];
                }
            }
            throw new ValidationFailedException(['country' => $method === 'colissimo'
                ? 'Ce colis est trop lourd pour la livraison en ligne : contactez-nous pour un tarif.'
                : 'Ce colis est trop lourd pour ce mode de livraison : choisissez-en un autre.']);
        }

        throw new ValidationFailedException(['country' => $method === 'colissimo' ? 'Nous ne livrons pas encore ce pays.' : 'Ce mode de livraison n’est pas proposé pour ce pays.']);
    }

    /**
     * Tous les modes possibles pour ce colis et ce pays, avec leur prix (panier).
     *
     * @return list<array{id: string, cents: int, zone: string, freeFrom: ?float}>
     */
    public function quoteAll(int $weightG, int $netItemsCents, string $country): array
    {
        $s = $this->get();
        $out = [];
        foreach ($this->activeMethods($s) as $m) {
            try {
                $q = $this->quote($weightG, $netItemsCents, $country, $m);
            } catch (ValidationFailedException) {
                continue; // pays non desservi ou colis trop lourd pour ce mode
            }
            $zone = array_values(array_filter($this->zonesOf($m, $s), static fn (array $z) => $z['name'] === $q['zone']))[0] ?? null;
            $out[] = ['id' => $m, 'cents' => $q['cents'], 'zone' => (string) $q['zone'], 'freeFrom' => $zone['freeFrom'] ?? null];
        }

        return $out;
    }

    /** Enregistre les réglages après validation (le back-office envoie tout le bloc). */
    public function update(array $in): array
    {
        $err = [];
        $out = ['enabled' => (bool) ($in['enabled'] ?? false)];
        foreach (['defaultItemWeightG' => [1, 50000], 'packagingG' => [0, 5000]] as $k => [$min, $max]) {
            $v = $in[$k] ?? self::DEFAULTS[$k];
            if (!is_numeric($v) || $v < $min || $v > $max || (int) $v != $v) {
                $err[$k] = "Entier de $min à $max.";
            }
            $out[$k] = (int) $v;
        }
        $zones = $this->validateZones($in['zones'] ?? null, 'zones', $err);
        $out['methods'] = [];
        foreach (self::METHOD_DEFAULTS as $id => $defaults) {
            $m = \is_array($in['methods'][$id] ?? null) ? $in['methods'][$id] : [];
            $clean = ['enabled' => (bool) ($m['enabled'] ?? $defaults['enabled'])];
            foreach (['label' => 60, 'labelEn' => 60, 'delay' => 80, 'delayEn' => 80] as $k => $max) {
                $v = \is_string($m[$k] ?? null) ? trim($m[$k]) : $defaults[$k];
                if (($k === 'label' && $v === '') || mb_strlen($v) > $max) {
                    $err["methods.$id.$k"] = $k === 'label' ? "Nom obligatoire ($max caractères maximum)." : "$max caractères maximum.";
                }
                $clean[$k] = $v;
            }
            if ($id === 'relay') {
                // Code enseigne Mondial Relay : 8 caractères (lettres, chiffres, espaces), ex. « BDTEST  » (test) ou celui de votre contrat
                $brand = \is_string($m['brand'] ?? null) ? strtoupper($m['brand']) : $defaults['brand'];
                if (!preg_match('/^[A-Z0-9 ]{2,8}$/', $brand)) {
                    $err["methods.$id.brand"] = 'Code enseigne : 2 à 8 lettres ou chiffres (fourni par Mondial Relay).';
                }
                $clean['brand'] = str_pad(rtrim($brand), 8);
            }
            if ($id !== 'colissimo') {
                $clean['zones'] = $this->validateZones($m['zones'] ?? $defaults['zones'], "methods.$id.zones", $err);
                if ($clean['enabled'] && $clean['zones'] === []) {
                    $err["methods.$id.zones"] = 'Créez au moins une zone pour proposer ce mode.';
                }
            }
            $out['methods'][$id] = $clean;
        }
        if ($out['enabled'] && !array_filter($out['methods'], static fn (array $m) => $m['enabled'])) {
            $err['methods'] = 'Activez au moins un mode de livraison.';
        }
        if ($out['methods']['colissimo']['enabled'] && $out['enabled'] && $zones === []) {
            $err['zones'] = 'Créez au moins une zone pour Colissimo (ou désactivez ce mode).';
        }
        if ($err !== []) {
            throw new ValidationFailedException($err);
        }
        $out['zones'] = $zones;

        $setting = $this->em->find(Setting::class, self::KEY) ?? new Setting(self::KEY);
        $setting->setValue($out);
        $this->em->persist($setting);
        $this->em->flush();

        return $this->get();
    }

    /**
     * Zones (nom, pays, livraison offerte dès, tranches de poids) envoyées par le back-office ; erreurs rangées sous $prefix.
     *
     * @param array<string, string> $err
     */
    private function validateZones(mixed $raw, string $prefix, array &$err): array
    {
        $zones = [];
        $seen = [];
        $rows = \is_array($raw) ? array_values($raw) : [];
        if (\count($rows) > 8) {
            $err[$prefix] = '8 zones au maximum.';
        }
        foreach (array_slice($rows, 0, 8) as $i => $z) {
            $z = \is_array($z) ? $z : [];
            $name = \is_string($z['name'] ?? null) ? trim($z['name']) : '';
            if ($name === '' || mb_strlen($name) > 40) {
                $err["$prefix.$i.name"] = 'Nom de zone requis (40 caractères maximum).';
            }
            $countries = [];
            $list = \is_array($z['countries'] ?? null) ? $z['countries'] : preg_split('/[\s,;]+/', (string) ($z['countries'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($list as $c) {
                $c = strtoupper(trim((string) $c));
                if (!preg_match('/^[A-Z]{2}$/', $c)) {
                    $err["$prefix.$i.countries"] = 'Codes pays à 2 lettres (ex. FR, BE, DE), séparés par des virgules.';
                } elseif (isset($seen[$c])) {
                    $err["$prefix.$i.countries"] = "Le pays $c figure dans deux zones.";
                } else {
                    $seen[$c] = true;
                    $countries[] = $c;
                }
            }
            if ($countries === [] && !isset($err["$prefix.$i.countries"])) {
                $err["$prefix.$i.countries"] = 'Indiquez au moins un pays.';
            }
            $free = $z['freeFrom'] ?? null;
            if ($free === '' || $free === null) {
                $free = null;
            } elseif (!is_numeric($free) || $free <= 0 || $free > 10000) {
                $err["$prefix.$i.freeFrom"] = 'Montant invalide.';
            } else {
                $free = round((float) $free, 2);
            }
            $brackets = [];
            $prev = 0;
            $bs = \is_array($z['brackets'] ?? null) ? array_values($z['brackets']) : [];
            if ($bs === [] || \count($bs) > 12) {
                $err["$prefix.$i.brackets"] = 'De 1 à 12 tranches de poids.';
            }
            foreach (array_slice($bs, 0, 12) as $j => $b) {
                $up = $b['upToG'] ?? null;
                $price = $b['price'] ?? null;
                if (!is_numeric($up) || (int) $up != $up || $up <= $prev || $up > 30000) {
                    $err["$prefix.$i.brackets.$j.upToG"] = 'Poids croissant, en grammes (30 000 maximum).';
                } elseif (!is_numeric($price) || $price < 0 || $price > 500) {
                    $err["$prefix.$i.brackets.$j.price"] = 'Tarif de 0 à 500 €.';
                } else {
                    $prev = (int) $up;
                    $brackets[] = ['upToG' => (int) $up, 'price' => round((float) $price, 2)];
                }
            }
            $zones[] = ['name' => $name, 'countries' => $countries, 'freeFrom' => $free, 'brackets' => $brackets];
        }

        return $zones;
    }
}
