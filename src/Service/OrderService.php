<?php

namespace App\Service;

use App\Dto\OrderInput;
use App\Dto\PlacedOrder;
use App\Entity\Money;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\Product;
use App\Entity\User;
use App\Repository\ProductRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class OrderService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProductRepository $products,
        private readonly AppMailer $mailer,
        private readonly StripeGateway $stripe,
        private readonly StockService $stock,
        private readonly DiscountService $discounts,
        private readonly ShippingService $shipping,
        private readonly SiteContent $content,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Crée la commande : noms, prix et total viennent de la base, jamais du client.
     * Avec Stripe : la commande est « en attente » et on renvoie l'adresse de la page de paiement ; elle passe à « payée » quand
     * Stripe confirme (PaymentService). Sans Stripe : comportement d'origine (commande enregistrée + e-mail de confirmation).
     */
    public function create(OrderInput $input, ?User $user, string $locale = 'fr'): PlacedOrder
    {
        // Mode vacances « panier en pause » : pas de nouvelle commande de galets avant la réouverture
        $vacation = $this->content->vacation();
        if ($vacation['pause']) {
            $date = (new \DateTimeImmutable($vacation['reopens']))->format('d/m/Y');
            throw new ValidationFailedException(['vacation' => $locale === 'en'
                ? "The workshop is closed for the holidays: orders reopen on $date."
                : "L’atelier est fermé pour les vacances : les commandes rouvrent le $date."]);
        }

        // Regroupe les lignes : même produit ET mêmes options de personnalisation = une seule ligne
        $qtyById = [];
        $firstIndex = [];
        $lines = [];
        foreach ($input->items as $i => $row) {
            $key = $row['productId'].'|'.md5((string) json_encode($row['custom'] ?? []));
            $lines[$key] ??= ['productId' => $row['productId'], 'qty' => 0, 'custom' => $row['custom'] ?? [], 'index' => $i];
            $lines[$key]['qty'] += $row['qty'];
            $qtyById[$row['productId']] = ($qtyById[$row['productId']] ?? 0) + $row['qty'];
            $firstIndex[$row['productId']] ??= $i;
        }
        $products = $this->products->findPublishedByIds(array_keys($qtyById));

        $items = [];
        $total = 0;
        foreach ($qtyById as $id => $qty) {
            if (!isset($products[$id])) {
                throw new ValidationFailedException(["items.{$firstIndex[$id]}.productId" => 'Ce produit n’est plus disponible.']);
            }
            if ($qty > 99) {
                throw new ValidationFailedException(["items.{$firstIndex[$id]}.qty" => 'Quantité invalide (de 1 à 99).']);
            }
        }
        foreach ($lines as $line) {
            $product = $products[$line['productId']];
            [$extraCents, $custom] = $this->personalize($product, $line['custom'], $locale, $line['index']);
            $unitCents = $product->getPriceCents() + $extraCents;
            $item = ['productId' => $line['productId'], 'name' => $product->getName(), 'price' => Money::fromCents($unitCents), 'qty' => $line['qty']];
            if ($product->getNameEn()) {
                $item['nameEn'] = $product->getNameEn(); // e-mails et factures des clients anglophones
            }
            if ($custom !== null) {
                $item['custom'] = $custom;
            }
            $items[] = $item;
            $total += $unitCents * $line['qty'];
        }

        if ($this->stripe->isEnabled() && $total < StripeGateway::MIN_CENTS) {
            throw new ValidationFailedException(['items' => 'Le montant minimum d’une commande payée en ligne est de 0,50 €.']);
        }

        // Codes promo / carte cadeau : remise sur les articles, recalculée ici (jamais lue dans la requête)
        // Remise « lot » d'abord (selon le nombre de pièces), puis codes promo / carte cadeau sur le reste
        $bundle = $this->content->bundleDiscount(array_sum($qtyById), $total);
        $afterBundle = $total - $bundle['cents'];
        $applied = $this->discounts->evaluate($input->codes, $afterBundle, $input->email);
        $discount = $bundle['cents'] + $applied['promoCents'] + $applied['giftCents'];

        // Frais de port : tarif selon le poids du colis et le pays, calculé ici (jamais lu dans la requête)
        $ship = $this->shipping->quote($this->shipping->weightOf($qtyById, $products), $total - $discount, $input->country, $input->shippingMethod);
        $method = $ship['country'] === null ? null : $input->shippingMethod; // calcul des frais désactivé : pas de mode
        if ($method === 'relay' && $input->relayPoint === null) {
            throw new ValidationFailedException(['relayPoint' => 'Choisissez votre point relais sur la carte.']);
        }

        // Emballage cadeau : prix fixé dans le back-office (jamais lu dans la requête)
        $giftWrapCents = 0;
        if ($input->giftWrap) {
            $price = $this->content->giftWrapCents();
            if ($price === null) {
                throw new ValidationFailedException(['giftWrap' => 'L’emballage cadeau n’est pas proposé pour le moment.']);
            }
            $giftWrapCents = $price;
        }

        $order = (new Order())->setCustomer($input->name, $input->email)->setItems($items)->setTotalCents($total - $discount + $ship['cents'] + $giftWrapCents)->setUser($user)
            ->setShippingCost($ship['cents'], $ship['country'])
            ->setShippingMethod($method, $input->relayPoint)
            ->setBundle($bundle['cents'], $bundle['percent'])
            ->setDiscounts($applied['promo']?->getCode(), $applied['promoCents'], $applied['gift']?->getCode(), $applied['giftCents'])
            ->setGiftWrap($input->giftWrap, $giftWrapCents, $input->giftMessage)
            ->setReminderConsent($input->reminderConsent, $locale);

        // Réservation du stock + enregistrement de la commande dans UNE transaction : tout ou rien
        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            $this->stock->reserve($qtyById, $locale);
            $this->discounts->consume($applied);
            $this->em->persist($order);
            $this->em->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        if (!$this->stripe->isEnabled()) {
            $this->mailer->sendOrderConfirmation($order);

            return new PlacedOrder($order);
        }

        try {
            $session = $this->stripe->createCheckoutSession($order, $locale);
        } catch (\Throwable $e) {
            // Stripe injoignable ou refus : on n'abandonne pas une commande fantôme « en attente »
            $this->logger->error('Stripe : page de paiement impossible à créer ('.$e->getMessage().')', ['order' => $order->getReference()]);
            $order->setStatus(OrderStatus::Cancelled);
            $this->em->flush();
            $this->stock->release($order); // les pièces redeviennent disponibles
            $this->discounts->release($order);
            throw new ServiceUnavailableHttpException(30, $locale === 'en'
                ? 'Online payment is temporarily unavailable. Please try again in a few moments.'
                : 'Le paiement en ligne est momentanément indisponible. Réessayez dans quelques instants.');
        }
        $order->setStripeSessionId($session['id']);
        $this->em->flush();

        // L'e-mail de confirmation part quand le paiement est confirmé (PaymentService), pas maintenant.
        return new PlacedOrder($order, $session['url']);
    }

    /**
     * Options de personnalisation d'une ligne : [supplément en centimes, options enregistrées avec la commande ou null].
     * Le client ne choisit que parmi ce que le produit propose ; le supplément vient de la base.
     *
     * @param array{name?: ?string, color?: ?string} $custom
     * @return array{0: int, 1: ?array{name: ?string, color: ?string, summary: string}}
     */
    private function personalize(Product $product, array $custom, string $locale, int $index): array
    {
        $en = $locale === 'en';
        $isLetters = \in_array($product->getId(), $this->content->letterProductIds(), true);
        if ($isLetters || isset($custom['letters'])) {
            $letters = $this->letters($isLetters, $custom['letters'] ?? null, $en, $index);
            // prix par galet : la ligne vaut le prix du produit × le nombre de galets
            return [$product->getPriceCents() * ($letters['letters']['count'] - 1), $letters];
        }
        $isMandala = \in_array($product->getId(), $this->content->mandalaProductIds(), true);
        if ($isMandala || isset($custom['mandala'])) {
            return [0, $this->mandala($product, $isMandala, $custom['mandala'] ?? null, $en, $index)];
        }
        $name = $custom['name'] ?? null;
        $color = $custom['color'] ?? null;
        $mystery = $this->mystery($product, $custom, $en, $index); // galet mystère : thème choisi (+ précision)

        if (!$product->isCustomizable()) {
            if ($name !== null || $color !== null) {
                throw new ValidationFailedException(["items.$index.custom" => 'Ce produit n’est pas personnalisable.']);
            }

            return $mystery === null ? [0, null] : [0, ['name' => null, 'color' => null] + $mystery];
        }

        $errors = [];
        if ($product->hasCustomName()) {
            if ($name === null) {
                $errors["items.$index.custom.name"] = 'Indiquez le texte à peindre.';
            } elseif (mb_strlen($name) > 30) {
                $errors["items.$index.custom.name"] = 'Le texte est trop long (30 caractères maximum).';
            }
        } else {
            $name = null;
        }

        $colorLabel = null;
        if ($product->getCustomColors() !== []) {
            if ($color === null) {
                $errors["items.$index.custom.color"] = 'Choisissez une couleur.';
            } else {
                foreach ($product->getCustomColors() as $c) {
                    if (mb_strtolower($color) === mb_strtolower($c['fr']) || mb_strtolower($color) === mb_strtolower($c['en'])) {
                        $color = $c['fr'];
                        $colorLabel = $en ? $c['en'] : $c['fr'];
                        break;
                    }
                }
                if ($colorLabel === null) {
                    $errors["items.$index.custom.color"] = 'Cette couleur n’est pas proposée.';
                }
            }
        } else {
            $color = null;
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        $parts = [];
        if ($name !== null) {
            $parts[] = ($en ? 'Text: ' : 'Texte : ').$name;
        }
        if ($colorLabel !== null) {
            $parts[] = ($en ? 'Colour: ' : 'Couleur : ').$colorLabel;
        }

        if ($mystery !== null) {
            $parts[] = $mystery['summary'];
            unset($mystery['summary']);
        }

        return [$product->getCustomSurchargeCents(), ['name' => $name, 'color' => $color] + ($mystery ?? []) + ['summary' => implode(' · ', $parts)]];
    }

    /** « Mon prénom en galets » : palettes, décors et limites (mêmes règles que services/nameStones.js) */
    public const LETTERS_PALETTES = ['pastel' => ['Pastel', 'Pastel'], 'arcenciel' => ['Arc-en-ciel', 'Rainbow'], 'ocean' => ['Océan', 'Ocean'], 'terre' => ['Terre', 'Earth'], 'nuit' => ['Galets noirs', 'Black pebbles'], 'naturel' => ['Galets naturels', 'Natural pebbles']];
    public const LETTERS_DECORS = ['dots' => ['bordure de points', 'dotted border'], 'plain' => ['lettres seules', 'letters only']];
    public const LETTERS_FONTS = ['ronde' => ['lettres rondes', 'rounded letters'], 'enfantine' => ['lettres enfantines', 'playful letters'], 'affiche' => ['lettres affiche', 'poster letters'], 'classique' => ['lettres classiques', 'classic letters'], 'elegante' => ['lettres élégantes', 'elegant letters']];
    public const LETTERS_MAX = 14;

    /** Texte nettoyé comme sur le site : majuscules, lettres/chiffres/♥/&, espaces, tirets et apostrophes */
    public static function lettersText(string $raw): string
    {
        $s = str_replace(['’', '`', '<3'], ["'", "'", '♥'], $raw);
        $s = mb_strtoupper($s, 'UTF-8');
        $s = (string) preg_replace("/[^\p{L}\p{N}♥& '-]/u", '', $s);

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** Nombre de galets : une lettre, un chiffre, un ♥ ou un & chacun */
    public static function lettersCount(string $text): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}♥&]/u', $text);
    }

    /**
     * Ligne « Mon prénom en galets » : seuls les produits choisis dans le back-office l'acceptent (prix = prix d'un galet).
     *
     * @return array{name: null, color: null, letters: array{text: string, count: int, palette: string, decor: string, font: string}, summary: string}
     */
    private function letters(bool $isLetters, ?array $m, bool $en, int $index): array
    {
        if (!$isLetters || !$this->content->isEnabled('nameStones')) {
            throw new ValidationFailedException(["items.$index.custom" => 'Ce produit ne se commande pas en prénom de galets.']);
        }
        if ($m === null) {
            throw new ValidationFailedException(["items.$index.custom" => 'Composez d’abord votre prénom sur la page « Mon prénom en galets ».']);
        }
        $text = self::lettersText((string) ($m['text'] ?? ''));
        $count = self::lettersCount($text);
        $palette = $m['palette'] ?? 'pastel';
        $decor = $m['decor'] ?? 'dots';
        $font = $m['font'] ?? 'ronde';
        $errors = [];
        if ($count === 0) {
            $errors["items.$index.custom.letters.text"] = 'Indiquez le prénom ou le mot à écrire.';
        } elseif ($count > self::LETTERS_MAX || mb_strlen($text) > 24) {
            $errors["items.$index.custom.letters.text"] = 'Le texte est trop long ('.self::LETTERS_MAX.' galets maximum).';
        }
        if (!isset(self::LETTERS_PALETTES[$palette]) || !isset(self::LETTERS_DECORS[$decor]) || !isset(self::LETTERS_FONTS[$font])) {
            $errors["items.$index.custom.letters"] = 'Couleurs, décor ou typographie inconnus.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        $l = $en ? 1 : 0;
        $summary = ($en ? 'Name in pebbles: ' : 'Prénom en galets : ').$text.' ('.$count.' '.($en ? ($count > 1 ? 'pebbles' : 'pebble') : ($count > 1 ? 'galets' : 'galet')).') · '
            .self::LETTERS_PALETTES[$palette][$l].', '.self::LETTERS_FONTS[$font][$l].', '.self::LETTERS_DECORS[$decor][$l];

        return ['name' => null, 'color' => null, 'letters' => ['text' => $text, 'count' => $count, 'palette' => $palette, 'decor' => $decor, 'font' => $font], 'summary' => $summary];
    }

    /** Palettes et couleurs de galet de « Mon mandala unique » (mêmes clés que le site) */
    public const MANDALA_PALETTES = ['pastel' => ['Pastel', 'Pastel'], 'ocean' => ['Océan', 'Ocean'], 'terre' => ['Terre', 'Earth'], 'foret' => ['Forêt', 'Forest'], 'nuit' => ['Nuit', 'Night']];
    public const MANDALA_STONES = ['ardoise' => ['Ardoise', 'Slate'], 'galet' => ['Galet naturel', 'Natural pebble'], 'lagon' => ['Lagon', 'Lagoon'], 'nuit' => ['Bleu nuit', 'Midnight blue'], 'noir' => ['Noir', 'Black']];

    /**
     * Galet « Mon mandala unique » : seuls les produits choisis dans le back-office l'acceptent, et ils l'exigent.
     * Le dessin se recalcule à l'identique à partir du prénom et de la date ; on enregistre ces choix avec la commande.
     *
     * @return array{name: null, color: null, mandala: array{name: string, date: ?string, palette: string, stone: string}, summary: string}
     */
    private function mandala(Product $product, bool $isMandala, ?array $m, bool $en, int $index): array
    {
        if (!$isMandala || !$this->content->isEnabled('mandala')) {
            throw new ValidationFailedException(["items.$index.custom" => 'Ce produit ne se commande pas avec un mandala.']);
        }
        if ($m === null) {
            throw new ValidationFailedException(["items.$index.custom" => 'Créez d’abord votre mandala sur la page « Mon mandala unique ».']);
        }
        $errors = [];
        $name = $m['name'] ?? null;
        if ($name === null) {
            $errors["items.$index.custom.mandala.name"] = 'Indiquez le prénom du mandala.';
        } elseif (mb_strlen($name) > 30) {
            $errors["items.$index.custom.mandala.name"] = 'Le prénom est trop long (30 caractères maximum).';
        }
        $date = $m['date'] ?? null;
        if ($date !== null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || \DateTimeImmutable::createFromFormat('!Y-m-d', $date)?->format('Y-m-d') !== $date)) {
            $errors["items.$index.custom.mandala.date"] = 'Date invalide.';
        }
        $palette = $m['palette'] ?? 'pastel';
        $stone = $m['stone'] ?? 'lagon';
        if (!isset(self::MANDALA_PALETTES[$palette]) || !isset(self::MANDALA_STONES[$stone])) {
            $errors["items.$index.custom.mandala"] = 'Couleurs du mandala inconnues.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        $l = $en ? 1 : 0;
        $parts = [($en ? 'Mandala: ' : 'Mandala : ').$name];
        if ($date !== null) {
            $parts[] = (new \DateTimeImmutable($date))->format($en ? 'd M Y' : 'd/m/Y');
        }
        $parts[] = self::MANDALA_PALETTES[$palette][$l].', '.($en ? 'pebble ' : 'galet ').mb_strtolower(self::MANDALA_STONES[$stone][$l]);

        return ['name' => null, 'color' => null, 'mandala' => ['name' => $name, 'date' => $date, 'palette' => $palette, 'stone' => $stone], 'summary' => implode(' · ', $parts)];
    }

    /**
     * Galet mystère : le thème doit être l'un de ceux du back-office (enregistré avec son nom français), la précision est libre.
     *
     * @return ?array{theme: string, note: ?string, summary: string}
     */
    private function mystery(Product $product, array $custom, bool $en, int $index): ?array
    {
        $theme = $custom['theme'] ?? null;
        $note = $custom['note'] ?? null;
        if (!$product->isMystery()) {
            if ($theme !== null || $note !== null) {
                throw new ValidationFailedException(["items.$index.custom" => 'Ce produit n’est pas un galet mystère.']);
            }

            return null;
        }
        if (!$this->content->isEnabled('mystery')) {
            throw new ValidationFailedException(["items.$index.productId" => 'Ce produit n’est plus disponible.']);
        }
        $settings = $this->content->get()['mystery'] ?? [];
        $found = null;
        foreach ($settings['themes'] ?? [] as $t) {
            if ($theme !== null && (mb_strtolower($theme) === mb_strtolower($t['label']) || mb_strtolower($theme) === mb_strtolower($t['labelEn'] ?? ''))) {
                $found = $t;
                break;
            }
        }
        $errors = [];
        if ($found === null) {
            $errors["items.$index.custom.theme"] = $theme === null ? 'Choisissez un thème.' : 'Ce thème n’est pas proposé.';
        }
        if (empty($settings['askNote'])) {
            $note = null;
        } elseif ($note !== null && mb_strlen($note) > 150) {
            $errors["items.$index.custom.note"] = 'La précision est trop longue (150 caractères maximum).';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        $label = $en && !empty($found['labelEn']) ? $found['labelEn'] : $found['label'];
        $summary = ($en ? 'Mystery theme: ' : 'Thème mystère : ').$label.($note !== null ? ($en ? ' · Note: ' : ' · Précision : ').$note : '');

        return ['theme' => $found['label'], 'note' => $note, 'summary' => $summary];
    }
}
