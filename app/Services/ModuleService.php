<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\ModuleRegistry;
use App\Core\Tx;
use Throwable;

/**
 * Подключение и отключение модулей (только администратор, право modules.manage проверяется в маршруте).
 * Отключение не удаляет ни папку модуля, ни его данные в БД. Подключение применяет миграции модуля
 * (папка migrations/ внутри модуля) только после явного подтверждения администратора.
 */
final class ModuleService
{
    public function __construct(private ?ModuleRegistry $registry = null, private ?AuditService $audit = null) {}

    private function reg(): ModuleRegistry
    {
        return $this->registry ?? ModuleRegistry::boot();
    }

    private function audit(): AuditService
    {
        return $this->audit ?? new AuditService();
    }

    /** Список для страницы «Модули»; для каждого модуля — файлы миграций, которые будут применены при подключении. */
    public function list(): array
    {
        $out = [];
        foreach ($this->reg()->all() as $row) {
            $row['pending_migrations'] = [];
            $m = $this->reg()->find($row['name']);
            if ($m !== null && $m['error'] === null && in_array($row['status'], ['new', 'disabled'], true)) {
                $row['pending_migrations'] = $this->pending($m);
            }
            $out[] = $row;
        }
        return $out;
    }

    /** @return array{name:string,status:string} */
    public function enable(array $actor, string $name, bool $confirmMigrations, ?string $ip): array
    {
        $m = $this->reg()->find($name);
        if ($m === null) {
            throw new ApiException('MODULE_NOT_FOUND', 'Папка модуля не найдена', 404);
        }
        if ($m['error'] !== null) {
            throw new ApiException('MODULE_INVALID', 'Модуль нельзя подключить: ' . $m['error'], 409);
        }
        $pending = $this->pending($m);
        if ($pending !== [] && !$confirmMigrations) {
            throw new ApiException('MODULE_MIGRATIONS_CONFIRM',
                'Модуль изменит структуру базы данных. Сделайте резервную копию и подтвердите подключение.', 409,
                ['migrations' => $pending]);
        }
        if ($pending !== []) {
            // DDL в MariaDB не откатывается транзакцией: при сбое модуль останется выключенным, применённые файлы учтены в schema_migrations
            (new Migrator(Database::pdo(), $m['path'] . '/migrations', $name . '/'))->run();
        }
        $this->setState($actor, $m['name'], $m['version'], true, 'module.enabled', $ip);
        return ['name' => $name, 'status' => 'enabled'];
    }

    /** @return array{name:string,status:string} */
    public function disable(array $actor, string $name, ?string $ip): array
    {
        if (!$this->reg()->knows($name)) {
            throw new ApiException('MODULE_NOT_FOUND', 'Модуль не найден', 404);
        }
        $m = $this->reg()->find($name);
        $this->setState($actor, $name, $m['version'] ?? null, false, 'module.disabled', $ip);
        return ['name' => $name, 'status' => 'disabled'];
    }

    private function setState(array $actor, string $name, ?string $version, bool $enabled, string $action, ?string $ip): void
    {
        Tx::run(function () use ($actor, $name, $version, $enabled, $action, $ip): void {
            Database::pdo()->prepare(
                'INSERT INTO modules (name, is_enabled, version, updated_by) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled), version = VALUES(version), updated_by = VALUES(updated_by)'
            )->execute([$name, $enabled ? 1 : 0, $version !== '' ? $version : null, (int) $actor['id']]);
            $this->audit()->log((int) $actor['id'], $action, 'module', null, null,
                ['name' => $name, 'version' => $version], null, $ip);
        });
    }

    /** @return string[] */
    private function pending(array $m): array
    {
        $dir = $m['path'] . '/migrations';
        if (!is_dir($dir)) {
            return [];
        }
        try {
            return (new Migrator(Database::pdo(), $dir, $m['name'] . '/'))->pending();
        } catch (Throwable $e) {
            return [];
        }
    }
}
