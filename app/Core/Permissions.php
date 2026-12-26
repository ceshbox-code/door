<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Матрица прав по ролям (ТЗ, раздел 9; дополнение 2.2, раздел 23.9). Единственный источник истины:
 * проверка выполняется на сервере в Guard при каждом запросе.
 * Права «_own» дополнительно требуют проверки владельца записи в самом сервисе.
 */
final class Permissions
{
    public const ALL = [
        'users.manage', 'work_types.manage', 'work_types.view', 'work_types.view_all', 'rates.manage', 'rates.view',
        'work.register', 'work.register_for_others', 'work.view_own', 'work.view_all', 'work.void', 'work.void_own', 'work.assign_manager', 'work.review', 'work.review_assigned',
        'doors.lookup', 'doors.view', 'doors.create', 'doors.grade',
        'photos.view', 'photos.delete',
        'finance.view_own', 'finance.view_all', 'finance.manage',
        'stats.view', 'reports.export', 'audit.view', 'settings.manage', 'backups.manage',
        'stock.view', 'prices.propose', 'prices.approve', 'sales.create', 'sales.void', 'sales.view_all',
        'modules.manage',
    ];

    /**
     * Решение заказчика: виды работ, расценки и финансовые операции (расчёты, выплаты, корректировки)
     * создаёт и изменяет только директор. Администратор их видит (work_types.view_all, rates.view,
     * finance.view_all), но не изменяет.
     * Приёмка выполненных работ (ТЗ 2.3): директор принимает любые (work.review), менеджер — только работы
     * с дверью, назначенные ему мастером (work.review_assigned). Администратор не принимает.
     * Склад и продажи (ТЗ 2.2): администратор только смотрит (stock.view, sales.view_all). Предлагать цены и продавать
     * может менеджер, утверждать цены и корректировать качество двери — директор.
     */
    public const OWNER_EXCLUDED = [
        'work_types.manage', 'rates.manage', 'finance.manage', 'work.review', 'work.review_assigned',
        'doors.grade', 'prices.propose', 'prices.approve', 'sales.create', 'sales.void',
        'work.void', 'work.void_own', 'work.assign_manager',
    ];

    private const MATRIX = [
        'master' => [
            'work.register', 'work.view_own', 'work.void_own', 'work_types.view', 'doors.lookup', 'finance.view_own',
        ],
        'director' => [
            'work.view_all', 'work.void', 'work.assign_manager', 'work.review', 'work_types.view', 'work_types.view_all', 'work_types.manage', 'rates.view', 'rates.manage', 'doors.view', 'doors.lookup', 'photos.view',
            'finance.view_all', 'finance.manage', 'stats.view', 'reports.export',
            'doors.grade', 'stock.view', 'prices.approve', 'sales.view_all',
        ],
        // Менеджер (ТЗ 2.2, 23.5; 2.3): склад, продажи и приёмка назначенных ему дверей. Намеренно НЕТ doors.view, photos.view и финансовых прав:
        // иначе он увидел бы исполнителей, расценки и суммы начислений.
        'manager' => [
            'stock.view', 'prices.propose', 'sales.create', 'sales.void', 'work.review_assigned',
        ],
    ];

    /** @return string[] */
    public static function forRole(string $role): array
    {
        $base = $role === 'owner'
            ? array_values(array_diff(self::ALL, self::OWNER_EXCLUDED))
            : (self::MATRIX[$role] ?? []);
        // Права, объявленные включёнными модулями. Реестр проверяет, что имя права начинается с имени модуля,
        // поэтому модуль не может выдать себе или роли право ядра (finance.manage и т. п.).
        if (ModuleRegistry::isBooted()) {
            $base = array_values(array_unique(array_merge($base, ModuleRegistry::grantsFor($role))));
        }
        return $base;
    }

    public static function can(string $role, string $permission): bool
    {
        return in_array($permission, self::forRole($role), true);
    }
}
