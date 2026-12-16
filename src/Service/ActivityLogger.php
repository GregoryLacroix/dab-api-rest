<?php

namespace App\Service;

use App\Entity\ActivityLog;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Écrit dans le journal d'activité du back-office (table activity_log).
 * Écriture directe en base, hors de l'EntityManager : une ligne de journal ne doit jamais enregistrer par accident
 * autre chose, ni faire échouer l'action elle-même (une erreur ici est seulement signalée dans les logs).
 */
final class ActivityLogger
{
    public function __construct(
        private readonly Connection $db,
        private readonly RequestStack $requests,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function log(string $action, ?User $user, ?string $email = null, ?string $target = null, array $details = []): void
    {
        if (!isset(ActivityLog::ACTIONS[$action])) {
            return;
        }
        try {
            $this->db->insert('activity_log', [
                'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                'user_id' => $user?->getId(),
                'user_email' => mb_substr((string) ($user?->getEmail() ?? $email ?? '?'), 0, 180),
                'action' => $action,
                'target' => $target === null || $target === '' ? null : mb_substr($target, 0, 160),
                'details' => $details === [] ? null : json_encode($details, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
                'ip' => mb_substr((string) $this->requests->getMainRequest()?->getClientIp(), 0, 45) ?: null,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Journal d’activité : écriture impossible ('.$e->getMessage().')', ['action' => $action]);
        }
    }

    /** Connexion réussie (mot de passe, double authentification ou Google/Facebook) : notée pour les administrateurs seulement. */
    public function login(User $user, string $method): void
    {
        if ($user->isAdmin()) {
            $this->log('admin_login', $user, null, null, ['method' => $method]);
        }
    }
}
