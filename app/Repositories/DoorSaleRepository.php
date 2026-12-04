<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/** Продажи дверей (ТЗ 2.2, 23.7). Записи не удаляются: отмена — отметка voided_*. Вызывать внутри транзакции после блокировки двери. */
final class DoorSaleRepository
{
    private const SELECT = 'SELECT s.id, s.door_id, s.price_id, s.sale_price, s.buyer, s.payment_method, s.comment, s.sold_by, s.created_at,
                                   s.voided_at, s.voided_by, s.void_reason,
                                   d.number AS door_number, d.grade AS door_grade,
                                   u.full_name AS seller_name, vb.full_name AS voided_by_name
                            FROM door_sales s
                            JOIN doors d ON d.id = s.door_id
                            JOIN users u ON u.id = s.sold_by
                            LEFT JOIN users vb ON vb.id = s.voided_by';

    /** @param array{door_id:int,price_id:int,sale_price:string,buyer:?string,payment_method:string,comment:?string,sold_by:int,created_at:string} $d */
    public function insert(array $d): int
    {
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO door_sales (door_id, price_id, sale_price, buyer, payment_method, comment, sold_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$d['door_id'], $d['price_id'], $d['sale_price'], $d['buyer'], $d['payment_method'], $d['comment'], $d['sold_by'], $d['created_at']]);
        return (int) $pdo->lastInsertId();
    }

    public function findDetailed(int $id): ?array
    {
        $st = Database::pdo()->prepare(self::SELECT . ' WHERE s.id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Строка продажи с блокировкой (без join). */
    public function lock(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM door_sales WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Без блокировки: нужен только door_id, чтобы затем заблокировать дверь в правильном порядке. */
    public function find(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM door_sales WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function markVoided(int $id, int $by, string $atUtc, string $reason): bool
    {
        $st = Database::pdo()->prepare('UPDATE door_sales SET voided_at = ?, voided_by = ?, void_reason = ? WHERE id = ? AND voided_at IS NULL');
        $st->execute([$atUtc, $by, $reason, $id]);
        return $st->rowCount() === 1;
    }

    /** Только местонахождение: качество и сведения об оценке при продаже и её отмене не меняются. */
    public function setDoorLocation(int $doorId, string $location): void
    {
        Database::pdo()->prepare('UPDATE doors SET location = ? WHERE id = ?')->execute([$location, $doorId]);
    }

    /**
     * Перемещение, связанное с продажей (источник sale / sale_void). Отдельно от DoorStockRepository::insertMovement,
     * который не знает о sale_id и остаётся без изменений.
     *
     * @param array{door_id:int,from_location:string,to_location:string,from_grade:?string,to_grade:?string,source:string,sale_id:int,reason:?string,created_by:int,created_at:string} $m
     */
    public function insertMovement(array $m): int
    {
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO door_movements (door_id, from_location, to_location, from_grade, to_grade, source, sale_id, reason, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $m['door_id'], $m['from_location'], $m['to_location'], $m['from_grade'], $m['to_grade'],
            $m['source'], $m['sale_id'], $m['reason'], $m['created_by'], $m['created_at'],
        ]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * @param array{from_utc:?string,to_utc:?string,grade:?string,seller_id:?int,status:string,door_number:?string} $f
     * @return array{0:array,1:int,2:array{count:int,revenue:string}}
     */
    public function search(array $f, int $limit, int $offset): array
    {
        $where = [];
        $args = [];
        if ($f['from_utc'] !== null) {
            $where[] = 's.created_at >= ?';
            $args[] = $f['from_utc'];
        }
        if ($f['to_utc'] !== null) {
            $where[] = 's.created_at < ?';
            $args[] = $f['to_utc'];
        }
        if ($f['grade'] !== null) {
            $where[] = 'd.grade = ?';
            $args[] = $f['grade'];
        }
        if ($f['seller_id'] !== null) {
            $where[] = 's.sold_by = ?';
            $args[] = $f['seller_id'];
        }
        if ($f['door_number'] !== null) {
            $where[] = 'd.number LIKE ?';
            $args[] = '%' . addcslashes($f['door_number'], '%_\\') . '%';
        }
        $base = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $pdo = Database::pdo();

        // Итог выручки — по действующим продажам с теми же фильтрами, независимо от фильтра статуса.
        $sum = $pdo->prepare(
            'SELECT COUNT(*) AS cnt, COALESCE(SUM(s.sale_price), 0) AS revenue FROM door_sales s JOIN doors d ON d.id = s.door_id'
            . ($base === '' ? ' WHERE s.voided_at IS NULL' : $base . ' AND s.voided_at IS NULL')
        );
        $sum->execute($args);
        $s = $sum->fetch();

        if ($f['status'] === 'active') {
            $where[] = 's.voided_at IS NULL';
        } elseif ($f['status'] === 'voided') {
            $where[] = 's.voided_at IS NOT NULL';
        }
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $st = $pdo->prepare('SELECT COUNT(*) FROM door_sales s JOIN doors d ON d.id = s.door_id' . $w);
        $st->execute($args);
        $total = (int) $st->fetchColumn();

        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $st = $pdo->prepare(self::SELECT . $w . " ORDER BY s.id DESC LIMIT {$limit} OFFSET {$offset}");
        $st->execute($args);
        return [$st->fetchAll(), $total, ['count' => (int) $s['cnt'], 'revenue' => bcadd((string) $s['revenue'], '0', 2)]];
    }
}
