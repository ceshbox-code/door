<?php
declare(strict_types=1);

namespace Modules\Warehouse;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Controllers\BaseController;

/** Продажи дверей (ТЗ 2.2, 23.7, 23.10). Права проверяет Guard; менеджер видит и отменяет только свои продажи (в сервисе). */
final class SaleController extends BaseController
{
    private SaleService $sales;

    public function __construct()
    {
        $this->sales = new SaleService();
    }

    public function store(Request $r): Response
    {
        $key = (string) $r->header('Idempotency-Key');
        if ($key === '') {
            throw new ApiException('IDEMPOTENCY_KEY_REQUIRED', 'Передайте уникальный заголовок Idempotency-Key', 400);
        }
        $res = $this->sales->create($r->user, $r->json(), $key, $r->ip);
        $response = Response::ok($res['data'], $res['status']);
        return $res['replayed'] ? $response->withHeader('Idempotent-Replay', 'true') : $response;
    }

    public function index(Request $r): Response
    {
        return Response::ok($this->sales->list($r->user, $r->query));
    }

    public function void(Request $r): Response
    {
        return Response::ok($this->sales->void($r->user, self::id($r, 'Продажа не найдена'), $r->json(), $r->ip));
    }
}
