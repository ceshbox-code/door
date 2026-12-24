<?php
declare(strict_types=1);

namespace Modules\Notifications;

use App\Helpers\Format;

/**
 * Правила уведомлений (ТЗ 2.3): какие события аудита порождают уведомления, кому они адресованы и какой у них текст.
 * Чистая логика без БД; проверяется tests/Unit/NotificationRulesTest.php.
 *
 * События берутся из журнала аудита, поэтому уведомление появляется ровно там и тогда, где действие записано в аудит
 * (внутри той же транзакции), а при откате операции откатывается и уведомление.
 *
 * Кому:
 *  - назначенный менеджер: сданные и исправленные работы с дверью (ТЗ 2.3);
 *  - директор: сданные и исправленные работы, предложенные цены, продажи и их отмена;
 *  - администратор (owner): продажи и их отмена;
 *  - мастер: решение по его работе (принята, отклонена, аннулирована), проведённая выплата;
 *  - менеджер: решение директора по предложенной им цене.
 * Автор действия уведомление о собственном действии не получает.
 */
final class NotificationRules
{
    /** действие аудита => [тип уведомления, вид контекста] */
    private const MAP = [
        'work_record.create'   => ['work_submitted', 'work'],
        'work_record.resubmit' => ['work_resubmitted', 'work'],
        'work_record.accept'   => ['work_accepted', 'work'],
        'work_record.reject'   => ['work_rejected', 'work'],
        'work_record.void'     => ['work_voided', 'work'],
        'door_price.propose'   => ['price_proposed', 'price'],
        'door_price.approve'   => ['price_approved', 'price'],
        'door_price.reject'    => ['price_rejected', 'price'],
        'sale.create'          => ['sale_created', 'sale'],
        'sale.void'            => ['sale_voided', 'sale'],
        'payment.post'         => ['payment_posted', 'payment'],
    ];

    /** Названия типов для интерфейса (подписи фильтров и значков). */
    public const TYPE_NAMES = [
        'work_submitted' => 'Работа сдана', 'work_resubmitted' => 'Работа исправлена', 'work_accepted' => 'Работа принята',
        'work_rejected' => 'Работа отклонена', 'work_voided' => 'Работа аннулирована', 'price_proposed' => 'Цена на утверждение',
        'price_approved' => 'Цена утверждена', 'price_rejected' => 'Цена отклонена', 'sale_created' => 'Продажа',
        'sale_voided' => 'Продажа отменена', 'payment_posted' => 'Выплата', 'test' => 'Проверка',
    ];

    public static function handles(string $action): bool
    {
        return isset(self::MAP[$action]);
    }

    public static function typeOf(string $action): ?string
    {
        return self::MAP[$action][0] ?? null;
    }

    /** Вид контекста, который нужно собрать из БД: work | price | sale | payment. */
    public static function kindOf(string $action): ?string
    {
        return self::MAP[$action][1] ?? null;
    }

    private static function rub(?string $v): string
    {
        return Format::money((string) ($v ?? '0')) . ' ₽';
    }

    private static function cut(string $s, int $max): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }

    /**
     * @param array<string,mixed> $c контекст: executor_id, executor_name, type_name, door_number, amount, reason, can_fix,
     *                               price, manager_id, manager_name, seller_name, payee_id, review_manager_id
     * @return array{type:string,title:string,body:string,link:string,roles:string[],user_ids:int[]}|null
     */
    public static function build(string $action, array $c): ?array
    {
        $type = self::typeOf($action);
        if ($type === null) {
            return null;
        }
        $door = isset($c['door_number']) && $c['door_number'] !== '' ? ', дверь ' . $c['door_number'] : '';
        $work = (string) ($c['type_name'] ?? 'Работа') . $door;
        $reason = trim((string) ($c['reason'] ?? ''));
        $who = (string) ($c['executor_name'] ?? '');
        $doorOnly = isset($c['door_number']) && $c['door_number'] !== '' ? 'Дверь ' . $c['door_number'] : 'Дверь';

        $roles = [];
        $users = [];
        switch ($type) {
            case 'work_submitted':
                $title = 'Работа сдана на приёмку';
                $body = ($who !== '' ? $who . ': ' : '') . $work;
                $link = '#/review';
                $roles = ['director'];
                $users = [(int) ($c['review_manager_id'] ?? 0)];
                break;
            case 'work_resubmitted':
                $title = 'Исправленная работа ждёт приёмки';
                $body = ($who !== '' ? $who . ': ' : '') . $work;
                $link = '#/review';
                $roles = ['director'];
                $users = [(int) ($c['review_manager_id'] ?? 0)];
                break;
            case 'work_accepted':
                $title = 'Работа принята';
                $body = $work . '. Начислено ' . self::rub($c['amount'] ?? '0');
                $link = '#/works';
                $users = [(int) ($c['executor_id'] ?? 0)];
                break;
            case 'work_rejected':
                $title = !empty($c['can_fix']) ? 'Работа отклонена — можно исправить' : 'Работа отклонена';
                $body = $work . ($reason !== '' ? '. Причина: ' . $reason : '');
                $link = '#/works';
                $users = [(int) ($c['executor_id'] ?? 0)];
                break;
            case 'work_voided':
                $title = 'Работа аннулирована';
                $body = $work . ($reason !== '' ? '. Причина: ' . $reason : '');
                $link = '#/works';
                $users = [(int) ($c['executor_id'] ?? 0)];
                break;
            case 'price_proposed':
                $title = 'Цена на утверждение';
                $body = $doorOnly . ': ' . self::rub($c['price'] ?? '0') . (!empty($c['manager_name']) ? ' (' . $c['manager_name'] . ')' : '');
                $link = '#/prices';
                $roles = ['director'];
                break;
            case 'price_approved':
                $title = 'Цена утверждена';
                $body = $doorOnly . ': ' . self::rub($c['price'] ?? '0') . '. Можно продавать.';
                $link = '#/stock';
                $users = [(int) ($c['manager_id'] ?? 0)];
                break;
            case 'price_rejected':
                $title = 'Цена отклонена';
                $body = $doorOnly . ': ' . self::rub($c['price'] ?? '0') . ($reason !== '' ? '. Причина: ' . $reason : '');
                $link = '#/stock';
                $users = [(int) ($c['manager_id'] ?? 0)];
                break;
            case 'sale_created':
                $title = 'Продана ' . mb_strtolower($doorOnly);
                $body = self::rub($c['price'] ?? '0') . (!empty($c['seller_name']) ? ', ' . $c['seller_name'] : '');
                $link = '#/sales';
                $roles = ['director', 'owner'];
                break;
            case 'sale_voided':
                $title = 'Продажа отменена';
                $body = $doorOnly . (!empty($c['seller_name']) ? ', ' . $c['seller_name'] : '') . ($reason !== '' ? '. Причина: ' . $reason : '');
                $link = '#/sales';
                $roles = ['director', 'owner'];
                break;
            case 'payment_posted':
                $title = 'Выплата проведена';
                $body = 'Сумма ' . self::rub($c['amount'] ?? '0');
                $link = '#/finance';
                $users = [(int) ($c['payee_id'] ?? 0)];
                break;
            default:
                return null;
        }
        $users = array_values(array_filter($users, static fn(int $id): bool => $id > 0));
        if (!$roles && !$users) {
            return null;                       // адресата определить не удалось: уведомление не создаётся
        }
        return ['type' => $type, 'title' => self::cut($title, 190), 'body' => self::cut($body, 480), 'link' => $link, 'roles' => $roles, 'user_ids' => $users];
    }
}
