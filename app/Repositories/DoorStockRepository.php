<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/** Качество и местонахождение дверей, журнал перемещений, системная отмена цен (ТЗ 2.2, 23.4). Вызывать внутри транзакции. */
final class DoorStockRepository
{
    /** Дверь с блокировкой строки (порядок блокировок: работа → дверь → цены). */
    public function lockDoor(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM doors WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function updateDoorGrade(int $id, string $grade, string $location, int $by, string $atUtc): void
    {
        Database::pdo()->prepare('UPDATE doors SET grade = ?, location = ?, grade_set_by = ?, grade_set_at = ? WHERE id = ?')
            ->execute([$grade, $location, $by, $atUtc, $id]);
    }

    /** @param array{door_id:int,from_location:string,to_location:string,from_grade:?string,to_grade:?string,source:string,work_record_id:?int,reason:?string,created_by:int,created_at:string} $m */
    public function insertMovement(array $m): int
    {
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO door_movements (door_id, from_location, to_location, from_grade, to_grade, source, work_record_id, reason, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $m['door_id'], $m['from_location'], $m['to_location'], $m['from_grade'], $m['to_grade'],
            $m['source'], $m['work_record_id'], $m['reason'], $m['created_by'], $m['created_at'],
        ]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * Цены двери «на утверждении» и «утверждена» получают статус cancelled (ТЗ 23.4 п.7). Записи не удаляются.
     * Сначала блокируются строки цен, затем меняются.
     *
     * @return array<int,array{id:int,status:string}> отменённые цены с прежним статусом
     */
    public function cancelOpenPrices(int $doorId, string $reason, string $atUtc): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, status FROM door_prices WHERE door_id = ? AND status IN ('pending', 'approved') ORDER BY id FOR UPDATE");
        $st->execute([$doorId]);
        $rows = $st->fetchAll();
        $upd = $pdo->prepare("UPDATE door_prices SET status = 'cancelled', reviewed_at = ?, reject_reason = ? WHERE id = ?");
        $out = [];
        foreach ($rows as $r) {
            $upd->execute([$atUtc, $reason, (int) $r['id']]);
            $out[] = ['id' => (int) $r['id'], 'status' => (string) $r['status']];
        }
        return $out;
    }

    public function typeRequiresGrade(int $workTypeId): bool
    {
        $st = Database::pdo()->prepare('SELECT requires_grade FROM work_types WHERE id = ?');
        $st->execute([$workTypeId]);
        return (int) $st->fetchColumn() === 1;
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
