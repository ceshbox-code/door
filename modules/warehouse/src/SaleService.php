<?php
declare(strict_types=1);

namespace Modules\Warehouse;

use App\Core\ApiException;
use App\Core\Config;
use App\Core\Tx;
use App\Helpers\Dates;
use App\Helpers\DoorGrade;
use App\Helpers\Input;
use App\Models\DoorSale;
use App\Repositories\DoorSaleRepository;
use App\Repositories\DoorStockRepository;
use App\Validators\StockValidator;
use App\Validators\WorkRecordValidator;
use PDOException;
use App\Services\IdempotencyService;
use App\Services\AuditService;

/**
 * Продажи дверей с малого склада (ТЗ 2.2, 23.7). Цену клиент не передаёт: сервер берёт утверждённую цену двери
 * и сохраняет снимок в продаже. Порядок блокировок: дверь -> цены. Записи продаж не удаляются.
 */
final class SaleService
{
    private DoorSaleRepository $sales;
    private DoorPriceRepository $prices;
    private DoorStockRepository $stock;
    private IdempotencyService $idem;
    private AuditService $audit;

    public function __construct()
    {
        $this->sales = new DoorSaleRepository();
        $this->prices = new DoorPriceRepository();
        $this->stock = new DoorStockRepository();
        $this->idem = new IdempotencyService();
        $this->audit = new AuditService();
    }

    /** Имя менеджера показываем только тем, кто видит все продажи. */
    private static function seesAll(array $actor): bool
    {
        return $actor['role'] !== 'manager';
    }

    /** @return array{status:int,data:array,replayed:bool} */
    public function create(array $actor, array $input, string $idemKey, string $ip): array
    {
        if (!IdempotencyService::validKey($idemKey)) {
            throw new ApiException('IDEMPOTENCY_KEY_INVALID', 'Idempotency-Key: от 8 до 100 символов (буквы, цифры, . _ : -)', 400);
        }
        $d = StockValidator::sale($input);
        $actorId = (int) $actor['id'];
        $hash = IdempotencyService::hash($d);

        return Tx::run(function () use ($actor, $actorId, $d, $idemKey, $hash, $ip) {
            $cached = $this->idem->begin($actorId, $idemKey, 'door_sale.create', $hash);
            if ($cached !== null) {
                return ['status' => (int) $cached['status'], 'data' => $cached['data'], 'replayed' => true];
            }

            $door = $this->stock->lockDoor($d['door_id']);
            if ($door === null) {
                throw new ApiException('DOOR_NOT_FOUND', 'Дверь не найдена', 404);
            }
            if ($door['location'] === DoorGrade::LOC_SOLD) {
                throw new ApiException('DOOR_ALREADY_SOLD', 'Эта дверь уже продана', 409);
            }
            if ($door['location'] !== DoorGrade::LOC_SMALL) {
                throw new ApiException('DOOR_NOT_ON_SMALL_WAREHOUSE', 'Продать можно только дверь с малого склада', 409);
            }
            $price = $this->prices->lockApprovedForDoor((int) $door['id']);
            if ($price === null) {
                throw new ApiException('PRICE_NOT_APPROVED', 'Для двери нет утверждённой цены. Предложите цену и дождитесь решения директора.', 409);
            }

            $now = Dates::nowUtc();
            try {
                $saleId = $this->sales->insert([
                    'door_id' => (int) $door['id'], 'price_id' => (int) $price['id'],
                    'sale_price' => bcadd((string) $price['price'], '0', 2),
                    'buyer' => $d['buyer'], 'payment_method' => $d['payment_method'], 'comment' => $d['comment'],
                    'sold_by' => $actorId, 'created_at' => $now,
                ]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {            // уникальный индекс: одна действующая продажа на дверь
                    throw new ApiException('DOOR_ALREADY_SOLD', 'Эта дверь уже продана', 409);
                }
                throw $e;
            }
            $this->sales->setDoorLocation((int) $door['id'], DoorGrade::LOC_SOLD);
            $movementId = $this->sales->insertMovement([
                'door_id' => (int) $door['id'], 'from_location' => DoorGrade::LOC_SMALL, 'to_location' => DoorGrade::LOC_SOLD,
                'from_grade' => $door['grade'], 'to_grade' => $door['grade'], 'source' => 'sale',
                'sale_id' => $saleId, 'reason' => null, 'created_by' => $actorId, 'created_at' => $now,
            ]);
            $this->audit->log($actorId, 'sale.create', 'door_sale', $saleId, null, [
                'door_id' => (int) $door['id'], 'door_number' => $door['number'], 'price_id' => (int) $price['id'],
                'sale_price' => bcadd((string) $price['price'], '0', 2), 'payment_method' => $d['payment_method'],
                'buyer' => $d['buyer'], 'movement_id' => $movementId,
            ], null, $ip);

            $presented = DoorSale::present($this->sales->findDetailed($saleId), self::seesAll($actor));
            $this->idem->complete($actorId, $idemKey, $saleId, 201, $presented);
            return ['status' => 201, 'data' => $presented, 'replayed' => false];
        });
    }

    /** Отмена своей продажи с причиной: запись остаётся, дверь возвращается на малый склад (ТЗ 23.7 п.6). */
    public function void(array $actor, int $id, array $input, string $ip): array
    {
        $reason = WorkRecordValidator::reason($input);
        $actorId = (int) $actor['id'];
        $peek = $id > 0 ? $this->sales->find($id) : null;
        if ($peek === null || (int) $peek['sold_by'] !== $actorId) {         // чужую продажу не раскрываем
            throw new ApiException('SALE_NOT_FOUND', 'Продажа не найдена', 404);
        }

        return Tx::run(function () use ($actor, $actorId, $id, $peek, $reason, $ip) {
            $door = $this->stock->lockDoor((int) $peek['door_id']);
            $sale = $this->sales->lock($id);
            if ($door === null || $sale === null || (int) $sale['sold_by'] !== $actorId) {
                throw new ApiException('SALE_NOT_FOUND', 'Продажа не найдена', 404);
            }
            if ($sale['voided_at'] !== null) {
                throw new ApiException('SALE_ALREADY_VOIDED', 'Продажа уже отменена', 409);
            }
            $now = Dates::nowUtc();
            if (!$this->sales->markVoided($id, $actorId, $now, $reason)) {
                throw new ApiException('SALE_ALREADY_VOIDED', 'Продажа уже отменена', 409);
            }
            $this->sales->setDoorLocation((int) $door['id'], DoorGrade::LOC_SMALL);
            $movementId = $this->sales->insertMovement([
                'door_id' => (int) $door['id'], 'from_location' => DoorGrade::LOC_SOLD, 'to_location' => DoorGrade::LOC_SMALL,
                'from_grade' => $door['grade'], 'to_grade' => $door['grade'], 'source' => 'sale_void',
                'sale_id' => $id, 'reason' => $reason, 'created_by' => $actorId, 'created_at' => $now,
            ]);
            $this->audit->log($actorId, 'sale.void', 'door_sale', $id,
                ['voided' => false], ['voided' => true, 'door_id' => (int) $door['id'], 'movement_id' => $movementId], $reason, $ip);
            return DoorSale::present($this->sales->findDetailed($id), self::seesAll($actor));
        });
    }

    public function list(array $actor, array $query): array
    {
        $f = StockValidator::saleFilters($query, (string) Config::get('app.timezone', 'UTC'));
        if (!self::seesAll($actor)) {
            $f['seller_id'] = (int) $actor['id'];                 // менеджер — только свои продажи
        }
        [$page, $per] = Input::paging($query, 50, 200);
        [$rows, $total, $sum] = $this->sales->search($f, $per, ($page - 1) * $per);
        $seesAll = self::seesAll($actor);
        return [
            'items' => array_map(static fn(array $r): array => DoorSale::present($r, $seesAll), $rows),
            'total' => $total, 'page' => $page, 'per_page' => $per,
            'summary' => $sum,
        ];
    }
}
