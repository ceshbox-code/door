<?php
declare(strict_types=1);

use App\Core\ApiException;
use App\Services\BackupService;
use PHPUnit\Framework\TestCase;

/** Тесты чтения каталога копий и защиты имён файлов (не требуют БД). НЕ ЗАПУСКАЛИСЬ: в среде автора нет PHP. */
final class BackupServiceTest extends TestCase
{
    private string $dir;
    private string $req;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/door_bk_' . bin2hex(random_bytes(4));
        $this->dir = $base . '/db';
        $this->req = $base . '/req';
        mkdir($this->dir . '/jobs', 0777, true);
        mkdir($this->req, 0777, true);
    }

    public function testListsOnlyValidBackupsNewestFirst(): void
    {
        touch($this->dir . '/door_db_20261201_030000.sql.gz');
        touch($this->dir . '/door_db_20261205_030000.sql.gz');
        touch($this->dir . '/door_pre_restore_20261206_100000.sql.gz');
        touch($this->dir . '/door_db_20261207_030000.sql.gz.BAD');
        touch($this->dir . '/other.sql.gz');
        $o = (new BackupService($this->dir, $this->req))->overview();
        $names = array_column($o['backups'], 'name');
        $this->assertSame(
            ['door_pre_restore_20261206_100000.sql.gz', 'door_db_20261205_030000.sql.gz', 'door_db_20261201_030000.sql.gz'],
            $names
        );
        $this->assertSame('pre_restore', $o['backups'][0]['kind']);
        $this->assertTrue($o['stale']);   // самая свежая автоматическая копия давно устарела
    }

    public function testParsesStatusFile(): void
    {
        file_put_contents($this->dir . '/last_status', "OK 2026-12-09 17:36:11 door_db_20261209_173611.sql.gz\n");
        $o = (new BackupService($this->dir, $this->req))->overview();
        $this->assertTrue($o['last_backup']['ok']);
        $this->assertSame('2026-12-09T17:36:11Z', $o['last_backup']['at']);
        $this->assertNull($o['last_remote']);
        file_put_contents($this->dir . '/last_remote', "FAIL 2026-12-09 17:40:00 Сетевой диск недоступен\n");
        $o = (new BackupService($this->dir, $this->req))->overview();
        $this->assertFalse($o['last_remote']['ok']);
    }

    /** @dataProvider badNames */
    public function testDownloadRejectsUnsafeNames(string $name): void
    {
        $this->expectException(ApiException::class);
        (new BackupService($this->dir, $this->req))->downloadPath($name, ['id' => 1], '127.0.0.1');
    }

    public static function badNames(): array
    {
        return [['../../etc/passwd'], ['door_db_20261201_030000.sql.gz/../x'], ['door_db_1.sql.gz'], ['..%2f..%2fx'], ['door_db_20261201_030000.sql.gz.sha256'], ['']];
    }

    public function testRequestRejectsUnknownTypeAndBusy(): void
    {
        $svc = new BackupService($this->dir, $this->req);
        try {
            $svc->request('restore_prod', ['id' => 1], '127.0.0.1');
            $this->fail('Боевое восстановление через веб недопустимо');
        } catch (ApiException $e) {
            $this->assertSame('VALIDATION_ERROR', $e->errorCode);
        }
        touch($this->req . '/20261210120000_abcdef12.backup.req');
        try {
            $svc->request('backup', ['id' => 1], '127.0.0.1');
            $this->fail('Ожидалась ошибка BACKUP_BUSY');
        } catch (ApiException $e) {
            $this->assertSame('BACKUP_BUSY', $e->errorCode);
        }
    }
}
