<?php
declare(strict_types=1);

namespace Modules\Warehouse;

use App\Core\Database;

/**
 * Цены на двери малого склада (ТЗ 2.2, 23.6). Записи не удаляются и не редактируются: меняется только статус.
 * Методы изменения вызывать внутри транзакции после блокировки двери (порядок блокировок: работа -> дверь -> цены).
 */
final class DoorPriceRepository
{
    private const SELECT = 'SELECT p.id, p.door_id, p.price, p.status, p.proposed_by, p.proposed_at, p.reviewed_by, p.reviewed_at, p.reject_reason,
                                   d.number AS door_number, d.grade AS door_grade, d.location AS door_location,
                                   pb.full_name AS proposed_by_name, rb.full_name AS reviewed_by_name
                            FROM door_prices p
                            JOIN doors d ON d.id = p.door_id
                            JOIN users pb ON pb.id = p.proposed_by
                            LEFT JOIN users rb ON rb.id = p.reviewed_by';

    public function insert(int $doorId, string $price, int $by, string $atUtc): int
    {
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO door_prices (door_id, price, status, proposed_by, proposed_at) VALUES (?, ?, \'pending\', ?, ?)')
            ->execute([$doorId, $price, $by, $atUtc]);
        return (int) $pdo->lastInsertId();
    }

    public function findDetailed(int $id): ?array
    {
        $st = Database::pdo()->prepare(self::SELECT . ' WHERE p.id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Строка цены с блокировкой (без join, чтобы не блокировать чужие таблицы). */
    public function lock(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM door_prices WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Действующая утверждённая цена двери с блокировкой. */
    public function lockApprovedForDoor(int $doorId): ?array
    {
        $st = Database::pdo()->prepare("SELECT * FROM door_prices WHERE door_id = ? AND status = 'approved' FOR UPDATE");
        $st->execute([$doorId]);
        return $st->fetch() ?: null;
    }

    /** Прежняя утверждённая цена -> superseded. Вызывать до утверждения новой (уникальный индекс одной утверждённой). @return int[] */
    public function supersedeApproved(int $doorId, string $atUtc): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id FROM door_prices WHERE door_id = ? AND status = 'approved' ORDER BY id FOR UPDATE");
        $st->execute([$doorId]);
        $ids = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
        if ($ids) {
            $pdo->prepare("UPDATE door_prices SET status = 'superseded', reviewed_at = COALESCE(reviewed_at, ?) WHERE door_id = ? AND status = 'approved'")
                ->execute([$atUtc, $doorId]);
        }
        return $ids;
    }

    public function markApproved(int $id, int $by, string $atUtc): bool
    {
        $st = Database::pdo()->prepare("UPDATE door_prices SET status = 'approved', reviewed_by = ?, reviewed_at = ? WHERE id = ? AND status = 'pending'");
        $st->execute([$by, $atUtc, $id]);
        return $st->rowCount() === 1;
    }

    public function markRejected(int $id, int $by, string $atUtc, string $reason): bool
    {
        $st = Database::pdo()->prepare("UPDATE door_prices SET status = 'rejected', reviewed_by = ?, reviewed_at = ?, reject_reason = ? WHERE id = ? AND status = 'pending'");
        $st->execute([$by, $atUtc, $reason, $id]);
        return $st->rowCount() === 1;
    }

    public function countPending(): int
    {
        return (int) Database::pdo()->query("SELECT COUNT(*) FROM door_prices WHERE status = 'pending'")->fetchColumn();
    }

    /**
     * @param array{status:?string,door_number:?string,small_only:bool} $f
     * @return array{0:array,1:int}
     */
    public function search(array $f, int $limit, int $offset): array
    {
        $where = [];
        $args = [];
        if ($f['status'] !== null) {
            $where[] = 'p.status = ?';
            $args[] = $f['status'];
        }
        if ($f['door_number'] !== null) {
            $where[] = 'd.number LIKE ?';
            $args[] = '%' . addcslashes($f['door_number'], '%_\\') . '%';
        }
        if ($f['small_only']) {
            $where[] = "d.location = 'small_warehouse'";
        }
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT COUNT(*) FROM door_prices p JOIN doors d ON d.id = p.door_id' . $w);
        $st->execute($args);
        $total = (int) $st->fetchColumn();
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $st = $pdo->prepare(self::SELECT . $w . " ORDER BY p.id DESC LIMIT {$limit} OFFSET {$offset}");
        $st->execute($args);
        return [$st->fetchAll(), $total];
    }

    /** История цен одной двери, новые сверху. */
    public function historyForDoor(int $doorId): array
    {
        $st = Database::pdo()->prepare(self::SELECT . ' WHERE p.door_id = ? ORDER BY p.id DESC');
        $st->execute([$doorId]);
        return $st->fetchAll();
    }
}
