<?php

namespace App\Service;

use App\Entity\Setting;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Réponses toutes faites du back-office (messages, avis, photos de clients), enregistrées dans le réglage « reply_templates ».
 * Jamais visibles du public. Repères remplacés dans le back-office : {prenom}, {produit}, {boutique}.
 */
final class ReplyTemplateService
{
    private const KEY = 'reply_templates';
    public const KINDS = ['messages', 'reviews', 'photos'];
    private const MAX = 40;

    /** Proposées tant que rien n'a été enregistré */
    private const DEFAULTS = [
        ['title' => 'Merci pour votre message', 'kinds' => ['messages'],
            'body' => "Bonjour {prenom},\n\nMerci pour votre message ! Je reviens vers vous très vite.\n\nBelle journée,\nAmbre – {boutique}"],
        ['title' => 'Commande expédiée', 'kinds' => ['messages'],
            'body' => "Bonjour {prenom},\n\nVotre commande est partie aujourd’hui : vous avez reçu le lien de suivi par e-mail. J’espère que vos galets vous plairont !\n\nBelle journée,\nAmbre – {boutique}"],
        ['title' => 'Demande de galet personnalisé', 'kinds' => ['messages'],
            'body' => "Bonjour {prenom},\n\nAvec plaisir ! Pouvez-vous me préciser le prénom ou le motif, les couleurs souhaitées et la date à laquelle vous en avez besoin ? Je vous envoie ensuite un prix et un délai.\n\nBelle journée,\nAmbre – {boutique}"],
        ['title' => 'Merci pour votre avis', 'kinds' => ['reviews', 'photos'],
            'body' => 'Merci beaucoup {prenom} pour ce gentil message ! Je suis ravie que {produit} vous plaise.'],
        ['title' => 'Merci, et à bientôt', 'kinds' => ['reviews', 'photos'],
            'body' => 'Merci {prenom} ! Ça me touche beaucoup, au plaisir de peindre pour vous à nouveau.'],
        ['title' => 'Avis mitigé : désolée', 'kinds' => ['reviews'],
            'body' => 'Merci {prenom} pour votre retour, et désolée que tout n’ait pas été parfait. Écrivez-moi depuis la page Contact : je trouverai une solution avec vous.'],
    ];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return list<array{id: int, title: string, body: string, kinds: list<string>}> */
    public function all(): array
    {
        $setting = $this->em->find(Setting::class, self::KEY);
        $list = $setting === null ? self::DEFAULTS : ($setting->getValue()['items'] ?? []);

        return array_values(array_map(static fn (array $t, int $i) => ['id' => $i + 1] + $t, $list, array_keys($list)));
    }

    /**
     * Remplace toute la liste (l'ordre est celui des menus).
     *
     * @param mixed $items liste de { title, body, kinds }
     */
    public function save(mixed $items): array
    {
        if (!\is_array($items) || !array_is_list($items)) {
            throw new ValidationFailedException(['items' => 'Liste de réponses attendue.']);
        }
        if (\count($items) > self::MAX) {
            throw new ValidationFailedException(['items' => self::MAX.' réponses au maximum.']);
        }
        $out = [];
        $err = [];
        foreach ($items as $i => $t) {
            $title = trim((string) ($t['title'] ?? ''));
            $body = trim(str_replace("\r\n", "\n", (string) ($t['body'] ?? '')));
            $kinds = array_values(array_intersect(self::KINDS, \is_array($t['kinds'] ?? null) ? $t['kinds'] : []));
            if ($title === '' || mb_strlen($title) > 60) {
                $err["items[$i].title"] = 'Titre obligatoire (60 caractères au plus).';
            }
            if ($body === '' || mb_strlen($body) > 1500) {
                $err["items[$i].body"] = 'Texte obligatoire (1 500 caractères au plus).';
            }
            if ($kinds === []) {
                $err["items[$i].kinds"] = 'Cochez au moins un endroit où la proposer.';
            }
            $out[] = ['title' => $title, 'body' => $body, 'kinds' => $kinds];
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
