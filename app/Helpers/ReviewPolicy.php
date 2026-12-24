<?php
declare(strict_types=1);

namespace App\Helpers;

/** Кто принимает работу (ТЗ 2.3). Чистая логика без БД. */
final class ReviewPolicy
{
    /**
     * @param bool $reviewAll      право work.review (директор): любая работа
     * @param bool $reviewAssigned право work.review_assigned (менеджер): только назначенные ему работы с дверью
     */
    public static function canReview(bool $reviewAll, bool $reviewAssigned, int $actorId, ?int $doorId, ?int $managerId): bool
    {
        if ($reviewAll) {
            return true;
        }
        return $reviewAssigned && $doorId !== null && $managerId === $actorId;
    }

    /**
     * Какого менеджера записать в работу. NULL — принимает директор.
     * Выбранный, но уже отключённый менеджер не заменяется другим: работа уходит директору.
     * Без выбора подставляется только единственный активный менеджер.
     *
     * @param int[] $activeIds
     */
    public static function pickManager(array $activeIds, ?int $requested, ?int $doorId): ?int
    {
        if ($doorId === null) {
            return null;
        }
        if ($requested !== null) {
            return in_array($requested, $activeIds, true) ? $requested : null;
        }
        return count($activeIds) === 1 ? $activeIds[0] : null;
    }
}
