<?php
declare(strict_types=1);

namespace App\Helpers;

/** Градации качества дверей и правило определения местонахождения (ТЗ 2.2, 23.3). Чистые функции, без БД. */
final class DoorGrade
{
    public const COMMERCIAL  = 'commercial';
    public const RESTORED    = 'restored';
    public const SUBSTANDARD = 'substandard';
    public const GRADES      = [self::COMMERCIAL, self::RESTORED, self::SUBSTANDARD];

    public const LOC_PRODUCTION = 'production';
    public const LOC_MAIN       = 'main_warehouse';
    public const LOC_SMALL      = 'small_warehouse';
    public const LOC_SOLD       = 'sold';

    /** Название для интерфейса и отчётов. */
    public const NAMES = [
        self::COMMERCIAL  => 'Товарная',
        self::RESTORED    => 'Восстановленная',
        self::SUBSTANDARD => 'Некондиционная',
    ];

    /** Товарная — главный склад; восстановленная и некондиционная — малый склад. */
    public static function locationFor(string $grade): string
    {
        if (!in_array($grade, self::GRADES, true)) {
            throw new \InvalidArgumentException('Неизвестная градация: ' . $grade);
        }
        return $grade === self::COMMERCIAL ? self::LOC_MAIN : self::LOC_SMALL;
    }

    /** Значение из запроса -> допустимая градация или null. @param mixed $v */
    public static function normalize($v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $g = strtolower(trim($v));
        return in_array($g, self::GRADES, true) ? $g : null;
    }
}
