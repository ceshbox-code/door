<?php
declare(strict_types=1);

namespace App\Core;

use Throwable;

/**
 * События ядра для модулей. Ядро сообщает о событии, а включённые модули, которые на него подписаны (module.json, раздел events),
 * реагируют. Ядро не знает, есть ли подписчики: если модуль выключен или удалён, событие просто никому не передаётся.
 * Слушатели вызываются синхронно, в той же транзакции, что и операция, породившая событие. Сбой слушателя
 * записывается в журнал и основную операцию НЕ прерывает.
 *
 * Доступные события:
 *   audit.logged (?int $userId, string $action, string $entityType, ?int $entityId, ?array $new, ?string $reason) —
 *   после записи в журнал аудита (AuditService::log).
 */
final class Events
{
    /** @var array<string,array<int,array{0:string,1:callable}>> событие => [[модуль, слушатель], ...] */
    private static array $listeners = [];

    public static function listen(string $event, string $module, callable $listener): void
    {
        self::$listeners[$event][] = [$module, $listener];
    }

    /** @param array<int,mixed> $args */
    public static function dispatch(string $event, array $args): void
    {
        foreach (self::$listeners[$event] ?? [] as [$module, $listener]) {
            try {
                $listener(...$args);
            } catch (Throwable $e) {
                Logger::error("Событие {$event}: сбой слушателя модуля '{$module}': " . get_class($e) . ': ' . $e->getMessage(),
                    ['file' => $e->getFile(), 'line' => $e->getLine()]);
            }
        }
    }

    public static function reset(): void
    {
        self::$listeners = [];
    }
}
