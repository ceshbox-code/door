<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\DoorGradeService;

/** POST /api/v1/doors/{id}/grade — ручная корректировка качества двери директором (ТЗ 2.2, 23.4 п.8). */
final class DoorGradeController extends BaseController
{
    private DoorGradeService $grades;

    public function __construct()
    {
        $this->grades = new DoorGradeService();
    }

    public function set(Request $r): Response
    {
        return Response::ok($this->grades->manualCorrect($r->user, self::id($r, 'Дверь не найдена'), $r->json(), $r->ip));
    }
}
