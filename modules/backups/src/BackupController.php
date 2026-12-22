<?php
declare(strict_types=1);

namespace Modules\Backups;

use App\Controllers\BaseController;
use App\Core\Request;
use App\Core\Response;

/** Резервные копии БД (только администратор: право backups.manage проверяется в маршруте). */
final class BackupController extends BaseController
{
    private BackupService $svc;

    public function __construct(?BackupService $svc = null)
    {
        $this->svc = $svc ?? new BackupService();
    }

    public function index(Request $r): Response
    {
        return Response::ok($this->svc->overview());
    }

    /** Поставить в очередь «создать копию» (type=backup) или «проверить восстановление» (type=restore_test). */
    public function store(Request $r): Response
    {
        $type = (string) ($r->input()['type'] ?? '');
        return Response::ok($this->svc->request($type, $r->user, $r->ip), 202);
    }

    public function download(Request $r): Response
    {
        $name = (string) ($r->params['name'] ?? '');
        $path = $this->svc->downloadPath($name, $r->user, $r->ip);
        return Response::file($path, 'application/gzip')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
