<?php
declare(strict_types=1);

namespace App\Validators;

use App\Helpers\Dates;
use App\Helpers\DoorGrade;
use App\Helpers\Input;
use App\Helpers\Money;
use App\Helpers\PriceState;

final class StockValidator
{
    private const STATUSES = ['pending', 'approved', 'rejected', 'superseded', 'cancelled'];
    private const LOCATIONS = [DoorGrade::LOC_PRODUCTION, DoorGrade::LOC_MAIN, DoorGrade::LOC_SMALL, DoorGrade::LOC_SOLD];

    /** Номер двери для поиска: только буквы D, цифры и дефис, не длиннее 20 символов. */
    private static function numberQuery($v, array &$e, string $field = 'q'): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = Input::str($v);
        if ($s === null || mb_strlen($s) > 20 || !preg_match('/^[A-Za-z0-9-]+$/', $s)) {
            $e[$field] = 'Номер двери: латинские буквы, цифры и дефис, до 20 символов';
            return null;
        }
        return strtoupper($s);
    }

    /** Календарная дата YYYY-MM-DD или null. */
    private static function dateParam(array $q, string $key, array &$e): ?string
    {
        if (!isset($q[$key]) || $q[$key] === '') {
            return null;
        }
        if (!is_string($q[$key]) || !Dates::validDate($q[$key])) {
            $e[$key] = 'Дата в формате ГГГГ-ММ-ДД';
            return null;
        }
        return $q[$key];
    }

    /**
     * Список склада. Менеджеру местонахождение принудительно «малый склад» (параметр location игнорируется).
     * @return array{location:string,grade:?string,q:?string,price_state:?string}
     */
    public static function stockFilters(array $q, bool $restrictedToSmall): array
    {
        $e = [];
        $location = DoorGrade::LOC_SMALL;
        if (!$restrictedToSmall && isset($q['location']) && $q['location'] !== '') {
            if (!is_string($q['location']) || !in_array($q['location'], self::LOCATIONS, true)) {
                $e['location'] = 'production, main_warehouse, small_warehouse или sold';
            } else {
                $location = $q['location'];
            }
        }
        $grade = null;
        if (isset($q['grade']) && $q['grade'] !== '') {
            $grade = DoorGrade::normalize($q['grade']);
            if ($grade === null) {
                $e['grade'] = 'commercial, restored или substandard';
            }
        }
        $state = null;
        if (isset($q['price_state']) && $q['price_state'] !== '') {
            if (!is_string($q['price_state']) || !PriceState::isValid($q['price_state'])) {
                $e['price_state'] = 'none, pending, approved или rejected';
            } else {
                $state = $q['price_state'];
            }
        }
        $number = self::numberQuery($q['q'] ?? null, $e);
        if ($e) {
            Validation::fail($e);
        }
        return ['location' => $location, 'grade' => $grade, 'q' => $number, 'price_state' => $state];
    }

    /** @return array{status:?string,door_number:?string} */
    public static function priceFilters(array $q): array
    {
        $e = [];
        $status = null;
        if (isset($q['status']) && $q['status'] !== '') {
            if (!is_string($q['status']) || !in_array($q['status'], self::STATUSES, true)) {
                $e['status'] = implode(', ', self::STATUSES);
            } else {
                $status = $q['status'];
            }
        }
        $number = self::numberQuery($q['q'] ?? null, $e);
        if ($e) {
            Validation::fail($e);
        }
        return ['status' => $status, 'door_number' => $number];
    }

    /** @return array{door_id:int,price:string} */
    public static function priceProposal(array $in): array
    {
        $e = [];
        $doorId = Input::id($in['door_id'] ?? null);
        if ($doorId === null) {
            $e['door_id'] = 'Укажите дверь';
        }
        $price = Money::price($in['price'] ?? null);
        if ($price === null || bccomp($price, '0', 2) <= 0) {
            $e['price'] = 'Цена: положительное число, до двух знаков после запятой';
        }
        if ($e) {
            Validation::fail($e);
        }
        return ['door_id' => $doorId, 'price' => $price];
    }

    /**
     * Продажа. Цену клиент не передаёт: её берёт сервер из утверждённой цены (ТЗ 23.7 п.2).
     * @return array{door_id:int,buyer:?string,payment_method:string,comment:?string}
     */
    public static function sale(array $in): array
    {
        $e = [];
        foreach (['price', 'sale_price', 'price_id', 'discount', 'amount'] as $forbidden) {
            if (array_key_exists($forbidden, $in)) {
                $e[$forbidden] = 'Цену продажи задаёт система: продажа только по утверждённой цене';
            }
        }
        $doorId = Input::id($in['door_id'] ?? null);
        if ($doorId === null) {
            $e['door_id'] = 'Укажите дверь';
        }
        $method = Input::str($in['payment_method'] ?? null);
        if ($method === null || $method === '' || mb_strlen($method) > 40) {
            $e['payment_method'] = 'Способ оплаты: от 1 до 40 символов (наличные, карта, перевод…)';
        }
        $buyer = null;
        if (isset($in['buyer']) && $in['buyer'] !== '') {
            $buyer = Input::str($in['buyer']);
            if ($buyer === null || mb_strlen($buyer) > 190) {
                $e['buyer'] = 'Покупатель: до 190 символов';
            }
        }
        $comment = null;
        if (isset($in['comment']) && $in['comment'] !== '') {
            $comment = Input::str($in['comment']);
            if ($comment === null || mb_strlen($comment) > 1000) {
                $e['comment'] = 'Комментарий: до 1000 символов';
            }
        }
        if ($e) {
            Validation::fail($e);
        }
        return ['door_id' => $doorId, 'buyer' => $buyer, 'payment_method' => $method, 'comment' => $comment];
    }

    /**
     * Фильтры продаж. Даты — календарные дни в часовом поясе предприятия; конец периода включительно.
     * @return array{from_utc:?string,to_utc:?string,grade:?string,seller_id:?int,status:string,door_number:?string}
     */
    public static function saleFilters(array $q, string $timezone): array
    {
        $e = [];
        $from = self::dateParam($q, 'date_from', $e);
        $to = self::dateParam($q, 'date_to', $e);
        if ($from !== null && $to !== null && $from > $to) {
            $e['date_to'] = 'Конец периода раньше начала';
        }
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
        $status = 'all';
        if (isset($q['status']) && $q['status'] !== '') {
            if (!is_string($q['status']) || !in_array($q['status'], ['all', 'active', 'voided'], true)) {
                $e['status'] = 'all, active или voided';
            } else {
                $status = $q['status'];
            }
        }
        $number = self::numberQuery($q['q'] ?? null, $e);
        if ($e) {
            Validation::fail($e);
        }
        return [
            'from_utc' => $from === null ? null : Dates::localDayToUtc($from, $timezone),
            'to_utc' => $to === null ? null : Dates::localDayToUtc($to, $timezone, true),
            'grade' => $grade, 'seller_id' => $seller, 'status' => $status, 'door_number' => $number,
        ];
    }
}
