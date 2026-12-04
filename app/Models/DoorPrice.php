<?php
declare(strict_types=1);

namespace App\Models;

use App\Helpers\Dates;

final class DoorPrice
{
    public const STATUS_NAMES = [
        'pending' => 'На утверждении', 'approved' => 'Утверждена', 'rejected' => 'Отклонена',
        'superseded' => 'Заменена новой', 'cancelled' => 'Отменена',
    ];

    /** @param bool $withNames показывать имена сотрудников (менеджеру не показываются) */
    public static function present(array $r, bool $withNames): array
    {
        $out = [
            'id'            => (int) $r['id'],
            'door_id'       => (int) $r['door_id'],
            'door_number'   => $r['door_number'] ?? null,
            'door_grade'    => $r['door_grade'] ?? null,
            'door_location' => $r['door_location'] ?? null,
            'price'         => bcadd((string) $r['price'], '0', 2),
            'status'        => $r['status'],
            'status_name'   => self::STATUS_NAMES[$r['status']] ?? $r['status'],
            'proposed_at'   => Dates::toIso($r['proposed_at']),
            'reviewed_at'   => Dates::toIso($r['reviewed_at'] ?? null),
            'reject_reason' => $r['reject_reason'] ?? null,
        ];
        if ($withNames) {
            $out['proposed_by_name'] = $r['proposed_by_name'] ?? null;
            $out['reviewed_by_name'] = $r['reviewed_by_name'] ?? null;
        }
        return $out;
    }
}
