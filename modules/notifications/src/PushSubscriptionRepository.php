<?php
declare(strict_types=1);

namespace Modules\Notifications;

use App\Core\Database;
use PDOException;

/** Подписки устройств на push и ключи VAPID сервера (ТЗ 2.3). */
final class PushSubscriptionRepository
{
    /** Добавляет подписку или переназначает её текущему пользователю (общее устройство). */
    public function upsert(int $userId, string $endpoint, string $p256dh, string $auth, ?string $userAgent, string $nowUtc): void
    {
        Database::pdo()->prepare(
            'INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth, user_agent, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth),
                                     user_agent = VALUES(user_agent), failures = 0'
        )->execute([$userId, $endpoint, hash('sha256', $endpoint), $p256dh, $auth, $userAgent, $nowUtc]);
    }

    /** @return bool true, если подписка этого пользователя была удалена */
    public function deleteForUser(int $userId, string $endpoint): bool
    {
        $st = Database::pdo()->prepare('DELETE FROM push_subscriptions WHERE endpoint_hash = ? AND user_id = ?');
        $st->execute([hash('sha256', $endpoint), $userId]);
        return $st->rowCount() > 0;
    }

    public function deleteById(int $id): void
    {
        Database::pdo()->prepare('DELETE FROM push_subscriptions WHERE id = ?')->execute([$id]);
    }

    /** @return array<int,array> */
    public function forUser(int $userId): array
    {
        $st = Database::pdo()->prepare('SELECT id, endpoint, p256dh, auth, user_agent FROM push_subscriptions WHERE user_id = ? ORDER BY id');
        $st->execute([$userId]);
        return $st->fetchAll();
    }

    public function markSuccess(int $id, string $nowUtc): void
    {
        Database::pdo()->prepare('UPDATE push_subscriptions SET last_success_at = ?, failures = 0 WHERE id = ?')->execute([$nowUtc, $id]);
    }

    /** Увеличивает счётчик подряд идущих сбоев и возвращает новое значение. */
    public function addFailure(int $id): int
    {
        $pdo = Database::pdo();
        $pdo->prepare('UPDATE push_subscriptions SET failures = failures + 1 WHERE id = ?')->execute([$id]);
        $st = $pdo->prepare('SELECT failures FROM push_subscriptions WHERE id = ?');
        $st->execute([$id]);
        return (int) $st->fetchColumn();
    }

    public function vapid(): ?array
    {
        $st = Database::pdo()->query('SELECT public_key, private_pem FROM push_vapid WHERE id = 1');
        return $st->fetch() ?: null;
    }

    /** Сохраняет ключи только если их ещё нет (две одновременные попытки не перезапишут друг друга). */
    public function saveVapidIfMissing(string $publicKey, string $privatePem, string $nowUtc): void
    {
        try {
            Database::pdo()->prepare('INSERT INTO push_vapid (id, public_key, private_pem, created_at) VALUES (1, ?, ?, ?)')->execute([$publicKey, $privatePem, $nowUtc]);
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
        }
    }
}
