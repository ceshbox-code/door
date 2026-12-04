<?php
declare(strict_types=1);

namespace App\Helpers;

/**
 * Состояние цены двери для списка «Малый склад» (ТЗ 2.2, 23.11). Чистая функция, без БД.
 * Приоритет: на утверждении -> утверждена -> отклонена (только если последняя цена двери отклонена) -> нет цены.
 */
final class PriceState
{
    public const NONE = 'none';
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    public const NAMES = [
        self::NONE     => 'Нет цены',
        self::PENDING  => 'На утверждении',
        self::APPROVED => 'Утверждена',
        self::REJECTED => 'Отклонена',
    ];

    /**
     * @param array{approved_price_id?:mixed,pending_price_id?:mixed,latest_status?:mixed} $row
     */
    public static function resolve(array $row): string
    {
        if (($row['pending_price_id'] ?? null) !== null) {
            return self::PENDING;
        }
        if (($row['approved_price_id'] ?? null) !== null) {
            return self::APPROVED;
        }
        if (($row['latest_status'] ?? null) === 'rejected') {
            return self::REJECTED;
        }
        return self::NONE;
    }

    public static function isValid(string $state): bool
    {
        return isset(self::NAMES[$state]);
    }

    /** Продать можно только при утверждённой цене и нахождении на малом складе. */
    public static function canSell(string $location, bool $hasApproved): bool
    {
        return $location === DoorGrade::LOC_SMALL && $hasApproved;
    }
}
