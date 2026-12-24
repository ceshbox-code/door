<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/** Очередь приёмки работ (ТЗ 2.1): только чтение, ничего не изменяет. */
final class ReviewQueueRepository
{
    /**
     * Сколько действующих (не аннулированных) работ ждёт приёмки. $managerId — только назначенные этому менеджеру.
     * Условие совпадает со списком «Выполненные работы» при status=active и review_status=pending;
     * использует индекс idx_wr_review (review_status, completed_at).
     */
    /** Исполнители работ, назначенных менеджеру: только id и ФИО. @return array<int,array{id:int,full_name:string}> */
    public function mastersOfManager(int $managerId): array
    {
        $st = Database::pdo()->prepare(
            'SELECT DISTINCT u.id, u.full_name FROM work_records wr JOIN users u ON u.id = wr.user_id
             WHERE wr.review_manager_id = ? AND wr.door_id IS NOT NULL AND wr.voided_at IS NULL
             ORDER BY u.full_name, u.id'
        );
        $st->execute([$managerId]);
        return array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'full_name' => $r['full_name']], $st->fetchAll());
    }

    public function countPending(?int $managerId = null): int
    {
        $sql = "SELECT COUNT(*) FROM work_records WHERE review_status = 'pending' AND voided_at IS NULL";
        if ($managerId !== null) {
            $sql .= ' AND review_manager_id = ? AND door_id IS NOT NULL';
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($managerId === null ? [] : [$managerId]);
        return (int) $st->fetchColumn();
    }
}
