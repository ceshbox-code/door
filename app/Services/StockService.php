<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Helpers\Dates;
use App\Helpers\DoorGrade;
use App\Helpers\Input;
use App\Helpers\PriceState;
use App\Models\DoorPrice;
use App\Repositories\DoorPriceRepository;
use App\Repositories\StockRepository;
use App\Validators\StockValidator;

/**
 * Склад: список дверей и ограниченная карточка (ТЗ 2.2, 23.5, 23.10).
 * Менеджер видит только малый склад, без исполнителей, расценок, сумм начислений и имён сотрудников.
 */
final class StockService
{
    private StockRepository $stock;
    private DoorPriceRepository $prices;

    public function __construct()
    {
        $this->stock = new StockRepository();
        $this->prices = new DoorPriceRepository();
    }

    private static function restricted(array $actor): bool
    {
        return $actor['role'] === 'manager';
    }

    private static function presentDoor(array $r): array
    {
        $state = PriceState::resolve($r);
        $approved = $r['approved_price'] === null ? null : bcadd((string) $r['approved_price'], '0', 2);
        return [
            'id'                  => (int) $r['id'],
            'number'              => $r['number'],
            'grade'               => $r['grade'],
            'grade_name'          => $r['grade'] === null ? null : (DoorGrade::NAMES[$r['grade']] ?? $r['grade']),
            'location'            => $r['location'],
            'grade_set_at'        => Dates::toIso($r['grade_set_at']),
            'price_state'         => $state,
            'price_state_name'    => PriceState::NAMES[$state],
            'approved_price'      => $approved,
            'approved_price_id'   => $r['approved_price_id'] === null ? null : (int) $r['approved_price_id'],
            'pending_price'       => $r['pending_price'] === null ? null : bcadd((string) $r['pending_price'], '0', 2),
            'pending_price_id'    => $r['pending_price_id'] === null ? null : (int) $r['pending_price_id'],
            'reject_reason'       => $state === PriceState::REJECTED ? $r['latest_reject_reason'] : null,
            'can_sell'            => PriceState::canSell((string) $r['location'], $approved !== null),
        ];
    }

    public function list(array $actor, array $query): array
    {
        $restricted = self::restricted($actor);
        $f = StockValidator::stockFilters($query, $restricted);
        [$page, $per] = Input::paging($query, 50, 200);
        [$rows, $total] = $this->stock->search($f, $per, ($page - 1) * $per);

        $counts = [];
        foreach ($this->stock->counts($restricted) as $c) {
            $counts[] = ['location' => $c['location'], 'grade' => $c['grade'], 'count' => (int) $c['cnt']];
        }
        return [
            'items' => array_map([self::class, 'presentDoor'], $rows),
            'total' => $total, 'page' => $page, 'per_page' => $per,
            'counts' => $counts,
        ];
    }

    /** Карточка двери без денег по работам и без исполнителей. Для менеджера чужие двери «не существуют». */
    public function door(array $actor, int $id): array
    {
        $row = $id > 0 ? $this->stock->doorWithPrices($id) : null;
        $restricted = self::restricted($actor);
        if ($row === null || ($restricted && $row['location'] !== DoorGrade::LOC_SMALL)) {
            throw new ApiException('NOT_FOUND', 'Дверь не найдена', 404);
        }
        $card = self::presentDoor($row);

        $names = !$restricted;
        $card['prices'] = array_map(
            static fn(array $p): array => DoorPrice::present($p, $names),
            $this->prices->historyForDoor($id)
        );

        $movements = [];
        foreach ($this->stock->movements($id) as $m) {
            $item = [
                'from_location' => $m['from_location'], 'to_location' => $m['to_location'],
                'from_grade' => $m['from_grade'], 'to_grade' => $m['to_grade'],
                'source' => $m['source'], 'created_at' => Dates::toIso($m['created_at']),
            ];
            if ($names) {
                $item['reason'] = $m['reason'];
                $item['created_by_name'] = $m['created_by_name'];
            }
            $movements[] = $item;
        }
        $card['movements'] = $movements;

        $card['photos'] = array_map(static fn(array $p): array => [
            'id' => (int) $p['id'], 'work_type_name' => $p['work_type_name'], 'created_at' => Dates::toIso($p['created_at']),
            'url' => '/api/v1/photos/' . (int) $p['id'], 'original_url' => '/api/v1/photos/' . (int) $p['id'] . '?variant=original',
        ], $this->stock->photos($id));

        if (!$restricted && $row['location'] === DoorGrade::LOC_SOLD) {
            $s = $this->stock->activeSale($id);
            $card['sale'] = $s === null ? null : [
                'id' => (int) $s['id'], 'sale_price' => bcadd((string) $s['sale_price'], '0', 2), 'buyer' => $s['buyer'],
                'payment_method' => $s['payment_method'], 'created_at' => Dates::toIso($s['created_at']), 'sold_by_name' => $s['seller_name'],
            ];
        }
        return $card;
    }
}
