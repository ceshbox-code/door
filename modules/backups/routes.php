<?php
declare(strict_types=1);

use App\Core\Router;
use App\Middleware\Guard;
use Modules\Backups\BackupController;

/**
 * Резервные копии БД: только администратор (owner, право backups.manage). Копирование и проверку выполняет хост
 * (backup-worker.sh), а не приложение. Все адреса модуля начинаются с /api/v1/backups.
 */
return static function (Router $router): void {
    $backups = new BackupController();
    $router->get('/api/v1/backups',                 Guard::auth([$backups, 'index'],    'backups.manage'));
    $router->post('/api/v1/backups',                Guard::auth([$backups, 'store'],    'backups.manage'));
    $router->get('/api/v1/backups/{name}/download', Guard::auth([$backups, 'download'], 'backups.manage'));
};
