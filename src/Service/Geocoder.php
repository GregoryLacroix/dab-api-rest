<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Position approximative d'un lieu (« Lyon », « Parc de la Tête d'Or ») avec Nominatim (OpenStreetMap).
 * Sert aux galets voyageurs quand la personne n'a pas partagé la position de son téléphone.
 * Résultats mis en cache 30 jours (règles d'usage de Nominatim : peu de requêtes, identifiant explicite) ; jamais d'appel en test.
 */
final class Geocoder
{
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(CONTACT_EMAIL)%')] private readonly string $contact,
        #[Autowire('%kernel.environment%')] private readonly string $env,
    ) {
    }

    /** @return array{0: float, 1: float}|null [latitude, longitude] arrondies à ~1 km, ou null si introuvable */
    public function locate(string $place, string $lang = 'fr'): ?array
    {
        $place = trim($place);
        if ($place === '' || $this->env === 'test') {
            return null;
        }
        $key = 'geocode_'.md5(mb_strtolower($place).'|'.$lang);

        return $this->cache->get($key, function (ItemInterface $item) use ($place, $lang): ?array {
            $item->expiresAfter(30 * 86400);
            try {
                $res = $this->http->request('GET', 'https://nominatim.openstreetmap.org/search', [
                    'query' => ['q' => $place, 'format' => 'jsonv2', 'limit' => 1, 'accept-language' => $lang],
                    'headers' => ['User-Agent' => 'LesGaletsDAmbre/1.0 ('.$this->contact.')'],
                    'timeout' => 4,
                ])->toArray();
                $first = $res[0] ?? null;
                if (!\is_array($first) || !is_numeric($first['lat'] ?? null) || !is_numeric($first['lon'] ?? null)) {
                    return null;
                }

                return [round((float) $first['lat'], 2), round((float) $first['lon'], 2)];
            } catch (\Throwable $e) {
                $this->logger->warning('Géocodage impossible pour « '.$place.' » : '.$e->getMessage());
                $item->expiresAfter(600); // nouvel essai dans 10 minutes

                return null;
            }
        });
    }
}
