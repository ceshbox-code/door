<?php
declare(strict_types=1);

namespace App\Models;

use App\Helpers\Dates;

final class DoorSale
{
    /** @param bool $withSeller показывать имя менеджера (в «Моих продажах» менеджера оно не нужно) */
    public static function present(array $r, bool $withSeller): array
    {
        $out = [
            'id'             => (int) $r['id'],
            'door_id'        => (int) $r['door_id'],
            'door_number'    => $r['door_number'] ?? null,
            'door_grade'     => $r['door_grade'] ?? null,
            'price_id'       => (int) $r['price_id'],
            'sale_price'     => bcadd((string) $r['sale_price'], '0', 2),
            'buyer'          => $r['buyer'],
            'payment_method' => $r['payment_method'],
            'comment'        => $r['comment'],
            'created_at'     => Dates::toIso($r['created_at']),
            'voided_at'      => Dates::toIso($r['voided_at']),
            'void_reason'    => $r['void_reason'],
            'is_active'      => $r['voided_at'] === null,
        ];
        if ($withSeller) {
            $out['sold_by'] = (int) $r['sold_by'];
            $out['sold_by_name'] = $r['seller_name'] ?? null;
            $out['voided_by_name'] = $r['voided_by_name'] ?? null;
        }
        return $out;
    }
}
