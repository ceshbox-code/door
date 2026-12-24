<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Permissions;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\ReviewQueueRepository;
use App\Repositories\UserRepository;

/**
 * Счётчик работ, ожидающих приёмки (значок у пункта меню «Приёмка работ»).
 * Директор видит всю очередь, менеджер — только назначенные ему работы (ТЗ 2.3).
 * Здесь же список менеджеров для формы регистрации.
 */
final class ReviewCountController extends BaseController
{
    private ReviewQueueRepository $queue;

    public function __construct()
    {
        $this->queue = new ReviewQueueRepository();
    }

    public function pendingCount(Request $r): Response
    {
        // Сессия здесь только читается: снимаем блокировку файла сессии, чтобы частый опрос
        // не задерживал другие запросы этого же пользователя.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $managerId = Permissions::can($r->user['role'], 'work.review') ? null : (int) $r->user['id'];
        return Response::ok(['count' => $this->queue->countPending($managerId)]);
    }

    public function masters(Request $r): Response
    {
        return Response::ok(['items' => $this->queue->mastersOfManager((int) $r->user['id'])]);
    }

    public function managers(Request $r): Response
    {
        return Response::ok(['items' => (new UserRepository())->activeManagers()]);
    }
}
