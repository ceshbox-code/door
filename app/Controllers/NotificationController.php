<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\NotificationService;

/** Уведомления текущего пользователя (ТЗ 2.3). Доступны любому вошедшему; чужие уведомления недоступны: выборка всегда по user_id сессии. */
final class NotificationController extends BaseController
{
    private NotificationService $notifications;

    public function __construct()
    {
        $this->notifications = new NotificationService();
    }

    public function index(Request $r): Response
    {
        return Response::ok($this->notifications->list($r->user, $r->query));
    }

    public function unreadCount(Request $r): Response
    {
        if (session_status() === PHP_SESSION_ACTIVE) {          // частый опрос не должен держать блокировку сессии
            session_write_close();
        }
        return Response::ok($this->notifications->unreadCount($r->user));
    }

    public function read(Request $r): Response
    {
        return Response::ok($this->notifications->markRead($r->user, self::id($r, 'Уведомление не найдено')));
    }

    public function readAll(Request $r): Response
    {
        return Response::ok($this->notifications->markAllRead($r->user));
    }
}
