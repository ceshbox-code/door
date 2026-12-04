<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Core\ApiException;
use App\Helpers\Format;
use App\Services\SalesReportHtml;
use App\Services\SalesReportService;
use PHPUnit\Framework\TestCase;

/** Чистая логика отчётов по складу и продажам (без БД): ТЗ 2.2, 23.12. Если в проекте другое пространство имён тестов — поправьте namespace. */
final class SalesReportTest extends TestCase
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

    public function testFiltersDefaults(): void
    {
        $this->assertSame(['grade' => null, 'seller_id' => null, 'status' => 'active', 'location' => 'stock'], SalesReportService::filters([]));
        $f = SalesReportService::filters(['grade' => 'Restored', 'seller_id' => '5', 'status' => 'all', 'location' => 'small_warehouse']);
        $this->assertSame('restored', $f['grade']);
        $this->assertSame(5, $f['seller_id']);
        $this->assertSame('all', $f['status']);
        $this->assertSame('small_warehouse', $f['location']);
    }

    public function testFiltersRejectBadValues(): void
    {
        $err = $this->errors(static fn() => SalesReportService::filters(['grade' => 'gold', 'seller_id' => 'x', 'status' => 'posted', 'location' => 'moon']));
        foreach (['grade', 'seller_id', 'status', 'location'] as $k) {
            $this->assertArrayHasKey($k, $err, $k);
        }
    }

    public function testDatasetNames(): void
    {
        foreach (['sales', 'stock', 'stock-summary'] as $n) {
            $this->assertTrue(SalesReportService::isDataset($n), $n);
        }
        foreach (['works', 'payments', 'balances', '', 'sales '] as $n) {
            $this->assertFalse(SalesReportService::isDataset($n), $n);
        }
    }

    private function data(string $status): array
    {
        $sale = static fn(int $id, string $price, bool $voided, string $buyer): array => [
            'id' => $id, 'created_at' => '2026-12-02 10:00:00', 'door_number' => 'D-00000' . $id, 'grade' => 'Восстановленная',
            'sale_price' => $price, 'buyer' => $buyer, 'payment_method' => 'Наличные', 'seller' => 'Менеджер', 'status' => $voided ? 'Отменена' : 'Действует',
            'void_reason' => $voided ? 'Отказ' : null, 'comment' => null, 'voided' => $voided,
        ];
        return [
            'org' => 'ООО Тест', 'title' => 'Продажи', 'period' => 'Декабрь', 'filters' => [], 'generated' => '03.12.2026 10:00', 'tz' => 'Europe/Moscow', 'currency' => '₽',
            'status' => $status, 'count' => 2, 'revenue' => '7500.00', 'voided' => 1,
            'items' => [$sale(1, '4500.00', false, '<b>Иванов</b>'), $sale(2, '3000.00', false, 'Петров'), $sale(3, '9999.00', true, 'Сидоров')],
            'by_grade' => [['name' => 'Восстановленная', 'count' => 2, 'revenue' => '7500.00']], 'by_manager' => [['name' => 'Менеджер', 'count' => 2, 'revenue' => '7500.00']], 'by_payment' => [],
        ];
    }

    public function testHtmlTotalsCountOnlyActiveSalesAndEscapeText(): void
    {
        $h = SalesReportHtml::sales($this->data('all'));
        $this->assertStringContainsString(Format::money('7500.00'), $h);        // итог по действующим: 4500 + 3000, без отменённой
        $this->assertStringNotContainsString(Format::money('17499.00'), $h);
        $this->assertStringContainsString('&lt;b&gt;Иванов&lt;/b&gt;', $h);     // текст экранируется
        $this->assertStringNotContainsString('<b>Иванов</b>', $h);
        $this->assertStringContainsString('class="struck"', $h);                // отменённая продажа показана зачёркнутой
        $this->assertStringContainsString('Отменена: Отказ', $h);
        $this->assertStringContainsString('По качеству', $h);
        $this->assertStringContainsString('По менеджерам', $h);
        $this->assertStringNotContainsString('По способам оплаты', $h);         // пустая разбивка не выводится
    }

    public function testHtmlActiveOnlyHasNoStatusColumn(): void
    {
        $d = $this->data('active');
        $d['items'] = array_slice($d['items'], 0, 2);
        $h = SalesReportHtml::sales($d);
        $this->assertStringNotContainsString('Статус', $h);
        $this->assertStringNotContainsString('struck', $h);
    }

    public function testHtmlEmptyPeriod(): void
    {
        $d = $this->data('active');
        $d['items'] = [];
        $d['count'] = 0;
        $d['revenue'] = '0.00';
        $d['voided'] = 0;
        $d['by_grade'] = $d['by_manager'] = [];
        $this->assertStringContainsString('Продаж за выбранный период нет', SalesReportHtml::sales($d));
    }
}
