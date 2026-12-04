<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Core\ApiException;
use App\Helpers\PriceState;
use App\Validators\StockValidator;
use PHPUnit\Framework\TestCase;

/** Чистая логика склада, цен и продаж (без БД): ТЗ 2.2, 23.6–23.7. Если в проекте другое пространство имён тестов — поправьте namespace. */
final class StockLogicTest extends TestCase
{
    private function errors(callable $fn): array
    {
        try {
            $fn();
        } catch (ApiException $e) {
            $this->assertSame(422, $e->httpStatus);
            return $e->details ?? [];
        }
        $this->fail('Ожидалась ошибка валидации');
    }

    public function testPriceStatePriority(): void
    {
        $this->assertSame('none', PriceState::resolve([]));
        $this->assertSame('pending', PriceState::resolve(['pending_price_id' => 5, 'approved_price_id' => 4]));
        $this->assertSame('approved', PriceState::resolve(['approved_price_id' => 4, 'latest_status' => 'rejected']));
        $this->assertSame('rejected', PriceState::resolve(['latest_status' => 'rejected']));
        $this->assertSame('none', PriceState::resolve(['latest_status' => 'cancelled']));
        $this->assertSame('none', PriceState::resolve(['latest_status' => 'superseded']));
    }

    public function testCanSellOnlyOnSmallWarehouseWithApprovedPrice(): void
    {
        $this->assertTrue(PriceState::canSell('small_warehouse', true));
        $this->assertFalse(PriceState::canSell('small_warehouse', false));
        $this->assertFalse(PriceState::canSell('main_warehouse', true));
        $this->assertFalse(PriceState::canSell('sold', true));
    }

    public function testPriceProposalNormalizesAndRequiresPositive(): void
    {
        $d = StockValidator::priceProposal(['door_id' => '12', 'price' => '1500.5']);
        $this->assertSame(12, $d['door_id']);
        $this->assertSame('1500.50', $d['price']);
        foreach ([0, '0', '0.00', -5, 'abc', '12.345', null, '', 12345678] as $bad) {
            $err = $this->errors(static fn() => StockValidator::priceProposal(['door_id' => 1, 'price' => $bad]));
            $this->assertArrayHasKey('price', $err, 'цена: ' . var_export($bad, true));
        }
        $this->assertArrayHasKey('door_id', $this->errors(static fn() => StockValidator::priceProposal(['price' => 100])));
    }

    public function testSaleRejectsClientSuppliedPrice(): void
    {
        $ok = StockValidator::sale(['door_id' => 3, 'payment_method' => 'Наличные', 'buyer' => ' Иванов ']);
        $this->assertSame(3, $ok['door_id']);
        $this->assertSame('Иванов', $ok['buyer']);
        $this->assertNull($ok['comment']);
        foreach (['price', 'sale_price', 'price_id', 'discount', 'amount'] as $field) {
            $err = $this->errors(static fn() => StockValidator::sale(['door_id' => 3, 'payment_method' => 'Карта', $field => 1]));
            $this->assertArrayHasKey($field, $err, $field);
        }
    }

    public function testSaleRequiresDoorAndPaymentMethod(): void
    {
        $err = $this->errors(static fn() => StockValidator::sale([]));
        $this->assertArrayHasKey('door_id', $err);
        $this->assertArrayHasKey('payment_method', $err);
        $err = $this->errors(static fn() => StockValidator::sale(['door_id' => 1, 'payment_method' => str_repeat('я', 41)]));
        $this->assertArrayHasKey('payment_method', $err);
    }

    public function testStockFiltersForceSmallWarehouseForManager(): void
    {
        $f = StockValidator::stockFilters(['location' => 'main_warehouse', 'grade' => 'restored'], true);
        $this->assertSame('small_warehouse', $f['location']);          // параметр менеджера игнорируется
        $this->assertSame('restored', $f['grade']);
        $f = StockValidator::stockFilters(['location' => 'sold'], false);
        $this->assertSame('sold', $f['location']);
        $f = StockValidator::stockFilters([], false);
        $this->assertSame('small_warehouse', $f['location']);
    }

    public function testStockFiltersRejectBadValues(): void
    {
        $err = $this->errors(static fn() => StockValidator::stockFilters(['location' => 'moon', 'grade' => 'gold', 'price_state' => 'x', 'q' => 'D-1; DROP'], false));
        foreach (['location', 'grade', 'price_state', 'q'] as $k) {
            $this->assertArrayHasKey($k, $err, $k);
        }
    }

    public function testSaleFiltersConvertLocalDaysToUtc(): void
    {
        $f = StockValidator::saleFilters(['date_from' => '2026-12-01', 'date_to' => '2026-12-02', 'status' => 'active', 'q' => 'd-000012'], 'Europe/Moscow');
        $this->assertSame('2026-11-30 21:00:00', $f['from_utc']);
        $this->assertSame('2026-12-02 21:00:00', $f['to_utc']);          // конец периода включительно: начало следующего дня
        $this->assertSame('active', $f['status']);
        $this->assertSame('D-000012', $f['door_number']);
        $this->assertSame('all', StockValidator::saleFilters([], 'UTC')['status']);
    }

    public function testSaleFiltersRejectReversedPeriod(): void
    {
        $err = $this->errors(static fn() => StockValidator::saleFilters(['date_from' => '2026-12-05', 'date_to' => '2026-12-01'], 'UTC'));
        $this->assertArrayHasKey('date_to', $err);
        $err = $this->errors(static fn() => StockValidator::saleFilters(['date_from' => '2026-13-40', 'status' => 'zzz'], 'UTC'));
        $this->assertArrayHasKey('date_from', $err);
        $this->assertArrayHasKey('status', $err);
    }
}
