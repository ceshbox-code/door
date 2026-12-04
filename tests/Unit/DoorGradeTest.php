<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Core\ApiException;
use App\Helpers\DoorGrade;
use App\Validators\WorkRecordValidator;
use PHPUnit\Framework\TestCase;

/** Чистая логика градаций (без БД). Если в проекте другое пространство имён тестов — поправьте строку namespace. */
final class DoorGradeTest extends TestCase
{
    public function testLocationByGrade(): void
    {
        $this->assertSame('main_warehouse', DoorGrade::locationFor('commercial'));
        $this->assertSame('small_warehouse', DoorGrade::locationFor('restored'));
        $this->assertSame('small_warehouse', DoorGrade::locationFor('substandard'));
    }

    public function testUnknownGradeRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DoorGrade::locationFor('premium');
    }

    public function testNormalize(): void
    {
        $this->assertSame('restored', DoorGrade::normalize(' Restored '));
        $this->assertNull(DoorGrade::normalize('bad'));
        $this->assertNull(DoorGrade::normalize(null));
        $this->assertNull(DoorGrade::normalize(['commercial']));
    }

    public function testRegisterValidatorAcceptsGradeAndEmptyMeansNull(): void
    {
        $d = WorkRecordValidator::register(['work_type_id' => 1, 'new_door' => true, 'door_grade' => 'commercial']);
        $this->assertSame('commercial', $d['door_grade']);
        $d = WorkRecordValidator::register(['work_type_id' => 1, 'new_door' => true, 'door_grade' => '']);
        $this->assertNull($d['door_grade']);
        $d = WorkRecordValidator::register(['work_type_id' => 1, 'new_door' => true]);
        $this->assertNull($d['door_grade']);
    }

    public function testRegisterValidatorRejectsBadGrade(): void
    {
        try {
            WorkRecordValidator::register(['work_type_id' => 1, 'new_door' => true, 'door_grade' => 'gold']);
            $this->fail('Ожидалась ошибка валидации');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertArrayHasKey('door_grade', $e->details);
        }
    }

    public function testResubmitValidatorGrade(): void
    {
        $d = WorkRecordValidator::resubmit(['door_grade' => 'substandard']);
        $this->assertSame('substandard', $d['door_grade']);
        $this->assertNull(WorkRecordValidator::resubmit([])['door_grade']);
    }
}
