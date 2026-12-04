<?php
declare(strict_types=1);

namespace App\Services;

use App\Helpers\Format;
use App\Helpers\Money;

/** HTML-шаблон PDF-отчёта «Продажи» в едином стиле раздела 8 (ТЗ 2.2, 23.12). Использует таблицы и показатели ReportHtml. */
final class SalesReportHtml
{
    public static function sales(array $d): string
    {
        $cur = $d['currency'];
        $tz = $d['tz'];
        $showStatus = $d['status'] !== 'active';

        $rows = [];
        $sum = '0.00';
        foreach ($d['items'] as $s) {
            $row = [
                Format::dateTime(str_replace(['T', 'Z'], [' ', ''], (string) $s['created_at']), $tz), $s['door_number'], $s['grade'],
                Format::money($s['sale_price']), (string) ($s['buyer'] ?? ''), $s['payment_method'], (string) $s['seller'],
            ];
            if ($showStatus) {
                $row[] = $s['voided'] ? 'Отменена: ' . (string) $s['void_reason'] : 'Действует';
                if ($s['voided']) {
                    $row['_class'] = 'struck';
                }
            }
            $rows[] = $row;
            if (!$s['voided']) {
                $sum = Money::add($sum, $s['sale_price']);
            }
        }

        $cols = [['t' => 'Дата'], ['t' => 'Дверь'], ['t' => 'Качество'], ['t' => 'Цена, ' . $cur, 'num' => true], ['t' => 'Покупатель'], ['t' => 'Оплата'], ['t' => 'Менеджер']];
        $total = ['Итого по действующим продажам', '', '', Format::money($sum), '', '', ''];
        if ($showStatus) {
            $cols[] = ['t' => 'Статус'];
            $total[] = '';
        }

        $h = ReportHtml::kpi([['Продано дверей', (string) $d['count']], ['Выручка, ' . $cur, Format::money($d['revenue'])], ['Отменено продаж', (string) $d['voided']]]);
        $h .= ReportHtml::table($cols, $rows, $total, 'Продаж за выбранный период нет');
        foreach ([['По качеству', 'Качество', 'by_grade'], ['По менеджерам', 'Менеджер', 'by_manager'], ['По способам оплаты', 'Способ оплаты', 'by_payment']] as [$title, $label, $key]) {
            if (!$d[$key]) {
                continue;
            }
            $g = [];
            foreach ($d[$key] as $r) {
                $g[] = [(string) $r['name'], (string) $r['count'], Format::money($r['revenue'])];
            }
            $h .= '<h2>' . ReportHtml::e($title) . '</h2>';
            $h .= ReportHtml::table([['t' => $label], ['t' => 'Дверей', 'num' => true], ['t' => 'Выручка, ' . $cur, 'num' => true]], $g, ['Итого', (string) $d['count'], Format::money($d['revenue'])]);
        }
        return $h . '<p class="note">В итоги и разбивки входят только действующие продажи; отменённые продажи сохраняются в журнале и показываются, если выбран соответствующий статус.</p>';
    }
}
