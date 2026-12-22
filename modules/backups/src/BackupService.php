<?php
declare(strict_types=1);

namespace Modules\Backups;

use App\Core\ApiException;
use App\Services\AuditService;

/**
 * Управление резервными копиями БД из веб-интерфейса (только администратор, право backups.manage).
 *
 * Приложение НЕ запускает mysqldump и НЕ имеет доступа к Docker и к root БД. Оно:
 *   - читает каталог копий (смонтирован в контейнер только на чтение);
 *   - кладёт пустой файл-заявку в каталог заявок; её выполняет backup-worker.sh на хосте Synology;
 *   - отдаёт копию на скачивание после проверки прав и записи в журнал аудита.
 * Имена файлов строго проверяются по шаблону, пользовательский ввод в пути и команды не попадает.
 */
final class BackupService
{
    public const NAME_RE = '/^door_(db|pre_restore)_(\d{8}_\d{6})\.sql\.gz$/';
    /** тип в API => тип в имени файла заявки */
    private const TYPES = ['backup' => 'backup', 'restore_test' => 'test'];
    private const STALE_HOURS = 36;
    private const RUNNING_MAX_HOURS = 2;

    private string $dir;
    private string $reqDir;

    public function __construct(?string $dir = null, ?string $reqDir = null)
    {
        $this->dir    = rtrim($dir ?? (getenv('DOOR_BACKUPS_PATH') ?: '/backups'), '/');
        $this->reqDir = rtrim($reqDir ?? (getenv('DOOR_BACKUP_REQUESTS_PATH') ?: '/backup-requests'), '/');
    }

    public function overview(): array
    {
        $configured = is_dir($this->dir);
        $backups = $configured ? $this->listBackups() : [];
        $newestAuto = null;
        foreach ($backups as $b) {
            if ($b['kind'] === 'auto') {
                $newestAuto = $b['created_at'];
                break;
            }
        }
        $stale = $newestAuto === null
            || (time() - strtotime($newestAuto)) > self::STALE_HOURS * 3600;

        return [
            'configured'        => $configured,
            'can_request'       => is_dir($this->reqDir) && is_writable($this->reqDir),
            'backups'           => $backups,
            'last_backup'       => $this->readStatus('last_status'),
            'last_restore_test' => $this->readStatus('last_restore_test'),
            'last_remote'       => $this->readStatus('last_remote'),   // копия на сетевой диск; null — не настроено / ещё не выполнялась
            'stale'             => $configured && $stale,
            'stale_after_hours' => self::STALE_HOURS,
            'busy'              => $this->isBusy(),
            'jobs'              => $this->listJobs(10),
        ];
    }

    /** @return array{id:string,type:string,status:string} */
    public function request(string $type, array $user, string $ip): array
    {
        if (!isset(self::TYPES[$type])) {
            throw new ApiException('VALIDATION_ERROR', 'Недопустимый тип операции', 422, ['type' => 'backup | restore_test']);
        }
        if (!is_dir($this->reqDir) || !is_writable($this->reqDir)) {
            throw new ApiException('BACKUP_NOT_CONFIGURED', 'Резервное копирование из интерфейса не настроено на сервере', 503);
        }
        if ($this->isBusy()) {
            throw new ApiException('BACKUP_BUSY', 'Уже выполняется или ожидает другая операция с копиями. Дождитесь её завершения.', 409);
        }

        $id   = gmdate('YmdHis') . '_' . bin2hex(random_bytes(4));
        $file = $this->reqDir . '/' . $id . '.' . self::TYPES[$type] . '.req';
        $tmp  = $this->reqDir . '/.' . $id . '.tmp';          // не совпадает с шаблоном *.req
        if (@file_put_contents($tmp, '') === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new ApiException('BACKUP_NOT_CONFIGURED', 'Не удалось поставить операцию в очередь', 503);
        }

        (new AuditService())->log(
            (int) $user['id'],
            $type === 'backup' ? 'backup.requested' : 'backup.restore_test_requested',
            'backup', null, null, ['request_id' => $id, 'type' => $type], null, $ip
        );
        return ['id' => $id, 'type' => $type, 'status' => 'queued'];
    }

    /** Путь к файлу копии для скачивания; имя проверяется по шаблону, запись пишется в аудит. */
    public function downloadPath(string $name, array $user, string $ip): string
    {
        if (!preg_match(self::NAME_RE, $name)) {
            throw new ApiException('NOT_FOUND', 'Копия не найдена', 404);
        }
        $path = $this->dir . '/' . $name;
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            throw new ApiException('NOT_FOUND', 'Копия не найдена', 404);
        }
        (new AuditService())->log((int) $user['id'], 'backup.downloaded', 'backup', null, null, ['file' => $name], null, $ip);
        return $path;
    }

    /** @return array<int,array{name:string,kind:string,size:int,created_at:string,has_checksum:bool}> */
    private function listBackups(): array
    {
        $out = [];
        foreach (glob($this->dir . '/door_*_*.sql.gz') ?: [] as $path) {
            $name = basename($path);
            if (!preg_match(self::NAME_RE, $name, $m) || is_link($path)) {
                continue;
            }
            $dt = \DateTimeImmutable::createFromFormat('Ymd_His', $m[2], new \DateTimeZone('UTC'));
            if ($dt === false) {
                continue;
            }
            $out[] = [
                'name'         => $name,
                'kind'         => $m[1] === 'db' ? 'auto' : 'pre_restore',
                'size'         => (int) @filesize($path),
                'created_at'   => $dt->format('Y-m-d\TH:i:s\Z'),
                'has_checksum' => is_file($path . '.sha256'),
            ];
        }
        usort($out, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
        return array_slice($out, 0, 200);
    }

    /** Файл статуса вида «OK 2026-12-09 17:36:11 имя_или_текст» → структура либо null. */
    private function readStatus(string $file): ?array
    {
        $raw = @file_get_contents($this->dir . '/' . $file, false, null, 0, 1000);
        if (!is_string($raw) || !preg_match('/^(OK|FAIL) (\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2}) ?(.*)$/m', $raw, $m)) {
            return null;
        }
        $detail = trim($m[4]);
        return [
            'ok'     => $m[1] === 'OK',
            'at'     => $m[2] . 'T' . $m[3] . 'Z',
            'detail' => mb_check_encoding($detail, 'UTF-8') ? $detail : '',
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function listJobs(int $limit): array
    {
        $files = glob($this->dir . '/jobs/*.json') ?: [];
        rsort($files, SORT_STRING);                            // имя начинается с даты
        $jobs = [];
        foreach (array_slice($files, 0, $limit) as $f) {
            $d = json_decode((string) @file_get_contents($f, false, null, 0, 4000), true);
            if (!is_array($d)) {
                continue;
            }
            $jobs[] = [
                'id'          => (string) ($d['id'] ?? ''),
                'type'        => (string) ($d['type'] ?? ''),
                'status'      => in_array($d['status'] ?? '', ['running', 'ok', 'warn', 'fail'], true) ? $d['status'] : 'fail',
                'started_at'  => $d['started_at'] ?? null,
                'finished_at' => $d['finished_at'] ?? null,
                'message'     => (string) ($d['message'] ?? ''),
            ];
        }
        return $jobs;
    }

    private function isBusy(): bool
    {
        if (glob($this->reqDir . '/*.req')) {
            return true;
        }
        foreach ($this->listJobs(3) as $j) {
            if ($j['status'] === 'running' && is_string($j['started_at'])
                && (time() - (int) strtotime($j['started_at'])) < self::RUNNING_MAX_HOURS * 3600) {
                return true;
            }
        }
        return false;
    }
}
