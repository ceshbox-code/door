<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Tx;
use App\Helpers\Dates;
use App\Helpers\DoorGrade;
use App\Repositories\DoorRepository;
use App\Repositories\DoorStockRepository;
use App\Repositories\WorkTypeRepository;
use App\Validators\Validation;
use App\Validators\WorkRecordValidator;

/**
 * Качество и местонахождение дверей (ТЗ 2.2, раздел 23.3–23.4). Качество не влияет на начисления и выплаты.
 * Применяется при приёмке работы (внутри её транзакции) и при ручной корректировке директором.
 * Порядок блокировок: работа → дверь → цены.
 */
final class DoorGradeService
{
    private DoorStockRepository $stock;
    private DoorRepository $doors;
    private WorkTypeRepository $types;
    private AuditService $audit;

    public function __construct()
    {
        $this->stock = new DoorStockRepository();
        $this->doors = new DoorRepository();
        $this->types = new WorkTypeRepository();
        $this->audit = new AuditService();
    }

    // ------------------------------------------------------------------ проверка при регистрации и изменении работы

    /** Регистрация: для вида работы с признаком качество обязательно, без признака — запрещено. */
    public function resolveForType(array $type, ?string $grade): ?string
    {
        $requires = (int) ($type['requires_grade'] ?? 0) === 1;
        if ($requires && $grade === null) {
            throw new ApiException('GRADE_REQUIRED', 'Укажите качество двери для этого вида работы', 422, ['door_grade' => 'Обязательное поле']);
        }
        if (!$requires && $grade !== null) {
            throw new ApiException('GRADE_NOT_ALLOWED', 'Для этого вида работы качество двери не указывается', 422, ['door_grade' => 'Для этого вида работы поле не используется']);
        }
        return $grade;
    }

    /**
     * Исправление или изменение работы: качество можно сменить; если его нет (работа создана до миграции 021),
     * для вида с признаком оно становится обязательным.
     */
    public function resolveForUpdate(int $workTypeId, ?string $current, ?string $new): ?string
    {
        $type = $this->types->find($workTypeId);
        if ($type === null) {
            throw new ApiException('WORK_TYPE_NOT_FOUND', 'Вид работы не найден', 404);
        }
        return $this->resolveForType($type, $new ?? $current);
    }

    // ------------------------------------------------------------------ приёмка работы

    /**
     * Вызывается из WorkRecordService::accept внутри его транзакции после markAccepted.
     * Отклонение работы качество не меняет, поэтому сюда не попадает.
     *
     * @param array $work сырая строка work_records (lockRaw)
     */
    public function applyOnAccept(array $actor, array $work, string $nowUtc, string $ip): void
    {
        if ($work['door_id'] === null) {
            return;
        }
        $doorId = (int) $work['door_id'];
        $grade = $work['door_grade'] ?? null;
        $actorId = (int) $actor['id'];

        if ($grade === null) {
            // Работа создана до введения градаций: дверь не меняется; предупреждение — только для видов с признаком
            if ($this->stock->typeRequiresGrade((int) $work['work_type_id'])) {
                $this->audit->log($actorId, 'door.grade_skipped', 'door', $doorId, null,
                    ['work_record_id' => (int) $work['id'], 'reason' => 'no_grade'], null, $ip);
            }
            return;
        }

        $door = $this->stock->lockDoor($doorId);
        if ($door === null) {
            throw new ApiException('DOOR_NOT_FOUND', 'Дверь не найдена', 404);
        }
        if ($door['location'] === DoorGrade::LOC_SOLD) {            // ТЗ 23.4 п.6
            $this->audit->log($actorId, 'door.grade_skipped', 'door', $doorId, null,
                ['work_record_id' => (int) $work['id'], 'reason' => 'door_sold', 'grade' => $grade], null, $ip);
            return;
        }
        $this->transition($actorId, $door, (string) $grade, 'work_accept', (int) $work['id'], null, $nowUtc, $ip);
    }

    // ------------------------------------------------------------------ ручная корректировка (право doors.grade — директор)

    /** @return array{id:int,number:string,grade:?string,location:string,grade_set_at:?string} */
    public function manualCorrect(array $actor, int $doorId, array $input, string $ip): array
    {
        $grade = DoorGrade::normalize($input['grade'] ?? null);
        if ($grade === null) {
            Validation::fail(['grade' => 'commercial, restored или substandard']);
        }
        $reason = WorkRecordValidator::reason($input);

        return Tx::run(function () use ($actor, $doorId, $grade, $reason, $ip) {
            $door = $doorId > 0 ? $this->stock->lockDoor($doorId) : null;
            if ($door === null) {
                throw new ApiException('DOOR_NOT_FOUND', 'Дверь не найдена', 404);
            }
            if ($door['location'] === DoorGrade::LOC_SOLD) {
                throw new ApiException('DOOR_ALREADY_SOLD', 'Дверь продана: сначала отмените продажу', 409);
            }
            $changed = $this->transition((int) $actor['id'], $door, $grade, 'manual_correction', null, $reason, Dates::nowUtc(), $ip);
            if (!$changed) {
                throw new ApiException('NOTHING_CHANGED', 'У двери уже такое качество и местонахождение', 409);
            }
            $row = $this->doors->find($doorId);
            return [
                'id' => (int) $row['id'], 'number' => $row['number'], 'grade' => $row['grade'],
                'location' => $row['location'], 'grade_set_at' => \App\Helpers\Dates::toIso($row['grade_set_at']),
            ];
        });
    }

    // ------------------------------------------------------------------ общее ядро

    /**
     * Меняет качество и местонахождение, пишет перемещение и аудит; отменяет цены, если изменилось качество
     * или дверь выводится с малого склада (ТЗ 23.4 п.7). Дверь уже заблокирована вызывающим.
     *
     * @return bool false — состояние не изменилось (ничего не записано)
     */
    private function transition(int $actorId, array $door, string $grade, string $source, ?int $workId, ?string $reason, string $nowUtc, string $ip): bool
    {
        $newLoc = DoorGrade::locationFor($grade);
        $oldGrade = $door['grade'] ?? null;
        $oldLoc = (string) $door['location'];
        if ($oldGrade === $grade && $oldLoc === $newLoc) {
            return false;
        }
        $doorId = (int) $door['id'];
        $leavesSmall = $oldLoc === DoorGrade::LOC_SMALL && $newLoc !== DoorGrade::LOC_SMALL;

        $cancelled = [];
        if ($oldGrade !== $grade || $leavesSmall) {
            $cancelled = $this->stock->cancelOpenPrices($doorId,
                'Автоматически: изменено качество или местонахождение двери (' . $source . ')', $nowUtc);
        }
        $this->stock->updateDoorGrade($doorId, $grade, $newLoc, $actorId, $nowUtc);
        $movementId = $this->stock->insertMovement([
            'door_id' => $doorId, 'from_location' => $oldLoc, 'to_location' => $newLoc,
            'from_grade' => $oldGrade, 'to_grade' => $grade, 'source' => $source,
            'work_record_id' => $workId, 'reason' => $reason, 'created_by' => $actorId, 'created_at' => $nowUtc,
        ]);
        $this->audit->log($actorId, 'door.grade_set', 'door', $doorId,
            ['grade' => $oldGrade, 'location' => $oldLoc],
            ['grade' => $grade, 'location' => $newLoc, 'source' => $source, 'work_record_id' => $workId, 'movement_id' => $movementId],
            $reason, $ip);
        foreach ($cancelled as $p) {
            $this->audit->log($actorId, 'door_price.cancel', 'door_price', $p['id'],
                ['status' => $p['status']], ['status' => 'cancelled', 'door_id' => $doorId], 'Автоматически: изменено качество или местонахождение двери', $ip);
        }
        return true;
    }
}
