<?php
declare(strict_types=1);

namespace Modules\Warehouse;

use App\Helpers\DoorGrade;
use App\Repositories\SalesReportRepository;
use App\Services\ReportFilters;
use App\Services\SalesReportService;

/** Показатели склада и продаж для главной директора (ТЗ 2.2, 23.12): двери по местонахождению и качеству, выручка за период. */
final class WarehouseStatsService
{
    private SalesReportRepository $repo;
    private DoorPriceRepository $prices;

    public function __construct()
    {
        $this->repo = new SalesReportRepository();
        $this->prices = new DoorPriceRepository();
    }

    public function summary(array $query): array
    {
        $f = ReportFilters::fromQuery($query);                 // тот же разбор периода, что в остальной статистике
        $locations = [];
        foreach ($this->repo->stockSummary() as $r) {
            $loc = (string) $r['location'];
            $o = $locations[$loc] ?? ['location' => $loc, 'name' => SalesReportService::LOCATION_NAMES[$loc] ?? $loc, 'total' => 0, 'priced' => 0, 'approved_sum' => '0.00', 'grades' => []];
            $o['total'] += (int) $r['cnt'];
            $o['priced'] += (int) $r['priced'];
            $o['approved_sum'] = bcadd($o['approved_sum'], (string) $r['approved_sum'], 2);
            $k = $r['grade'] ?? 'none';
            $o['grades'][$k] = ($o['grades'][$k] ?? 0) + (int) $r['cnt'];
            $locations[$loc] = $o;
        }
        $order = [DoorGrade::LOC_MAIN, DoorGrade::LOC_SMALL, DoorGrade::LOC_SOLD, DoorGrade::LOC_PRODUCTION];
        $stock = [];
        foreach ($order as $loc) {
            $stock[] = $locations[$loc] ?? ['location' => $loc, 'name' => SalesReportService::LOCATION_NAMES[$loc], 'total' => 0, 'priced' => 0, 'approved_sum' => '0.00', 'grades' => []];
        }

        $agg = $this->repo->salesBreakdown(['from_utc' => $f['from_utc'], 'to_utc' => $f['to_utc'], 'grade' => null, 'seller_id' => null, 'door_id' => null]);
        $map = static fn(array $rows, array $names = []): array => array_map(static fn(array $r): array => [
            'id' => isset($r['id']) ? (int) $r['id'] : null, 'name' => $names[$r['k']] ?? ($r['k'] ?? 'Без оценки'),
            'count' => (int) $r['cnt'], 'revenue' => bcadd((string) $r['revenue'], '0', 2),
        ], $rows);

        return [
            'period' => ReportFilters::describe($f)['period'],
            'stock' => $stock,
            'pending_prices' => $this->prices->countPending(),
            'sales' => [
                'count' => $agg['count'], 'revenue' => $agg['revenue'], 'voided' => $agg['voided'],
                'by_grade' => $map($agg['by_grade'], DoorGrade::NAMES), 'by_manager' => $map($agg['by_manager']),
            ],
        ];
    }

    /** Менеджеры для фильтров продаж и отчётов. */
    public function managers(): array
    {
        return array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'full_name' => $r['full_name']], $this->repo->managers());
    }
}
