<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\ModuleRegistry;
use App\Core\Request;
use App\Core\Response;
use App\Services\ModuleService;

/** Модули: список и переключение (администратор, modules.manage), описание активных модулей и их файлы для интерфейса (любой вошедший). */
final class ModuleController extends BaseController
{
    public function index(Request $r): Response
    {
        return Response::ok(['modules' => (new ModuleService())->list()]);
    }

    public function active(Request $r): Response
    {
        return Response::ok(['modules' => ModuleRegistry::boot()->activeForClient()]);
    }

    public function enable(Request $r): Response
    {
        $confirm = ($r->input()['confirm_migrations'] ?? false) === true;
        return Response::ok((new ModuleService())->enable($r->user, self::name($r), $confirm, $r->ip));
    }

    public function disable(Request $r): Response
    {
        return Response::ok((new ModuleService())->disable($r->user, self::name($r), $r->ip));
    }

    /** Скрипты и стили модуля из его папки assets/ (папка модуля вне публичного каталога). */
    public function asset(Request $r): Response
    {
        $path = ModuleRegistry::boot()->assetPath((string) ($r->params['name'] ?? ''), (string) ($r->params['file'] ?? ''));
        if ($path === null) {
            throw new ApiException('NOT_FOUND', 'Файл не найден', 404);
        }
        $mime = substr($path, -4) === '.css' ? 'text/css; charset=utf-8' : 'application/javascript; charset=utf-8';
        return Response::file($path, $mime, md5((string) filemtime($path) . ':' . (string) filesize($path)));
    }

    private static function name(Request $r): string
    {
        $name = (string) ($r->params['name'] ?? '');
        if (!preg_match(ModuleRegistry::NAME_RE, $name)) {
            throw new ApiException('NOT_FOUND', 'Модуль не найден', 404);
        }
        return $name;
    }
}
