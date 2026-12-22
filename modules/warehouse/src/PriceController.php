<?php
declare(strict_types=1);

namespace Modules\Warehouse;

use App\Core\Request;
use App\Core\Response;
use App\Controllers\BaseController;

/** Цены на двери малого склада (ТЗ 2.2, 23.6, 23.10). Права проверяет Guard в routes.php. */
final class PriceController extends BaseController
{
    private PriceService $prices;

    public function __construct()
    {
        $this->prices = new PriceService();
    }

    public function store(Request $r): Response
    {
        return Response::ok($this->prices->propose($r->user, $r->json(), $r->ip), 201);
    }

    public function index(Request $r): Response
    {
        return Response::ok($this->prices->list($r->user, $r->query));
    }

    public function pendingCount(Request $r): Response
    {
        if (session_status() === PHP_SESSION_ACTIVE) {       // частый опрос не должен держать блокировку сессии
            session_write_close();
        }
        return Response::ok(['count' => $this->prices->pendingCount()]);
    }

    public function approve(Request $r): Response
    {
        return Response::ok($this->prices->approve($r->user, self::id($r, 'Цена не найдена'), $r->ip));
    }

    public function reject(Request $r): Response
    {
        return Response::ok($this->prices->reject($r->user, self::id($r, 'Цена не найдена'), $r->json(), $r->ip));
    }
}
