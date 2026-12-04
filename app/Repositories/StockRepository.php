<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/** Чтение остатков по складам и карточки двери склада (ТЗ 2.2, 23.10). Только чтение, ничего не изменяет. */
final class StockRepository
{
    /**
     * Двери по местонахождению и качеству с состоянием цены.
     * Соединения по сгенерированным столбцам с UNIQUE дают не более одной строки на дверь.
     *
     * @param array{location:string,grade:?string,q:?string,price_state:?string} $f
     * @return array{0:array,1:int}
     */
    public function search(array $f, int $limit, int $offset): array
    {
        $join = " LEFT JOIN door_prices pa ON pa.approved_door_id = d.id
                  LEFT JOIN door_prices pp ON pp.pending_door_id = d.id
                  LEFT JOIN door_prices pl ON pl.id = (SELECT MAX(x.id) FROM door_prices x WHERE x.door_id = d.id)";
        $where = ['d.location = ?'];
        $args = [$f['location']];
        if ($f['grade'] !== null) {
            $where[] = 'd.grade = ?';
            $args[] = $f['grade'];
        }
        if ($f['q'] !== null) {
            $where[] = 'd.number LIKE ?';
            $args[] = '%' . addcslashes($f['q'], '%_\\') . '%';
        }
        switch ($f['price_state']) {
            case 'pending':
                $where[] = 'pp.id IS NOT NULL';
                break;
            case 'approved':
                $where[] = 'pp.id IS NULL AND pa.id IS NOT NULL';
                break;
            case 'rejected':
                $where[] = "pp.id IS NULL AND pa.id IS NULL AND pl.status = 'rejected'";
                break;
            case 'none':
                $where[] = "pp.id IS NULL AND pa.id IS NULL AND (pl.id IS NULL OR pl.status <> 'rejected')";
                break;
        }
        $w = ' WHERE ' . implode(' AND ', $where);
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT COUNT(*) FROM doors d' . $join . $w);
        $st->execute($args);
        $total = (int) $st->fetchColumn();

        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $st = $pdo->prepare(
            "SELECT d.id, d.number, d.grade, d.location, d.grade_set_at,
                    pa.id AS approved_price_id, pa.price AS approved_price,
                    pp.id AS pending_price_id, pp.price AS pending_price,
                    pl.status AS latest_status, pl.price AS latest_price, pl.reject_reason AS latest_reject_reason
             FROM doors d{$join}{$w} ORDER BY d.id DESC LIMIT {$limit} OFFSET {$offset}"
        );
        $st->execute($args);
        return [$st->fetchAll(), $total];
    }

    /**
     * Количество дверей по местонахождению и качеству.
     * @return array<int,array{location:string,grade:?string,cnt:int}>
     */
    public function counts(bool $smallOnly): array
    {
        $sql = 'SELECT location, grade, COUNT(*) AS cnt FROM doors' . ($smallOnly ? " WHERE location = 'small_warehouse'" : '') . ' GROUP BY location, grade';
        return Database::pdo()->query($sql)->fetchAll();
    }

    /** Дверь с текущими ценами (для карточки). */
    public function doorWithPrices(int $id): ?array
    {
        $st = Database::pdo()->prepare(
            "SELECT d.id, d.number, d.grade, d.location, d.grade_set_at,
                    pa.id AS approved_price_id, pa.price AS approved_price,
                    pp.id AS pending_price_id, pp.price AS pending_price,
                    pl.status AS latest_status, pl.price AS latest_price, pl.reject_reason AS latest_reject_reason
             FROM doors d
             LEFT JOIN door_prices pa ON pa.approved_door_id = d.id
             LEFT JOIN door_prices pp ON pp.pending_door_id = d.id
             LEFT JOIN door_prices pl ON pl.id = (SELECT MAX(x.id) FROM door_prices x WHERE x.door_id = d.id)
             WHERE d.id = ?"
        );
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Перемещения двери (имена сотрудников подтягиваются только для ролей, которым они разрешены). */
    public function movements(int $doorId): array
    {
        $st = Database::pdo()->prepare(
            'SELECT m.id, m.from_location, m.to_location, m.from_grade, m.to_grade, m.source, m.reason, m.created_at, u.full_name AS created_by_name
             FROM door_movements m JOIN users u ON u.id = m.created_by WHERE m.door_id = ? ORDER BY m.id DESC'
        );
        $st->execute([$doorId]);
        return $st->fetchAll();
    }

    /** Фотографии действующих (не аннулированных) работ по двери. Без исполнителей. */
    public function photos(int $doorId): array
    {
        $st = Database::pdo()->prepare(
            'SELECT p.id, p.created_at, wt.name AS work_type_name
             FROM photos p
             JOIN work_records wr ON wr.id = p.work_record_id
             JOIN work_types wt ON wt.id = wr.work_type_id
             WHERE wr.door_id = ? AND wr.voided_at IS NULL AND p.deleted_at IS NULL ORDER BY p.id'
        );
        $st->execute([$doorId]);
        return $st->fetchAll();
    }

    /** Действующая продажа двери (для директора и администратора). */
    public function activeSale(int $doorId): ?array
    {
        $st = Database::pdo()->prepare(
            'SELECT s.id, s.sale_price, s.buyer, s.payment_method, s.created_at, u.full_name AS seller_name
             FROM door_sales s JOIN users u ON u.id = s.sold_by WHERE s.active_unique_door_id = ?'
        );
        $st->execute([$doorId]);
        return $st->fetch() ?: null;
    }

    /** Фотография принадлежит действующей работе по двери, которая сейчас на малом складе (доступ менеджера, ТЗ 23.10). */
    public function photoOnSmallWarehouse(int $photoId): bool
    {
        $st = Database::pdo()->prepare(
            "SELECT 1 FROM photos p
             JOIN work_records wr ON wr.id = p.work_record_id
             JOIN doors d ON d.id = wr.door_id
             WHERE p.id = ? AND p.deleted_at IS NULL AND wr.voided_at IS NULL AND d.location = 'small_warehouse'"
        );
        $st->execute([$photoId]);
        return (bool) $st->fetchColumn();
    }
}
