<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/** Только чтение: данные для отчётов и показателей по складам и продажам (ТЗ 2.2, 23.12). Ничего не изменяет. */
final class SalesReportRepository
{
    /**
     * Двери по складам с ценами (текущее состояние на момент запроса).
     * @param string[] $locations
     */
    public function stockRows(array $locations, ?string $grade, ?int $doorId, int $limit): array
    {
        if (!$locations) {
            return [];
        }
        $in = implode(',', array_fill(0, count($locations), '?'));
        $args = $locations;
        $where = "d.location IN ({$in})";
        if ($grade !== null) {
            $where .= ' AND d.grade = ?';
            $args[] = $grade;
        }
        if ($doorId !== null) {
            $where .= ' AND d.id = ?';
            $args[] = $doorId;
        }
        $limit = max(1, $limit);
        $st = Database::pdo()->prepare(
            "SELECT d.id, d.number, d.grade, d.location, d.grade_set_at,
                    pa.id AS approved_price_id, pa.price AS approved_price, pp.id AS pending_price_id, pp.price AS pending_price,
                    pl.status AS latest_status
             FROM doors d
             LEFT JOIN door_prices pa ON pa.approved_door_id = d.id
             LEFT JOIN door_prices pp ON pp.pending_door_id = d.id
             LEFT JOIN door_prices pl ON pl.id = (SELECT MAX(x.id) FROM door_prices x WHERE x.door_id = d.id)
             WHERE {$where}
             ORDER BY FIELD(d.location, 'main_warehouse', 'small_warehouse', 'sold', 'production'), d.grade, d.number
             LIMIT {$limit}"
        );
        $st->execute($args);
        return $st->fetchAll();
    }

    /** Остатки по складам и качеству: количество, сколько дверей с утверждённой ценой и сумма этих цен. */
    public function stockSummary(): array
    {
        return Database::pdo()->query(
            "SELECT d.location, d.grade, COUNT(*) AS cnt, COUNT(pa.id) AS priced, COALESCE(SUM(pa.price), 0) AS approved_sum
             FROM doors d LEFT JOIN door_prices pa ON pa.approved_door_id = d.id
             GROUP BY d.location, d.grade
             ORDER BY FIELD(d.location, 'main_warehouse', 'small_warehouse', 'sold', 'production'), d.grade"
        )->fetchAll();
    }

    /**
     * Итоги по действующим продажам за период: всего, по качеству, по менеджерам, по способам оплаты; отменённых — отдельно.
     * @param array{from_utc:?string,to_utc:?string,grade:?string,seller_id:?int,door_id:?int} $f
     * @return array{count:int,revenue:string,voided:int,by_grade:array,by_manager:array,by_payment:array}
     */
    public function salesBreakdown(array $f): array
    {
        $where = [];
        $args = [];
        if ($f['from_utc'] !== null) { $where[] = 's.created_at >= ?'; $args[] = $f['from_utc']; }
        if ($f['to_utc'] !== null)   { $where[] = 's.created_at < ?';  $args[] = $f['to_utc']; }
        if ($f['grade'] !== null)    { $where[] = 'd.grade = ?';       $args[] = $f['grade']; }
        if ($f['seller_id'] !== null){ $where[] = 's.sold_by = ?';     $args[] = $f['seller_id']; }
        if ($f['door_id'] !== null)  { $where[] = 's.door_id = ?';     $args[] = $f['door_id']; }
        $base = $where ? implode(' AND ', $where) . ' AND ' : '';
        $pdo = Database::pdo();

        $st = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(s.sale_price), 0) AS revenue FROM door_sales s JOIN doors d ON d.id = s.door_id WHERE {$base}s.voided_at IS NULL");
        $st->execute($args);
        $tot = $st->fetch();

        $st = $pdo->prepare("SELECT COUNT(*) FROM door_sales s JOIN doors d ON d.id = s.door_id WHERE {$base}s.voided_at IS NOT NULL");
        $st->execute($args);
        $voided = (int) $st->fetchColumn();

        $st = $pdo->prepare("SELECT d.grade AS k, COUNT(*) AS cnt, SUM(s.sale_price) AS revenue FROM door_sales s JOIN doors d ON d.id = s.door_id WHERE {$base}s.voided_at IS NULL GROUP BY d.grade ORDER BY d.grade");
        $st->execute($args);
        $byGrade = $st->fetchAll();

        $st = $pdo->prepare("SELECT u.id AS id, u.full_name AS k, COUNT(*) AS cnt, SUM(s.sale_price) AS revenue FROM door_sales s JOIN doors d ON d.id = s.door_id JOIN users u ON u.id = s.sold_by WHERE {$base}s.voided_at IS NULL GROUP BY u.id, u.full_name ORDER BY revenue DESC, u.full_name");
        $st->execute($args);
        $byManager = $st->fetchAll();

        $st = $pdo->prepare("SELECT s.payment_method AS k, COUNT(*) AS cnt, SUM(s.sale_price) AS revenue FROM door_sales s JOIN doors d ON d.id = s.door_id WHERE {$base}s.voided_at IS NULL GROUP BY s.payment_method ORDER BY s.payment_method");
        $st->execute($args);
        $byPayment = $st->fetchAll();

        return ['count' => (int) $tot['cnt'], 'revenue' => bcadd((string) $tot['revenue'], '0', 2), 'voided' => $voided,
            'by_grade' => $byGrade, 'by_manager' => $byManager, 'by_payment' => $byPayment];
    }

    /** Менеджеры для фильтров: активные и те, у кого есть продажи. */
    public function managers(): array
    {
        return Database::pdo()->query(
            "SELECT u.id, u.full_name FROM users u
             WHERE u.role = 'manager' OR EXISTS (SELECT 1 FROM door_sales s WHERE s.sold_by = u.id)
             ORDER BY u.full_name"
        )->fetchAll();
    }
}
