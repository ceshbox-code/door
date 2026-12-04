<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Helpers\DoorGrade;
use App\Helpers\Input;
use App\Helpers\Money;
use App\Helpers\PriceState;
use App\Repositories\DoorSaleRepository;
use App\Repositories\SalesReportRepository;
use App\Repositories\UserRepository;
use App\Validators\Validation;

/**
 * Отчёты по складам и продажам (ТЗ 2.2, 23.12): наборы CSV/XLSX «sales», «stock», «stock-summary» и данные PDF «Продажи».
 * Строится из тех же репозиториев, что экраны склада и продаж, поэтому суммы в отчётах совпадают с данными системы.
 * Деньги — только строки DECIMAL, суммы считаются через Money::add.
 */
final class SalesReportService
{
    public const DATASETS = ['sales', 'stock', 'stock-summary'];
    public const MAX_ROWS = 50000;
    public const PDF_MAX_ROWS = 5000;
    private const STOCK_LOCATIONS = [
        'stock' => [DoorGrade::LOC_MAIN, DoorGrade::LOC_SMALL],
        'main_warehouse' => [DoorGrade::LOC_MAIN], 'small_warehouse' => [DoorGrade::LOC_SMALL],
        'sold' => [DoorGrade::LOC_SOLD], 'production' => [DoorGrade::LOC_PRODUCTION],
        'all' => [DoorGrade::LOC_MAIN, DoorGrade::LOC_SMALL, DoorGrade::LOC_SOLD, DoorGrade::LOC_PRODUCTION],
    ];
    public const LOCATION_NAMES = [
        DoorGrade::LOC_PRODUCTION => 'Производство', DoorGrade::LOC_MAIN => 'Главный склад',
        DoorGrade::LOC_SMALL => 'Малый склад', DoorGrade::LOC_SOLD => 'Продана',
    ];

    private ReportService $reports;
    private SalesReportRepository $repo;
    private DoorSaleRepository $sales;
    private UserRepository $users;

    public function __construct()
    {
        $this->reports = new ReportService();
        $this->repo = new SalesReportRepository();
        $this->sales = new DoorSaleRepository();
        $this->users = new UserRepository();
    }

    public static function isDataset(string $name): bool
    {
        return in_array($name, self::DATASETS, true);
    }

    /**
     * Дополнительные фильтры: grade, seller_id, status (active|voided|all, по умолчанию active), location (для остатков).
     * @return array{grade:?string,seller_id:?int,status:string,location:string}
     */
    public static function filters(array $q): array
    {
        $e = [];
        $grade = null;
        if (isset($q['grade']) && $q['grade'] !== '') {
            $grade = DoorGrade::normalize($q['grade']);
            if ($grade === null) {
                $e['grade'] = 'commercial, restored или substandard';
            }
        }
        $seller = null;
        if (isset($q['seller_id']) && $q['seller_id'] !== '') {
            $seller = Input::id($q['seller_id']);
            if ($seller === null) {
                $e['seller_id'] = 'Некорректный идентификатор';
            }
        }
        $status = 'active';
        if (isset($q['status']) && $q['status'] !== '') {
            if (!is_string($q['status']) || !in_array($q['status'], ['active', 'voided', 'all'], true)) {
                $e['status'] = 'active, voided или all';
            } else {
                $status = $q['status'];
            }
        }
        $location = 'stock';
        if (isset($q['location']) && $q['location'] !== '') {
            if (!is_string($q['location']) || !isset(self::STOCK_LOCATIONS[$q['location']])) {
                $e['location'] = implode(', ', array_keys(self::STOCK_LOCATIONS));
            } else {
                $location = $q['location'];
            }
        }
        if ($e) {
            Validation::fail($e);
        }
        return ['grade' => $grade, 'seller_id' => $seller, 'status' => $status, 'location' => $location];
    }

    public function dataset(string $name, array $f, array $x): Dataset
    {
        switch ($name) {
            case 'sales':         return $this->salesSet($f, $x);
            case 'stock':         return $this->stockSet($f, $x);
            case 'stock-summary': return $this->stockSummarySet($f);
        }
        throw new ApiException('VALIDATION_ERROR', 'Проверьте введённые данные', 422, ['dataset' => implode(', ', self::DATASETS)]);
    }

    // ------------------------------------------------------------------ общие части

    /** Шапка: исполнитель и вид работы к продажам и остаткам не относятся и в шапку не попадают. */
    private function base(string $title, array $f, array $extraLines): array
    {
        $fb = $f;
        $fb['user_id'] = null;
        $fb['work_type_id'] = null;
        $b = $this->reports->base($title, $fb);
        $b['filters'] = array_merge($b['filters'], $extraLines);
        return $b;
    }

    private function sellerLine(?int $sellerId): array
    {
        if ($sellerId === null) {
            return [];
        }
        $u = $this->users->find($sellerId);
        return ['Менеджер: ' . ($u['full_name'] ?? ('№' . $sellerId))];
    }

    private function salesLines(array $x): array
    {
        $lines = $this->sellerLine($x['seller_id']);
        if ($x['grade'] !== null) {
            $lines[] = 'Качество: ' . DoorGrade::NAMES[$x['grade']];
        }
        $lines[] = 'Продажи: ' . ['active' => 'только действующие', 'voided' => 'только отменённые', 'all' => 'все, включая отменённые'][$x['status']];
        return $lines;
    }

    private function meta(array $b, bool $snapshot): array
    {
        return array_merge(
            ['Организация: ' . $b['org'], 'Отчёт: ' . $b['title'], $snapshot ? 'Состояние на момент формирования отчёта' : 'Период: ' . $b['period']],
            $b['filters'],
            ['Сформировано: ' . $b['generated']]
        );
    }

    /** @return array{0:array,1:int} строки продаж в хронологическом порядке и общее число */
    private function salesRows(array $f, array $x, int $limit): array
    {
        if ($f['door_missing']) {
            return [[], 0];
        }
        [$list, $total] = $this->sales->search([
            'from_utc' => $f['from_utc'], 'to_utc' => $f['to_utc'], 'grade' => $x['grade'], 'seller_id' => $x['seller_id'],
            'status' => $x['status'], 'door_number' => $f['door_number'],
        ], $limit + 1, 0);
        if ($total > $limit) {
            throw new ApiException('REPORT_TOO_LARGE', "В выборке {$total} строк, максимум {$limit}. Сузьте период или добавьте фильтры.", 422);
        }
        return [array_reverse($list), $total];
    }

    private function presentSale(array $r): array
    {
        return [
            'id' => (int) $r['id'], 'created_at' => $r['created_at'], 'door_number' => $r['door_number'],
            'grade' => $r['door_grade'] === null ? 'Без оценки' : (DoorGrade::NAMES[$r['door_grade']] ?? $r['door_grade']),
            'sale_price' => bcadd((string) $r['sale_price'], '0', 2), 'buyer' => $r['buyer'], 'payment_method' => $r['payment_method'],
            'seller' => $r['seller_name'], 'status' => $r['voided_at'] === null ? 'Действует' : 'Отменена',
            'void_reason' => $r['void_reason'], 'comment' => $r['comment'], 'voided' => $r['voided_at'] !== null,
        ];
    }

    // ------------------------------------------------------------------ CSV / XLSX

    private function salesSet(array $f, array $x): Dataset
    {
        [$list] = $this->salesRows($f, $x, self::MAX_ROWS);
        $rows = [];
        $sum = '0.00';
        foreach ($list as $r) {
            $p = $this->presentSale($r);
            $rows[] = $p;
            if (!$p['voided']) {
                $sum = Money::add($sum, $p['sale_price']);
            }
        }
        $cols = [
            ['key' => 'id', 'title' => '№ продажи', 'type' => 'int'], ['key' => 'created_at', 'title' => 'Дата и время', 'type' => 'datetime'],
            ['key' => 'door_number', 'title' => 'Дверь', 'type' => 'text'], ['key' => 'grade', 'title' => 'Качество', 'type' => 'text'],
            ['key' => 'sale_price', 'title' => 'Цена продажи', 'type' => 'money'], ['key' => 'buyer', 'title' => 'Покупатель', 'type' => 'text'],
            ['key' => 'payment_method', 'title' => 'Способ оплаты', 'type' => 'text'], ['key' => 'seller', 'title' => 'Менеджер', 'type' => 'text'],
            ['key' => 'status', 'title' => 'Статус', 'type' => 'text'], ['key' => 'void_reason', 'title' => 'Причина отмены', 'type' => 'text'],
            ['key' => 'comment', 'title' => 'Комментарий', 'type' => 'text'],
        ];
        $b = $this->base('Продажи', $f, $this->salesLines($x));
        $meta = $this->meta($b, false);
        array_splice($meta, count($meta) - 1, 0, ['Итог — только по действующим продажам']);
        return new Dataset('Продажи', $cols, $rows, ['sale_price' => $sum], $meta);
    }

    private function stockSet(array $f, array $x): Dataset
    {
        $rows = [];
        $sum = '0.00';
        if (!$f['door_missing']) {
            $list = $this->repo->stockRows(self::STOCK_LOCATIONS[$x['location']], $x['grade'], $f['door_id'], self::MAX_ROWS + 1);
            if (count($list) > self::MAX_ROWS) {
                throw new ApiException('REPORT_TOO_LARGE', 'В выборке больше ' . self::MAX_ROWS . ' строк. Добавьте фильтры.', 422);
            }
            foreach ($list as $r) {
                $state = PriceState::resolve($r);
                $rows[] = [
                    'number' => $r['number'], 'grade' => $r['grade'] === null ? 'Без оценки' : (DoorGrade::NAMES[$r['grade']] ?? $r['grade']),
                    'location' => self::LOCATION_NAMES[$r['location']] ?? $r['location'], 'grade_set_at' => $r['grade_set_at'],
                    'price_state' => PriceState::NAMES[$state],
                    'approved_price' => $r['approved_price'] === null ? null : bcadd((string) $r['approved_price'], '0', 2),
                    'pending_price' => $r['pending_price'] === null ? null : bcadd((string) $r['pending_price'], '0', 2),
                ];
                if ($r['approved_price'] !== null) {
                    $sum = Money::add($sum, (string) $r['approved_price']);
                }
            }
        }
        $cols = [
            ['key' => 'number', 'title' => 'Дверь', 'type' => 'text'], ['key' => 'grade', 'title' => 'Качество', 'type' => 'text'],
            ['key' => 'location', 'title' => 'Склад', 'type' => 'text'], ['key' => 'grade_set_at', 'title' => 'Качество присвоено', 'type' => 'datetime'],
            ['key' => 'price_state', 'title' => 'Состояние цены', 'type' => 'text'], ['key' => 'approved_price', 'title' => 'Утверждённая цена', 'type' => 'money'],
            ['key' => 'pending_price', 'title' => 'Цена на утверждении', 'type' => 'money'],
        ];
        $extra = [];
        if ($x['grade'] !== null) {
            $extra[] = 'Качество: ' . DoorGrade::NAMES[$x['grade']];
        }
        $extra[] = 'Склад: ' . ($x['location'] === 'stock' ? 'главный и малый (остатки)' : ($x['location'] === 'all' ? 'все' : self::LOCATION_NAMES[self::STOCK_LOCATIONS[$x['location']][0]]));
        $extra[] = 'Итог — сумма утверждённых цен';
        $b = $this->base('Остатки по складам', $f, $extra);
        return new Dataset('Остатки по складам', $cols, $rows, ['approved_price' => $sum], $this->meta($b, true));
    }

    private function stockSummarySet(array $f): Dataset
    {
        $rows = [];
        $doors = 0;
        $priced = 0;
        $sum = '0.00';
        foreach ($this->repo->stockSummary() as $r) {
            $rows[] = [
                'location' => self::LOCATION_NAMES[$r['location']] ?? $r['location'],
                'grade' => $r['grade'] === null ? 'Без оценки' : (DoorGrade::NAMES[$r['grade']] ?? $r['grade']),
                'doors' => (int) $r['cnt'], 'priced' => (int) $r['priced'], 'approved_sum' => bcadd((string) $r['approved_sum'], '0', 2),
            ];
            $doors += (int) $r['cnt'];
            $priced += (int) $r['priced'];
            $sum = Money::add($sum, (string) $r['approved_sum']);
        }
        $cols = [
            ['key' => 'location', 'title' => 'Склад', 'type' => 'text'], ['key' => 'grade', 'title' => 'Качество', 'type' => 'text'],
            ['key' => 'doors', 'title' => 'Дверей', 'type' => 'int'], ['key' => 'priced', 'title' => 'С утверждённой ценой', 'type' => 'int'],
            ['key' => 'approved_sum', 'title' => 'Сумма утверждённых цен', 'type' => 'money'],
        ];
        $b = $this->base('Остатки по складам (сводка)', $f, []);
        return new Dataset('Остатки по складам (сводка)', $cols, $rows, ['doors' => $doors, 'priced' => $priced, 'approved_sum' => $sum], $this->meta($b, true));
    }

    // ------------------------------------------------------------------ PDF «Продажи»

    /** Данные PDF-отчёта «Продажи» (единый стиль раздела 8). */
    public function sales(array $f, array $x): array
    {
        [$list] = $this->salesRows($f, $x, self::PDF_MAX_ROWS);
        $items = [];
        foreach ($list as $r) {
            $items[] = $this->presentSale($r);
        }
        $zero = ['count' => 0, 'revenue' => '0.00', 'voided' => 0, 'by_grade' => [], 'by_manager' => [], 'by_payment' => []];
        $agg = $f['door_missing'] ? $zero : $this->repo->salesBreakdown([
            'from_utc' => $f['from_utc'], 'to_utc' => $f['to_utc'], 'grade' => $x['grade'], 'seller_id' => $x['seller_id'], 'door_id' => $f['door_id'],
        ]);
        $groups = static function (array $rows, array $names = []): array {
            $out = [];
            foreach ($rows as $r) {
                $out[] = ['name' => $names[$r['k']] ?? ($r['k'] ?? 'Без оценки'), 'count' => (int) $r['cnt'], 'revenue' => bcadd((string) $r['revenue'], '0', 2)];
            }
            return $out;
        };
        $b = $this->base('Продажи', $f, $this->salesLines($x));
        return $b + [
            'items' => $items, 'status' => $x['status'],
            'count' => $agg['count'], 'revenue' => $agg['revenue'], 'voided' => $agg['voided'],
            'by_grade' => $groups($agg['by_grade'], DoorGrade::NAMES),
            'by_manager' => $groups($agg['by_manager']),
            'by_payment' => $groups($agg['by_payment']),
        ];
    }
}
