<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Tx;
use App\Helpers\Dates;
use App\Helpers\DoorGrade;
use App\Helpers\Input;
use App\Models\DoorPrice;
use App\Repositories\DoorPriceRepository;
use App\Repositories\DoorStockRepository;
use App\Validators\StockValidator;
use App\Validators\WorkRecordValidator;
use PDOException;

/**
 * Цены на двери малого склада (ТЗ 2.2, 23.6): предлагает менеджер, утверждает или отклоняет директор.
 * Порядок блокировок: дверь -> цены. Записи цен не удаляются и не редактируются.
 */
final class PriceService
{
    private DoorPriceRepository $prices;
    private DoorStockRepository $stock;
    private AuditService $audit;

    public function __construct()
    {
        $this->prices = new DoorPriceRepository();
        $this->stock = new DoorStockRepository();
        $this->audit = new AuditService();
    }

    /** Менеджеру имена сотрудников не показываются (ТЗ 23.5). */
    private static function withNames(array $actor): bool
    {
        return $actor['role'] !== 'manager';
    }

    public function propose(array $actor, array $input, string $ip): array
    {
        $d = StockValidator::priceProposal($input);
        $actorId = (int) $actor['id'];

        return Tx::run(function () use ($d, $actorId, $actor, $ip) {
            $door = $this->stock->lockDoor($d['door_id']);
            if ($door === null) {
                throw new ApiException('DOOR_NOT_FOUND', 'Дверь не найдена', 404);
            }
            if ($door['location'] === DoorGrade::LOC_SOLD) {
                throw new ApiException('DOOR_ALREADY_SOLD', 'Дверь уже продана', 409);
            }
            if ($door['location'] !== DoorGrade::LOC_SMALL) {
                throw new ApiException('DOOR_NOT_ON_SMALL_WAREHOUSE', 'Цену можно назначить только двери на малом складе', 409);
            }
            try {
                $id = $this->prices->insert((int) $door['id'], $d['price'], $actorId, Dates::nowUtc());
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {         // уникальный индекс: одна цена на утверждении на дверь
                    throw new ApiException('PRICE_ALREADY_PENDING', 'На эту дверь уже предложена цена, ожидающая решения директора', 409);
                }
                throw $e;
            }
            $this->audit->log($actorId, 'door_price.propose', 'door_price', $id, null,
                ['door_id' => (int) $door['id'], 'door_number' => $door['number'], 'price' => $d['price']], null, $ip);
            return DoorPrice::present($this->prices->findDetailed($id), self::withNames($actor));
        });
    }

    public function approve(array $actor, int $id, string $ip): array
    {
        $actorId = (int) $actor['id'];
        $peek = $id > 0 ? $this->prices->findDetailed($id) : null;
        if ($peek === null) {
            throw new ApiException('PRICE_NOT_FOUND', 'Цена не найдена', 404);
        }

        return Tx::run(function () use ($actorId, $actor, $id, $peek, $ip) {
            $door = $this->stock->lockDoor((int) $peek['door_id']);                 // сначала дверь, затем цены
            $price = $this->prices->lock($id);
            if ($door === null || $price === null) {
                throw new ApiException('PRICE_NOT_FOUND', 'Цена не найдена', 404);
            }
            if ($price['status'] !== 'pending') {
                throw new ApiException('PRICE_NOT_PENDING', 'Цена уже обработана или отменена', 409);
            }
            if ($door['location'] !== DoorGrade::LOC_SMALL) {
                throw new ApiException('DOOR_NOT_ON_SMALL_WAREHOUSE', 'Дверь больше не на малом складе', 409);
            }
            $now = Dates::nowUtc();
            $replaced = $this->prices->supersedeApproved((int) $door['id'], $now);
            if (!$this->prices->markApproved($id, $actorId, $now)) {
                throw new ApiException('PRICE_NOT_PENDING', 'Цена уже обработана или отменена', 409);
            }
            $this->audit->log($actorId, 'door_price.approve', 'door_price', $id,
                ['status' => 'pending'],
                ['status' => 'approved', 'door_id' => (int) $door['id'], 'price' => bcadd((string) $price['price'], '0', 2), 'superseded_price_ids' => $replaced],
                null, $ip);
            foreach ($replaced as $oldId) {
                $this->audit->log($actorId, 'door_price.supersede', 'door_price', $oldId,
                    ['status' => 'approved'], ['status' => 'superseded', 'by_price_id' => $id], null, $ip);
            }
            return DoorPrice::present($this->prices->findDetailed($id), self::withNames($actor));
        });
    }

    public function reject(array $actor, int $id, array $input, string $ip): array
    {
        $reason = WorkRecordValidator::reason($input);
        $actorId = (int) $actor['id'];
        $peek = $id > 0 ? $this->prices->findDetailed($id) : null;
        if ($peek === null) {
            throw new ApiException('PRICE_NOT_FOUND', 'Цена не найдена', 404);
        }

        return Tx::run(function () use ($actorId, $actor, $id, $peek, $reason, $ip) {
            $door = $this->stock->lockDoor((int) $peek['door_id']);
            $price = $this->prices->lock($id);
            if ($door === null || $price === null) {
                throw new ApiException('PRICE_NOT_FOUND', 'Цена не найдена', 404);
            }
            if ($price['status'] !== 'pending') {
                throw new ApiException('PRICE_NOT_PENDING', 'Цена уже обработана или отменена', 409);
            }
            if (!$this->prices->markRejected($id, $actorId, Dates::nowUtc(), $reason)) {
                throw new ApiException('PRICE_NOT_PENDING', 'Цена уже обработана или отменена', 409);
            }
            $this->audit->log($actorId, 'door_price.reject', 'door_price', $id,
                ['status' => 'pending'], ['status' => 'rejected', 'door_id' => (int) $door['id']], $reason, $ip);
            return DoorPrice::present($this->prices->findDetailed($id), self::withNames($actor));
        });
    }

    public function list(array $actor, array $query): array
    {
        $f = StockValidator::priceFilters($query);
        $f['small_only'] = $actor['role'] === 'manager';           // менеджер видит цены только дверей малого склада
        [$page, $per] = Input::paging($query, 50, 200);
        [$rows, $total] = $this->prices->search($f, $per, ($page - 1) * $per);
        $names = self::withNames($actor);
        return [
            'items' => array_map(static fn(array $r): array => DoorPrice::present($r, $names), $rows),
            'total' => $total, 'page' => $page, 'per_page' => $per,
        ];
    }

    public function pendingCount(): int
    {
        return $this->prices->countPending();
    }
}
