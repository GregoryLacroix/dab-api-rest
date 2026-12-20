<?php

namespace App\Service;

use App\Entity\PebbleSighting;
use App\Entity\TravelPebble;
use App\Repository\TravelPebbleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

// Galets voyageurs : création des galets (back-office), découvertes envoyées par ceux qui les trouvent, photos
final class TravelPebbleService
{
    private const MAX_BYTES = 8 * 1024 * 1024;
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // sans 0/O ni 1/I/L : facile à recopier

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TravelPebbleRepository $pebbles,
        private readonly ImageOptimizer $optimizer,
        private readonly AppMailer $mailer,
        private readonly LoggerInterface $logger,
        private readonly Geocoder $geocoder,
        #[Autowire('%env(CONTACT_EMAIL)%')] private readonly string $shopEmail,
        #[Autowire('%env(API_PUBLIC_URL)%')] private readonly string $apiUrl,
        #[Autowire('%kernel.project_dir%/public/uploads/travelers')] private readonly string $dir,
    ) {
    }

    public function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 6; ++$i) {
                $code .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
            }
        } while ($this->pebbles->findOneBy(['code' => $code]) !== null);

        return $code;
    }

    /** Galet créé ou modifié dans le back-office. */
    public function fill(TravelPebble $p, array $d): void
    {
        $text = static fn (string $k, int $max) => mb_substr(trim(\is_string($d[$k] ?? null) ? str_replace("\r\n", "\n", $d[$k]) : ''), 0, $max + 1);
        $errors = [];
        foreach (['name' => [80, true], 'nameEn' => [80, false], 'startPlace' => [120, true], 'story' => [2000, false], 'storyEn' => [2000, false]] as $k => [$max, $req]) {
            $v = $text($k, $max);
            if ($req && $v === '') {
                $errors[$k] = $k === 'name' ? 'Donnez-lui un nom (ex. « Petit renard »).' : 'Indiquez où il part (ex. « Parc de la Tête d’Or, Lyon »).';
            } elseif (mb_strlen($v) > $max) {
                $errors[$k] = "$max caractères au maximum.";
            }
        }
        $image = $text('image', 500);
        if ($image !== '' && !preg_match('~^https?://\S+$~', $image)) {
            $errors['image'] = 'Adresse d’image invalide.';
        }
        [$lat, $lng] = $this->coords($d, $errors, 'start');
        $released = null;
        if (\is_string($d['releasedAt'] ?? null) && $d['releasedAt'] !== '') {
            $released = \DateTimeImmutable::createFromFormat('!Y-m-d', $d['releasedAt'], new \DateTimeZone('Europe/Paris')) ?: null;
            if ($released === null) {
                $errors['releasedAt'] = 'Date invalide.';
            }
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        // Point de départ sans coordonnées : position approximative du lieu indiqué
        if ($lat === null) {
            [$lat, $lng] = $this->geocoder->locate($text('startPlace', 120)) ?? [null, null];
        }
        $orNull = static fn (string $v) => $v === '' ? null : $v;
        $p->fill($text('name', 80), $orNull($text('nameEn', 80)), $orNull($text('story', 2000)), $orNull($text('storyEn', 2000)), $orNull($image),
            $text('startPlace', 120), $lat, $lng, $released, ($d['published'] ?? true) !== false && ($d['published'] ?? true) !== '0');
    }

    /** « J'ai trouvé ce galet » : prénom, ville, position facultative, petit mot, photo facultative (après validation). */
    public function addSighting(TravelPebble $p, array $d, ?UploadedFile $photo, string $lang): PebbleSighting
    {
        $en = $lang === 'en';
        $text = static fn (string $k, int $max) => mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', \is_string($d[$k] ?? null) ? $d[$k] : '')), 0, $max + 1);
        $errors = [];
        $name = $text('name', 40);
        if ($name === '' || mb_strlen($name) > 40) {
            $errors['name'] = $en ? 'Your first name (40 characters max).' : 'Votre prénom (40 caractères maximum).';
        }
        $city = $text('city', 120);
        if ($city === '' || mb_strlen($city) > 120) {
            $errors['city'] = $en ? 'Where did you find it? (town, park…)' : 'Où l’avez-vous trouvé ? (ville, parc…)';
        }
        $message = trim(\is_string($d['message'] ?? null) ? str_replace("\r\n", "\n", $d['message']) : '');
        if (mb_strlen($message) > 500) {
            $errors['message'] = $en ? '500 characters at most.' : '500 caractères au maximum.';
        }
        [$lat, $lng] = $this->coords($d, $errors, '');
        $next = $text('nextPlace', 120);
        if (mb_strlen($next) > 120) {
            $errors['nextPlace'] = $en ? '120 characters at most.' : '120 caractères au maximum.';
        }
        if ($photo !== null) {
            if (!$photo->isValid() || $photo->getSize() > self::MAX_BYTES) {
                $errors['photo'] = $en ? 'The photo is too large (8 MB max).' : 'La photo est trop lourde (8 Mo maximum).';
            } elseif (!isset(self::TYPES[(string) $photo->getMimeType()])) {
                $errors['photo'] = $en ? 'Accepted formats: JPEG, PNG or WebP.' : 'Formats acceptés : JPEG, PNG ou WebP.';
            } elseif (!\in_array($d['consent'] ?? null, [true, 'true', '1', 1, 'on'], true)) {
                $errors['consent'] = $en ? 'Please agree to the publication of your photo.' : 'Merci d’accepter la publication de votre photo.';
            }
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        // Position du téléphone non partagée : position approximative de la ville indiquée (pour la carte et les kilomètres)
        if ($lat === null) {
            [$lat, $lng] = $this->geocoder->locate($city, $en ? 'en' : 'fr') ?? [null, null];
        }
        $s = new PebbleSighting($p, $name, $city, $lat, $lng, $message === '' ? null : $message);
        if ($next !== '') {
            [$nLat, $nLng] = $this->geocoder->locate($next, $en ? 'en' : 'fr') ?? [null, null];
            $s->setNext($next, $nLat, $nLng);
        }
        if ($photo !== null) {
            $file = $this->store($photo);
            $s->setPhoto(rtrim($this->apiUrl, '/').'/uploads/travelers/'.$file, $file);
        }
        $this->em->persist($s);
        $this->em->flush();
        try {
            $this->mailer->sendPebbleSighting($s, $this->shopEmail);
        } catch (\Throwable $e) {
            $this->logger->warning('Galet voyageur : e-mail de découverte non envoyé ('.$e->getMessage().')');
        }

        return $s;
    }

    public function deleteSighting(PebbleSighting $s): void
    {
        $file = $s->getPhotoFile();
        $this->em->remove($s);
        $this->em->flush();
        if ($file !== null && is_file($this->dir.'/'.basename($file))) {
            @unlink($this->dir.'/'.basename($file));
        }
    }

    /** Latitude / longitude facultatives (les deux ou aucune), dans les bornes terrestres. */
    private function coords(array $d, array &$errors, string $prefix): array
    {
        $kLat = $prefix === '' ? 'lat' : $prefix.'Lat';
        $kLng = $prefix === '' ? 'lng' : $prefix.'Lng';
        $lat = $d[$kLat] ?? null;
        $lng = $d[$kLng] ?? null;
        if (($lat === null || $lat === '') && ($lng === null || $lng === '')) {
            return [null, null];
        }
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            $errors[$kLat] = 'Position invalide.';

            return [null, null];
        }

        return [(float) $lat, (float) $lng];
    }

    private function store(UploadedFile $file): string
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        if ($this->optimizer->isAvailable()) {
            try {
                return $this->optimizer->process($file->getPathname(), $this->dir, false)['name'];
            } catch (\Throwable $e) {
                $this->logger->warning('Galet voyageur : optimisation de la photo impossible ('.$e->getMessage().')');
            }
        }
        $name = bin2hex(random_bytes(16)).'.'.(self::TYPES[(string) $file->getMimeType()] ?? 'jpg');
        $file->move($this->dir, $name);

        return $name;
    }
}
