<?php
declare(strict_types=1);

namespace Modules\Notifications;

use App\Core\Database;

/** Уведомления и данные для их формирования (ТЗ 2.3). Записи уведомлений не редактируются, меняется только read_at и pushed_at. */
final class NotificationRepository
{
    public function insert(int $userId, string $type, string $title, string $body, string $link, ?string $entityType, ?int $entityId, string $nowUtc): int
    {
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO notifications (user_id, type, title, body, link, entity_type, entity_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$userId, $type, $title, $body, $link, $entityType, $entityId, $nowUtc]);
        return (int) $pdo->lastInsertId();
    }

    /** Активные пользователи указанных ролей. @return int[] */
    public function userIdsByRoles(array $roles): array
    {
        if (!$roles) {
            return [];
        }
        $in = implode(',', array_fill(0, count($roles), '?'));
        $st = Database::pdo()->prepare("SELECT id FROM users WHERE is_active = 1 AND role IN ({$in})");
        $st->execute(array_values($roles));
        return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Из списка — только активные пользователи. @param int[] $ids @return int[] */
    public function activeIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare("SELECT id FROM users WHERE is_active = 1 AND id IN ({$in})");
        $st->execute($ids);
        return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function workContext(int $recordId): ?array
    {
        $st = Database::pdo()->prepare(
            'SELECT wr.user_id, u.full_name, wr.total_amount, wt.name AS type_name, d.number AS door_number, wr.review_manager_id
             FROM work_records wr JOIN users u ON u.id = wr.user_id JOIN work_types wt ON wt.id = wr.work_type_id LEFT JOIN doors d ON d.id = wr.door_id
             WHERE wr.id = ?'
        );
        $st->execute([$recordId]);
        return $st->fetch() ?: null;
    }

    public function priceContext(int $priceId): ?array
    {
        $st = Database::pdo()->prepare(
            'SELECT p.price, p.proposed_by, u.full_name AS manager_name, d.number AS door_number
             FROM door_prices p JOIN doors d ON d.id = p.door_id JOIN users u ON u.id = p.proposed_by WHERE p.id = ?'
        );
        $st->execute([$priceId]);
        return $st->fetch() ?: null;
    }

    public function saleContext(int $saleId): ?array
    {
        $st = Database::pdo()->prepare(
            'SELECT s.sale_price, u.full_name AS seller_name, d.number AS door_number
             FROM door_sales s JOIN doors d ON d.id = s.door_id JOIN users u ON u.id = s.sold_by WHERE s.id = ?'
        );
        $st->execute([$saleId]);
        return $st->fetch() ?: null;
    }

    public function paymentContext(int $paymentId): ?array
    {
        $st = Database::pdo()->prepare('SELECT user_id, amount FROM payments WHERE id = ?');
        $st->execute([$paymentId]);
        return $st->fetch() ?: null;
    }

    public function search(int $userId, bool $unreadOnly, int $limit, int $offset): array
    {
        $w = 'user_id = ?' . ($unreadOnly ? ' AND read_at IS NULL' : '');
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE {$w}");
        $st->execute([$userId]);
        $total = (int) $st->fetchColumn();
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $st = $pdo->prepare("SELECT id, type, title, body, link, created_at, read_at FROM notifications WHERE {$w} ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}");
        $st->execute([$userId]);
        return [$st->fetchAll(), $total];
    }

    public function unreadCount(int $userId): int
    {
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
        $st->execute([$userId]);
        return (int) $st->fetchColumn();
    }

    /** Отметить прочитанным (только своё уведомление). @return bool true, если уведомление найдено */
    public function markRead(int $userId, int $id, string $nowUtc): bool
    {
        $pdo = Database::pdo();
        $pdo->prepare('UPDATE notifications SET read_at = ? WHERE id = ? AND user_id = ? AND read_at IS NULL')->execute([$nowUtc, $id, $userId]);
        $st = $pdo->prepare('SELECT 1 FROM notifications WHERE id = ? AND user_id = ?');
        $st->execute([$id, $userId]);
        return (bool) $st->fetchColumn();
    }

    public function markAllRead(int $userId, string $nowUtc): int
    {
        $st = Database::pdo()->prepare('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL');
        $st->execute([$nowUtc, $userId]);
        return $st->rowCount();
    }

    /** Ещё не отправленные push (после подтверждения транзакции). Несуществующие (откат) просто не вернутся. @param int[] $ids */
    public function unpushedByIds(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare("SELECT id, user_id, title, body, link FROM notifications WHERE pushed_at IS NULL AND id IN ({$in}) ORDER BY id");
        $st->execute(array_values($ids));
        return $st->fetchAll();
    }

    /** @param int[] $ids */
    public function markPushed(array $ids, string $nowUtc): void
    {
        if (!$ids) {
            return;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        Database::pdo()->prepare("UPDATE notifications SET pushed_at = ? WHERE pushed_at IS NULL AND id IN ({$in})")->execute(array_merge([$nowUtc], array_values($ids)));
    }
}
