<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Config;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\AuditService;
use App\Services\ExportService;
use App\Services\PdfService;
use App\Services\ReportFilters;
use App\Services\ReportHtml;
use App\Services\ReportService;
use Throwable;

/** Экспорт PDF / CSV / XLSX (ТЗ 12.10). Учитывает фильтры запроса и права пользователя; формирует файл на сервере. */
final class ExportController extends BaseController
{
    private ReportService $reports;
    private ExportService $export;
    private AuditService $audit;

    public function __construct()
    {
        $this->reports = new ReportService();
        $this->export = new ExportService();
        $this->audit = new AuditService();
    }

    // ----------------------------------------------------------------- PDF

    public function production(Request $r): Response
    {
        $f = ReportFilters::fromQuery($r->query);
        $d = $this->reports->production($f);
        return $this->pdf($r, 'production', $d, ReportHtml::production($d), 'P', ['filters' => ReportFilters::describe($f)]);
    }

    /** PDF «Отчёт по мастерам»: только работы, назначенные вошедшему менеджеру, без расценок и сумм (ТЗ 2.3). */
    public function masters(Request $r): Response
    {
        $f = ReportFilters::fromQuery($r->query);
        $status = isset($r->query['review_status']) && is_string($r->query['review_status']) && $r->query['review_status'] !== ''
            ? $r->query['review_status'] : 'all';
        if (!in_array($status, ['pending', 'accepted', 'rejected', 'all'], true)) {
            throw new ApiException('VALIDATION_ERROR', 'Проверьте введённые данные', 422, ['review_status' => 'pending, accepted, rejected или all']);
        }
        $d = $this->reports->masters($f, $r->user, $status);
        return $this->pdf($r, 'masters', $d, ReportHtml::masters($d), 'P',
            ['filters' => ReportFilters::describe($f), 'review_status' => $status, 'records' => count($d['items'])]);
    }

    /** PDF «Продажи» (ТЗ 2.2, 23.12): период, качество, менеджер, статус. */
    public function sales(Request $r): Response
    {
        $f = ReportFilters::fromQuery($r->query);
        $x = \App\Services\SalesReportService::filters($r->query);
        $d = (new \App\Services\SalesReportService())->sales($f, $x);
        return $this->pdf($r, 'sales', $d, \App\Services\SalesReportHtml::sales($d), 'L',
            ['filters' => ReportFilters::describe($f), 'grade' => $x['grade'], 'seller_id' => $x['seller_id'], 'status' => $x['status']]);
    }

    public function payments(Request $r): Response
    {
        $f = ReportFilters::fromQuery($r->query);
        $status = isset($r->query['status']) && is_string($r->query['status']) ? $r->query['status'] : 'posted';
        if (!in_array($status, ['posted', 'draft', 'cancelled', 'all'], true)) {
            throw new ApiException('VALIDATION_ERROR', 'Проверьте введённые данные', 422, ['status' => 'posted, draft, cancelled или all']);
        }
        $d = $this->reports->payments($f, $status);
        return $this->pdf($r, 'payments', $d, ReportHtml::payments($d), 'L', ['filters' => ReportFilters::describe($f), 'status' => $status]);
    }

    public function finance(Request $r): Response
    {
        $f = ReportFilters::fromQuery($r->query);
        $d = $this->reports->finance($f);
        return $this->pdf($r, 'finance', $d, ReportHtml::finance($d), 'P', ['filters' => ReportFilters::describe($f)]);
    }

    public function photos(Request $r): Response
    {
        $f = ReportFilters::fromQuery($r->query);
        $d = $this->reports->photos($f);
        return $this->pdf($r, 'photos', $d, ReportHtml::photos($d), 'P', ['filters' => ReportFilters::describe($f), 'records' => count($d['items'])]);
    }

    /** Расчётный лист: исполнитель — только свой подтверждённый; администратор и директор — по правам (проверка в сервисе). */
    public function payslip(Request $r): Response
    {
        $id = self::id($r, 'Расчёт не найден');
        $d = $this->reports->payslip($r->user, $id);
        return $this->pdf($r, 'payslip', $d, ReportHtml::payslip($d), 'P', ['payroll_run_id' => $id], 'payslip_' . $id);
    }

    // ------------------------------------------------------- PDF табличных наборов и CSV расчётного листа

    public function table(Request $r): Response
    {
        [$name, $f, $ds] = $this->dataset($r);
        return $this->datasetPdf($r, $name, $f, $ds);
    }

    /** Менеджер: только малый склад. Фильтры из запроса не берутся. */
    public function myStock(Request $r): Response
    {
        $f = ReportFilters::fromQuery(['period' => 'this_month']);
        $x = \App\Services\SalesReportService::filters(['location' => 'small_warehouse']);
        return $this->datasetPdf($r, 'stock', $f, (new \App\Services\SalesReportService())->dataset('stock', $f, $x));
    }

    /** Менеджер: только свои продажи — продавец берётся из сессии, а не из запроса. */
    public function mySales(Request $r): Response
    {
        $f = ReportFilters::fromQuery(array_intersect_key($r->query, ['date_from' => 1, 'date_to' => 1]));
        $x = \App\Services\SalesReportService::filters(['seller_id' => (string) $r->user['id'], 'status' => 'all']);
        return $this->datasetPdf($r, 'sales', $f, (new \App\Services\SalesReportService())->dataset('sales', $f, $x));
    }

    private function datasetPdf(Request $r, string $name, array $f, \App\Services\Dataset $ds): Response
    {
        if (count($ds->rows) > 5000) {
            throw new ApiException('REPORT_TOO_LARGE', 'Для PDF слишком много строк (максимум 5000). Сузьте период или скачайте CSV.', 422);
        }
        $tz = (string) Config::get('app.timezone', 'UTC');
        $num = ['int', 'money', 'qty'];
        $cell = static function (string $type, $v) use ($tz): string {
            // текст — без «апострофа от формул», он нужен только для Excel
            return $type === 'text' ? (string) $v : \App\Services\CsvWriter::cell($type, $v, 'comma', $tz);
        };
        $cols = array_map(static fn(array $c): array => ['t' => $c['title'], 'num' => in_array($c['type'], $num, true)], $ds->columns);
        $rows = [];
        foreach ($ds->rows as $row) {
            $rows[] = array_map(static fn(array $c): string => $cell($c['type'], $row[$c['key']] ?? null), $ds->columns);
        }
        $total = null;
        if ($ds->totals !== null) {
            $total = [];
            foreach ($ds->columns as $i => $c) {
                $total[] = array_key_exists($c['key'], $ds->totals) ? $cell($c['type'], $ds->totals[$c['key']]) : ($i === 0 ? 'ИТОГО' : '');
            }
        }
        $data = $this->reports->base($ds->title, $f);
        $data['filters'] = [];
        $html = '';
        foreach ($ds->meta as $line) {
            $html .= '<div class="sub">' . ReportHtml::e($line) . '</div>';
        }
        $html .= ReportHtml::table($cols, $rows, $total);
        return $this->pdf($r, $name, $data, $html, count($cols) > 6 ? 'L' : 'P', ['rows' => count($rows)]);
    }

    /** Права те же, что у PDF расчётного листа: их проверяет ReportService::payslip. */
    public function payslipCsv(Request $r): Response
    {
        $id = self::id($r, 'Расчёт не найден');
        $d = $this->reports->payslip($r->user, $id);
        $cols = [];
        foreach ([['date', 'Дата', 'datetime'], ['door', 'Дверь', 'text'], ['work', 'Вид работы', 'text'], ['qty', 'Количество', 'qty'],
            ['unit', 'Ед.', 'text'], ['price', 'Расценка', 'money'], ['sum', 'Сумма', 'money']] as [$key, $title, $type]) {
            $cols[] = ['key' => $key, 'title' => $title, 'type' => $type];
        }
        $rows = [];
        foreach ($d['run']['items'] as $it) {
            $rows[] = [
                'date' => gmdate('Y-m-d H:i:s', (int) strtotime((string) $it['completed_at'])), 'door' => $it['door_number'],
                'work' => $it['work_type_name'] . ($it['voided'] ? ' (аннулирована, в итог не входит)' : ''),
                'qty' => $it['quantity'], 'unit' => $it['unit'], 'price' => $it['unit_price'], 'sum' => $it['voided'] ? null : $it['total_amount'],
            ];
        }
        $s = $d['summary'];
        foreach (['Начислено по расчёту' => 'accrued', 'Корректировки' => 'adjustments', 'Итого начислений' => 'total_accrued',
            'Выплачено' => 'paid', 'Остаток к выплате' => 'remaining', 'Переплата' => 'overpayment'] as $label => $key) {
            $rows[] = ['work' => $label, 'sum' => $s[$key]];
        }
        $ds = new \App\Services\Dataset('Расчётный лист', $cols, $rows);
        $this->audit->log((int) $r->user['id'], 'report.export', 'report', null, null,
            ['report' => 'payslip', 'format' => 'csv', 'payroll_run_id' => $id], null, $r->ip);
        return Response::download($this->export->csv($ds, 'comma'), 'text/csv; charset=utf-8', 'payslip_' . $id . '_' . gmdate('Ymd-His') . '.csv');
    }

    private function pdf(Request $r, string $report, array $data, string $html, string $orientation, array $audit, ?string $name = null): Response
    {
        @set_time_limit(180);
        try {
            $bytes = PdfService::render($data, $html, $orientation);
        } catch (Throwable $e) {
            Logger::error('Ошибка формирования PDF', ['report' => $report, 'error' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            throw new ApiException('REPORT_FAILED', 'Не удалось сформировать PDF. Повторите попытку или уменьшите период.', 500,
                Config::get('app.debug') ? ['reason' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()] : null);
        }
        $this->audit->log((int) $r->user['id'], 'report.export', 'report', null, null, ['report' => $report, 'format' => 'pdf'] + $audit, null, $r->ip);
        return Response::download($bytes, 'application/pdf', ($name ?? ('report_' . $report)) . '_' . gmdate('Ymd-His') . '.pdf');
    }

    // ----------------------------------------------------------------- CSV / XLSX

    private function dataset(Request $r): array
    {
        $name = isset($r->query['dataset']) && is_string($r->query['dataset']) && $r->query['dataset'] !== '' ? $r->query['dataset'] : 'works';
        $f = ReportFilters::fromQuery($r->query);
        if (\App\Services\SalesReportService::isDataset($name)) {         // ТЗ 2.2, 23.12: продажи и остатки по складам
            return [$name, $f, (new \App\Services\SalesReportService())->dataset($name, $f, \App\Services\SalesReportService::filters($r->query))];
        }
        return [$name, $f, $this->export->dataset($name, $f, $r->query)];
    }

    public function csv(Request $r): Response
    {
        @set_time_limit(120);
        [$name, $f, $ds] = $this->dataset($r);
        $decimal = isset($r->query['decimal']) && $r->query['decimal'] === 'dot' ? 'dot' : 'comma';
        $bytes = $this->export->csv($ds, $decimal);
        $this->audit->log((int) $r->user['id'], 'report.export', 'report', null, null,
            ['report' => $name, 'format' => 'csv', 'rows' => count($ds->rows), 'filters' => ReportFilters::describe($f)], null, $r->ip);
        return Response::download($bytes, 'text/csv; charset=utf-8', $name . '_' . gmdate('Ymd-His') . '.csv');
    }

    public function xlsx(Request $r): Response
    {
        @set_time_limit(180);
        [$name, $f, $ds] = $this->dataset($r);
        try {
            $bytes = $this->export->xlsx($ds);
        } catch (Throwable $e) {
            Logger::error('Ошибка формирования XLSX', ['dataset' => $name, 'error' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            throw new ApiException('REPORT_FAILED', 'Не удалось сформировать файл XLSX. Повторите попытку или уменьшите период.', 500,
                Config::get('app.debug') ? ['reason' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()] : null);
        }
        $this->audit->log((int) $r->user['id'], 'report.export', 'report', null, null,
            ['report' => $name, 'format' => 'xlsx', 'rows' => count($ds->rows), 'filters' => ReportFilters::describe($f)], null, $r->ip);
        return Response::download($bytes, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $name . '_' . gmdate('Ymd-His') . '.xlsx');
    }
}
