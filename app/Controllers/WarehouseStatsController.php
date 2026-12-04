<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\WarehouseStatsService;

/** GET /stats/warehouse и GET /sales/managers — право sales.view_all проверяет Guard (директор, администратор). */
final class WarehouseStatsController extends BaseController
{
    private WarehouseStatsService $stats;

    public function __construct()
    {
        $this->stats = new WarehouseStatsService();
    }

    public function summary(Request $r): Response
    {
        return Response::ok($this->stats->summary($r->query));
    }

    public function managers(Request $r): Response
    {
        return Response::ok(['items' => $this->stats->managers()]);
    }
}
