<?php

namespace App\Controller;

use App\Entity\CustomerNote;
use App\Repository\CustomerNoteRepository;
use App\Service\ValidationFailedException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Note privée sur un client, rattachée à son adresse e-mail (fiche client, détail d'une commande)
#[IsGranted('ROLE_ADMIN')]
final class AdminCustomerNoteController extends ApiController
{
    public function __construct(private readonly CustomerNoteRepository $notes, private readonly EntityManagerInterface $em)
    {
    }

    // { email, note } : note vide = supprimée
    #[Route('/api/admin/customer-notes', name: 'api_admin_customer_note', methods: ['PUT'])]
    public function save(Request $request): JsonResponse
    {
        $data = $this->body($request);
        $email = \is_string($data['email'] ?? null) ? CustomerNote::normalize($data['email']) : '';
        $text = $data['note'] ?? '';
        $errors = [];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
            $errors['email'] = 'Adresse e-mail invalide.';
        }
        if (!\is_string($text) || mb_strlen($text) > 2000) {
            $errors['note'] = 'Note de 2 000 caractères au plus.';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }

        $note = $this->notes->findByEmail($email);
        if (trim($text) === '') {
            if ($note !== null) {
                $this->em->remove($note);
                $this->em->flush();
            }

            return new JsonResponse(['email' => $email, 'note' => null]);
        }
        if ($note === null) {
            $note = new CustomerNote($email);
            $this->em->persist($note);
        }
        $note->setNote($text);
        $this->em->flush();

        return new JsonResponse(['email' => $email, 'note' => $note->getNote()]);
    }
}
