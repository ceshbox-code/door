<?php
declare(strict_types=1);

use App\Core\Router;
use App\Middleware\Guard;
use Modules\Notifications\NotificationController;
use Modules\Notifications\PushController;

/**
 * ТЗ 2.3: уведомления текущего пользователя и подписка устройства на push (доступны любому вошедшему).
 * Адреса: /api/v1/notifications… и /api/v1/push… (второй адрес объявлен в module.json: api_prefixes).
 */
return static function (Router $router): void {
    $notif = new NotificationController();
    $pushc = new PushController();
    $router->get('/api/v1/notifications',                  Guard::auth([$notif, 'index']));
    $router->get('/api/v1/notifications/unread-count',     Guard::auth([$notif, 'unreadCount']));
    $router->post('/api/v1/notifications/read-all',        Guard::auth([$notif, 'readAll']));
    $router->post('/api/v1/notifications/test',            Guard::auth([$notif, 'test'], 'users.manage'));
    $router->post('/api/v1/notifications/{id}/read',       Guard::auth([$notif, 'read']));
    $router->get('/api/v1/push/config',                    Guard::auth([$pushc, 'config']));
    $router->get('/api/v1/push/diagnose',                  Guard::auth([$pushc, 'diagnose'], 'users.manage'));
    $router->post('/api/v1/push/subscribe',                Guard::auth([$pushc, 'subscribe']));
    $router->post('/api/v1/push/unsubscribe',              Guard::auth([$pushc, 'unsubscribe']));
};
