<?php

namespace App\Service\Push;

/**
 * Chiffrement des notifications « Web Push » (RFC 8291, encodage aes128gcm) et signature VAPID (RFC 8292), avec la seule
 * extension openssl de PHP : pas de bibliothèque à installer.
 *
 * Clés en base64url « brutes », comme les navigateurs les donnent : clé publique P-256 non compressée (65 octets, 0x04‖x‖y),
 * clé privée = le nombre secret d (32 octets).
 */
final class WebPushCrypto
{
    // En-têtes DER fixes des clés P-256 (prime256v1) : on y colle les octets bruts pour obtenir une clé lisible par openssl
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';
    private const EC_PRIVATE_PREFIX = '30770201010420';
    private const EC_PRIVATE_MIDDLE = 'a00a06082a8648ce3d030107a144034200';

    /** Nouvelle paire de clés P-256 : [publique 65 octets, privée 32 octets], en binaire. */
    public static function createKeys(): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false) {
            throw new \RuntimeException('openssl ne sait pas créer de clé P-256.');
        }
        $ec = openssl_pkey_get_details($key)['ec'];

        return ["\x04".self::pad32($ec['x']).self::pad32($ec['y']), self::pad32($ec['d'])];
    }

    /**
     * Corps chiffré d'une notification (en-tête aes128gcm compris).
     *
     * @param string      $payload    texte à envoyer (JSON), 3 Ko au plus
     * @param string      $uaPublic   clé publique de l'abonnement (« p256dh »), binaire
     * @param string      $authSecret secret de l'abonnement (« auth »), binaire
     * @param array|null  $ephemeral  [publique, privée] imposées (tests) ; sinon une paire neuve à chaque envoi
     * @param string|null $salt       16 octets imposés (tests) ; sinon aléatoires
     */
    public static function encrypt(string $payload, string $uaPublic, string $authSecret, ?array $ephemeral = null, ?string $salt = null): string
    {
        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04" || strlen($authSecret) < 16) {
            throw new \InvalidArgumentException('Clés d’abonnement invalides.');
        }
        [$asPublic, $asPrivate] = $ephemeral ?? self::createKeys();
        $salt ??= random_bytes(16);

        $shared = openssl_pkey_derive(self::publicKeyPem($uaPublic), self::privateKeyPem($asPublic, $asPrivate), 32);
        if ($shared === false) {
            throw new \RuntimeException('Échange de clés impossible.');
        }
        // RFC 8291 §3.4 : clé d'entrée liée au secret de l'abonnement et aux deux clés publiques
        $ikm = self::hkdf($authSecret, $shared, "WebPush: info\x00".$uaPublic.$asPublic, 32);
        // RFC 8188 : clé de chiffrement et nonce du contenu
        $cek = self::hkdf($salt, $ikm, "Content-Encoding: aes128gcm\x00", 16);
        $nonce = self::hkdf($salt, $ikm, "Content-Encoding: nonce\x00", 12);

        $tag = '';
        $cipher = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('Chiffrement impossible.');
        }

        return $salt.pack('N', 4096).chr(65).$asPublic.$cipher.$tag;
    }

    /**
     * En-tête Authorization VAPID pour l'adresse d'envoi donnée : « vapid t=<jeton signé>, k=<clé publique> ».
     * Le jeton dit au service de notification (Google, Mozilla, Apple…) qui envoie, pour 12 heures.
     */
    public static function vapidHeader(string $endpoint, string $subject, string $publicKey, string $privateKey, ?int $now = null): string
    {
        $parts = parse_url($endpoint);
        $audience = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $header = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64(json_encode(['aud' => $audience, 'exp' => ($now ?? time()) + 12 * 3600, 'sub' => $subject], JSON_UNESCAPED_SLASHES));
        $signature = '';
        if (!openssl_sign($header.'.'.$claims, $signature, self::privateKeyPem($publicKey, $privateKey), OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Signature VAPID impossible.');
        }

        return 'vapid t='.$header.'.'.$claims.'.'.self::b64(self::derToRaw($signature)).', k='.self::b64($publicKey);
    }

    public static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function unb64(string $text): string
    {
        $bin = base64_decode(strtr($text, '-_', '+/'), true);
        if ($bin === false) {
            throw new \InvalidArgumentException('Base64 invalide.');
        }

        return $bin;
    }

    public static function publicKeyPem(string $public): string
    {
        return self::pem('PUBLIC KEY', hex2bin(self::SPKI_PREFIX).$public);
    }

    public static function privateKeyPem(string $public, string $private): string
    {
        return self::pem('EC PRIVATE KEY', hex2bin(self::EC_PRIVATE_PREFIX).self::pad32($private).hex2bin(self::EC_PRIVATE_MIDDLE).$public);
    }

    // HKDF-SHA256 en une étape d'extraction et une d'expansion (les longueurs voulues tiennent dans un seul bloc)
    private static function hkdf(string $salt, string $ikm, string $info, int $length): string
    {
        return hash_hkdf('sha256', $ikm, $length, $info, $salt);
    }

    private static function pem(string $label, string $der): string
    {
        return "-----BEGIN $label-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END $label-----\n";
    }

    private static function pad32(string $bin): string
    {
        return str_pad(substr($bin, -32), 32, "\x00", STR_PAD_LEFT);
    }

    // openssl rend une signature ECDSA au format DER (SEQUENCE de deux entiers) ; un JWT ES256 veut r‖s sur 64 octets
    private static function derToRaw(string $der): string
    {
        $offset = 2;
        if ((ord($der[1]) & 0x80) !== 0) {
            $offset += ord($der[1]) & 0x7f;
        }
        $out = '';
        for ($i = 0; $i < 2; ++$i) {
            $len = ord($der[$offset + 1]);
            $out .= self::pad32(ltrim(substr($der, $offset + 2, $len), "\x00"));
            $offset += 2 + $len;
        }

        return $out;
    }
}
