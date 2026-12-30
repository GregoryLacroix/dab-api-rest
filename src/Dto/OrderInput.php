<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

// Corps attendu : { customer: { name, email }, items: [{ productId, qty }] }
// Les prix et le total sont TOUJOURS recalculés côté serveur (jamais lus dans la requête).
final class OrderInput
{
    public string $name = '';
    public string $email = '';
    /** @var array<int, array{productId: mixed, qty: mixed}> */
    public array $items = [];
    // Acceptation des conditions générales de vente (obligatoire pour commander)
    public bool $acceptTerms = false;
    /** @var string[] codes promo / carte cadeau saisis (au plus un de chaque) */
    public array $codes = [];
    // Case facultative, non cochée par défaut : accord pour UN rappel par e-mail si la commande n'est pas finalisée
    public bool $reminderConsent = false;
    // Emballage cadeau (option payante) et petit message joint (300 caractères maximum)
    public bool $giftWrap = false;
    public string $giftMessage = '';
    /** Pays de livraison (code ISO à 2 lettres) : sert au calcul des frais de port */
    public string $country = 'FR';

    /** Mode de livraison choisi au panier (colissimo, relay, letter) et point relais éventuel */
    public string $shippingMethod = 'colissimo';
    public ?array $relayPoint = null;

    public static function fromArray(array $d): self
    {
        $in = new self();
        $c = is_array($d['customer'] ?? null) ? $d['customer'] : [];
        $in->name = is_string($c['name'] ?? null) ? trim($c['name']) : '';
        $in->email = is_string($c['email'] ?? null) ? mb_strtolower(trim($c['email'])) : '';
        $in->acceptTerms = filter_var($d['acceptTerms'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $in->giftWrap = filter_var($d['giftWrap'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $in->giftMessage = is_string($d['giftMessage'] ?? null) ? trim((string) preg_replace('/[^\P{Cc}\n]+/u', '', str_replace("\r\n", "\n", $d['giftMessage']))) : '';
        $in->reminderConsent = filter_var($d['reminderConsent'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (is_string($d['country'] ?? null) && preg_match('/^[A-Za-z]{2}$/', $d['country'])) {
            $in->country = strtoupper($d['country']);
        }
        if (is_string($d['shippingMethod'] ?? null) && in_array($d['shippingMethod'], ['colissimo', 'relay', 'letter'], true)) {
            $in->shippingMethod = $d['shippingMethod'];
        }
        if (is_array($d['relayPoint'] ?? null)) {
            $r = $d['relayPoint'];
            $txt = static fn (string $k, int $max): string => is_scalar($r[$k] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', (string) $r[$k]))), 0, $max + 1) : '';
            $in->relayPoint = ['id' => $txt('id', 20), 'name' => $txt('name', 80), 'address' => $txt('address', 160), 'postalCode' => $txt('postalCode', 12), 'city' => $txt('city', 80), 'country' => strtoupper($txt('country', 2))];
        }
        foreach (is_array($d['codes'] ?? null) ? array_slice($d['codes'], 0, 2) : [] as $code) {
            if (is_string($code) && trim($code) !== '' && strlen($code) <= 40) {
                $in->codes[] = trim($code);
            }
        }
        $rows = is_array($d['items'] ?? null) ? array_values($d['items']) : [];
        foreach ($rows as $r) {
            $r = is_array($r) ? $r : [];
            $c = is_array($r['custom'] ?? null) ? $r['custom'] : [];
            $clean = fn (mixed $v): ?string => is_string($v) && trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $v)) !== '' ? trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $v))) : null;
            $custom = ['name' => $clean($c['name'] ?? null), 'color' => $clean($c['color'] ?? null), 'theme' => $clean($c['theme'] ?? null), 'note' => $clean($c['note'] ?? null)];
            if (is_array($c['mandala'] ?? null)) { // galet « Mon mandala unique » : prénom, date, palette, couleur du galet
                $m = $c['mandala'];
                $custom['mandala'] = ['name' => $clean($m['name'] ?? null), 'date' => $clean($m['date'] ?? null), 'palette' => $clean($m['palette'] ?? null), 'stone' => $clean($m['stone'] ?? null)];
            }
            if (is_array($c['letters'] ?? null)) { // « Mon prénom en galets » : texte (un galet par lettre), palette, décor
                $m = $c['letters'];
                $custom['letters'] = ['text' => is_string($m['text'] ?? null) ? mb_substr((string) $m['text'], 0, 60) : null, 'palette' => $clean($m['palette'] ?? null), 'decor' => $clean($m['decor'] ?? null), 'font' => $clean($m['font'] ?? null)];
            }
            $in->items[] = ['productId' => $r['productId'] ?? null, 'qty' => $r['qty'] ?? null, 'custom' => $custom];
        }

        return $in;
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        $fail = fn (string $path, string $msg) => $context->buildViolation($msg)->atPath($path)->addViolation();

        if ($this->name === '') {
            $fail('customer.name', 'Saisissez votre prénom et votre nom.');
        } elseif (mb_strlen($this->name) > 120) {
            $fail('customer.name', 'Le nom est trop long (120 caractères maximum).');
        }
        if (!filter_var($this->email, FILTER_VALIDATE_EMAIL) || strlen($this->email) > 180) {
            $fail('customer.email', 'Saisissez une adresse e-mail valide.');
        }
        if (!$this->acceptTerms) {
            $fail('acceptTerms', 'Veuillez accepter les conditions générales de vente pour commander.');
        }
        if (mb_strlen($this->giftMessage) > 300) {
            $fail('giftMessage', 'Le message est trop long (300 caractères maximum).');
        }
        if ($this->shippingMethod === 'relay' && $this->relayPoint !== null) {
            $p = $this->relayPoint;
            if (!preg_match('/^[A-Za-z0-9-]{1,20}$/', $p['id']) || $p['name'] === '' || mb_strlen($p['name']) > 80 || $p['city'] === '' || mb_strlen($p['city']) > 80
                || mb_strlen($p['address']) > 160 || !preg_match('/^[A-Za-z0-9 -]{2,12}$/', $p['postalCode']) || $p['country'] !== $this->country) {
                $fail('relayPoint', 'Point relais invalide : choisissez-le à nouveau sur la carte.');
            }
        }
        if ($this->items === []) {
            $fail('items', 'Votre panier est vide.');
        } elseif (count($this->items) > 50) {
            $fail('items', 'Trop d’articles dans la commande (50 maximum).');
        }
        foreach ($this->items as $i => $row) {
            if (!is_int($row['productId']) || $row['productId'] < 1) {
                $fail("items.$i.productId", 'Produit invalide.');
            }
            if (!is_int($row['qty']) || $row['qty'] < 1 || $row['qty'] > 99) {
                $fail("items.$i.qty", 'Quantité invalide (de 1 à 99).');
            }
        }
    }
}
