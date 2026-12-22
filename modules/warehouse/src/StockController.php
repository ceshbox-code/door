<?php
declare(strict_types=1);

namespace Modules\Warehouse;

use App\Core\Request;
use App\Core\Response;
use App\Controllers\BaseController;

/** GET /stock, GET /stock/doors/{id} — право stock.view проверяет Guard; ограничения менеджера — в сервисе. */
final class StockController extends BaseController
{
    private StockService $stock;

    public function __construct()
    {
        $this->stock = new StockService();
    }

    public function index(Request $r): Response
    {
        return Response::ok($this->stock->list($r->user, $r->query));
    }

    public function show(Request $r): Response
    {
        return Response::ok($this->stock->door($r->user, self::id($r, 'Дверь не найдена')));
    }
}
