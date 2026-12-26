<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Config;
use App\Core\Permissions;
use App\Core\Tx;
use App\Helpers\Dates;
use App\Helpers\Input;
use App\Helpers\Money;
use App\Helpers\ReviewPolicy;
require_once __DIR__ . '/../Helpers/ReviewPolicy.php';
use App\Helpers\VoidPolicy;
require_once __DIR__ . '/../Helpers/VoidPolicy.php';
use App\Models\Door;
use App\Models\WorkRecord;
use App\Repositories\AdjustmentRepository;
use App\Repositories\DoorRepository;
use App\Repositories\FinanceRepository;
use App\Repositories\PayrollRepository;
use App\Repositories\RateRepository;
use App\Repositories\UserRepository;
use App\Repositories\WorkRecordRepository;
use App\Repositories\WorkTypeRepository;
use App\Validators\WorkRecordValidator;
use PDOException;
use Throwable;

final class WorkRecordService
{
    private WorkRecordRepository $records;
    private DoorRepository $doors;
    private WorkTypeRepository $types;
    private RateRepository $rates;
    private UserRepository $users;
    private IdempotencyService $idem;
    private AuditService $audit;
    private PhotoStorage $storage;
    private PhotoService $photos;
    private PayrollRepository $payroll;
    private FinanceRepository $finance;
    private AdjustmentRepository $adjustments;
    private DoorGradeService $grades;

    public function __construct()
    {
        $this->records = new WorkRecordRepository();
        $this->doors   = new DoorRepository();
        $this->types   = new WorkTypeRepository();
        $this->rates   = new RateRepository();
        $this->users   = new UserRepository();
        $this->idem    = new IdempotencyService();
        $this->audit   = new AuditService();
        $this->storage = new PhotoStorage();
        $this->photos  = new PhotoService($this->storage);
        $this->payroll = new PayrollRepository();
        $this->finance = new FinanceRepository();
        $this->adjustments = new AdjustmentRepository();
        $this->grades = new DoorGradeService();
    }

    /**
     * Регистрация выполненной работы с обязательной фотографией (ТЗ 4.1, 4.4).
     * Тяжёлая обработка изображений выполняется ДО транзакции, файлы на постоянное место копируются внутри неё;
     * при любой ошибке не остаётся ни записи, ни «лишней» двери, ни ключа идемпотентности, ни файлов.
     *
     * @param array<int,array{name:string,tmp_name:string,size:int,error:int}> $uploads
     * @return array{status:int,data:array,replayed:bool}
     */
    public function register(array $actor, array $input, array $uploads, string $idemKey, string $ip): array
    {
        if (!IdempotencyService::validKey($idemKey)) {
            throw new ApiException('IDEMPOTENCY_KEY_INVALID', 'Заголовок Idempotency-Key обязателен: 8–100 символов (буквы, цифры, . _ : -)', 400);
        }
        $d = WorkRecordValidator::register($input);

        $actorId = (int) $actor['id'];
        $executorId = $actorId;
        if ($d['user_id'] !== null && $d['user_id'] !== $actorId) {
            if (!Permissions::can($actor['role'], 'work.register_for_others')) {
                throw new ApiException('FORBIDDEN', 'Регистрировать работы за других исполнителей может только администратор', 403);
            }
            $executorId = $d['user_id'];
        }
        if (!$uploads) {
            throw new ApiException('PHOTO_REQUIRED', 'Без фотографии работу зарегистрировать нельзя. Приложите фото (поле photos).', 422);
        }

        // Дешёвая проверка файлов (ошибки загрузки, размер, SHA-256) и защита от повторной отправки
        $prepared = $this->storage->prepare($uploads);
        $shas = array_column($prepared, 'sha256');
        sort($shas);
        $hashInput = [
            'executor' => $executorId, 'work_type_id' => $d['work_type_id'], 'door_number' => $d['door_number'],
            'new_door' => $d['new_door'], 'quantity' => $d['quantity'], 'comment' => $d['comment'], 'photos' => $shas,
        ];
        if ($d['door_grade'] !== null) {
            $hashInput['door_grade'] = $d['door_grade'];     // ключ только если передан (так хеш прежних запросов не меняется); без «...» — PHP 8.0
        }
        if ($d['manager_id'] !== null) {
            $hashInput['manager_id'] = $d['manager_id'];     // как door_grade: хеш прежних запросов не меняется
        }
        $hash = IdempotencyService::hash($hashInput);
        $done = $this->idem->peek($actorId, $idemKey, 'work_record.create', $hash);
        if ($done !== null) {
            return ['status' => (int) $done['status'], 'data' => $done['data'], 'replayed' => true];
        }

        // Полная проверка содержимого и оптимизированная копия — вне транзакции, чтобы не держать блокировки
        $staged = $this->storage->stage($prepared);
        $placed = [];
        try {
            return Tx::run(function () use ($actor, $actorId, $executorId, $d, $idemKey, $hash, $ip, $staged, &$placed) {
                $this->storage->discard($placed);              // следы прошлой попытки при повторе после взаимной блокировки
                $placed = [];

                $cached = $this->idem->begin($actorId, $idemKey, 'work_record.create', $hash);
                if ($cached !== null) {
                    return ['status' => (int) $cached['status'], 'data' => $cached['data'], 'replayed' => true];
                }

                // 2–3. Вид работы и исполнитель
                $type = $this->types->find($d['work_type_id']);
                if ($type === null) {
                    throw new ApiException('WORK_TYPE_NOT_FOUND', 'Вид работы не найден', 404);
                }
                if (!(int) $type['is_active']) {
                    throw new ApiException('WORK_TYPE_INACTIVE', 'Этот вид работы отключён', 409);
                }
                $executor = $this->users->find($executorId);
                if ($executor === null || !(int) $executor['is_active'] || !in_array($executor['role'], ['master', 'owner'], true)) {
                    throw new ApiException('INVALID_EXECUTOR', 'Исполнитель не найден, деактивирован или не может выполнять работы', 422);
                }

                $grade = $this->grades->resolveForType($type, $d['door_grade']);     // GRADE_REQUIRED / GRADE_NOT_ALLOWED

                // 4. Дверь: существующая по номеру, новая (создаётся автоматически) или не требуется
                $doorId = null;
                if ($d['door_number'] !== null) {
                    $door = $this->doors->findByNumber($d['door_number']);
                    if ($door === null) {
                        throw new ApiException('DOOR_NOT_FOUND', 'Дверь с таким номером не найдена. Для новой двери передайте new_door=true.', 404);
                    }
                    $doorId = (int) $door['id'];
                } elseif ($d['new_door']) {
                    $number = $this->doors->nextNumber();
                    $doorId = $this->doors->insert($number, $actorId);
                    $this->audit->log($actorId, 'door.create', 'door', $doorId, null, ['number' => $number, 'source' => 'auto_registration'], null, $ip);
                } elseif ((int) $type['door_required']) {
                    throw new ApiException('DOOR_REQUIRED', 'Для этого вида работы нужна дверь: укажите номер двери или создайте новую (new_door=true)', 422);
                }

                // 5. Допустимость повторной регистрации
                $unique = !(int) $type['allow_multiple_per_door'];
                if ($doorId !== null && $unique) {
                    $dup = $this->records->findActiveDuplicate((int) $type['id'], $doorId);
                    if ($dup !== null) {
                        throw $this->duplicate($dup);
                    }
                }

                // 6–7. Расценка исполнителя на момент выполнения и сумма начисления
                $now = Dates::nowUtc();
                $rate = $this->rates->activeAt($executorId, (int) $type['id'], $now);
                if ($rate === null) {
                    throw new ApiException('RATE_NOT_FOUND', 'Для исполнителя не назначена расценка на этот вид работы. Администратору нужно сначала назначить тариф.', 422);
                }
                $total = Money::multiply($d['quantity'], $rate['unit_price']);

                $managerId = $this->pickManager($d['manager_id'], $doorId);

                // 8. Сохранение записи (уникальный индекс — последняя линия защиты от гонки)
                try {
                    $id = $this->records->insert([
                        'work_type_id' => (int) $type['id'], 'door_id' => $doorId, 'user_id' => $executorId,
                        'rate_id' => (int) $rate['id'], 'quantity' => $d['quantity'], 'unit' => $type['unit'],
                        'unit_price' => $rate['unit_price'], 'total_amount' => $total,
                        'allow_unique_per_door' => $unique ? 1 : 0, 'completed_at' => $now,
                        'created_by' => $actorId, 'comment' => $d['comment'], 'door_grade' => $grade,
                        'review_manager_id' => $managerId,
                    ]);
                } catch (PDOException $e) {
                    if ($e->getCode() === '23000' && $doorId !== null) {
                        throw $this->duplicate($this->records->findActiveDuplicate((int) $type['id'], $doorId));
                    }
                    throw $e;
                }

                // 9. Фотографии: файлы + строки БД в той же транзакции
                $photos = $this->photos->attach($id, $staged, $placed);

                $row = $this->records->findDetailed($id);
                $presented = WorkRecord::present($row) + ['photos' => $photos];

                // 10. Аудит
                $this->audit->log($actorId, 'work_record.create', 'work_record', $id, null, [
                    'work_type_id' => (int) $type['id'], 'door_id' => $doorId, 'door_number' => $row['door_number'],
                    'user_id' => $executorId, 'quantity' => $d['quantity'], 'unit' => $type['unit'],
                    'rate_id' => (int) $rate['id'], 'unit_price' => $rate['unit_price'], 'total_amount' => $total, 'door_grade' => $grade, 'review_manager_id' => $managerId,
                    'photos' => array_map(static fn(array $p): array => ['sha256' => $p['sha256'], 'size' => $p['size']], $staged),
                ], null, $ip);

                // 11. Подтверждение; ответ сохраняется для повторных запросов с тем же ключом
                $this->idem->complete($actorId, $idemKey, $id, 201, $presented);
                return ['status' => 201, 'data' => $presented, 'replayed' => false];
            });
        } catch (Throwable $e) {
            $this->storage->discard($placed);                  // откат БД уже выполнен — убираем и файлы
            throw $e;
        } finally {
            $this->storage->discardStaged($staged);
        }
    }

    private function duplicate(?array $existing): ApiException
    {
        return new ApiException(
            'DUPLICATE_WORK',
            'Для этой двери такая работа уже зарегистрирована. Повторная регистрация возможна только после аннулирования прежней записи.',
            409,
            $existing ? ['existing_record_id' => (int) $existing['id'], 'completed_at' => Dates::toIso($existing['completed_at'])] : null
        );
    }

    public function list(array $actor, array $query): array
    {
        $status = $query['status'] ?? 'active';
        if (!in_array($status, ['active', 'voided', 'all'], true)) {
            throw new ApiException('VALIDATION_ERROR', 'Проверьте введённые данные', 422, ['status' => 'active, voided или all']);
        }
        $f = ['status' => $status];
        $review = $query['review_status'] ?? 'all';
        if (!in_array($review, ['pending', 'accepted', 'rejected', 'all'], true)) {
            throw new ApiException('VALIDATION_ERROR', 'Проверьте введённые данные', 422, ['review_status' => 'pending, accepted, rejected или all']);
        }
        $f['review_status'] = $review;

        $managerOnly = $this->isAssignedReviewer($actor);
        if ($managerOnly) {
            $f['review_manager_id'] = (int) $actor['id']; // менеджер видит только назначенные ему действующие работы
            $f['status'] = 'active';
            if (isset($query['user_id']) && ($u = Input::id($query['user_id'])) !== null) {
                $f['user_id'] = $u;                       // отчёт по одному мастеру — только среди своих назначенных
            }
        } elseif (!Permissions::can($actor['role'], 'work.view_all')) {
            $f['user_id'] = (int) $actor['id'];           // исполнитель видит только собственные работы
        } elseif (isset($query['user_id']) && ($u = Input::id($query['user_id'])) !== null) {
            $f['user_id'] = $u;
        }
        if (isset($query['work_type_id']) && ($t = Input::id($query['work_type_id'])) !== null) {
            $f['work_type_id'] = $t;
        }
        if (!$managerOnly && isset($query['manager_id']) && ($m = Input::id($query['manager_id'])) !== null) {
            $f['review_manager_id'] = $m;                 // фильтр мастера по менеджеру; чужие работы этим не открываются
        }
        [$page, $per] = Input::paging($query, 50);
        $empty = ['items' => [], 'page' => $page, 'per_page' => $per, 'total' => 0];

        if (isset($query['door_number']) && $query['door_number'] !== '') {
            $number = is_string($query['door_number']) ? Door::normalizeNumber($query['door_number']) : null;
            $door = $number !== null ? $this->doors->findByNumber($number) : null;
            if ($door === null) {
                return $empty;
            }
            $f['door_id'] = (int) $door['id'];
        }

        $tz = (string) Config::get('app.timezone', 'UTC');
        $errors = [];
        if (isset($query['date_from']) && $query['date_from'] !== '') {
            $f['from_utc'] = is_string($query['date_from']) ? Dates::localDayToUtc($query['date_from'], $tz) : null;
            if ($f['from_utc'] === null) {
                $errors['date_from'] = 'Формат YYYY-MM-DD';
            }
        }
        if (isset($query['date_to']) && $query['date_to'] !== '') {
            $f['to_utc'] = is_string($query['date_to']) ? Dates::localDayToUtc($query['date_to'], $tz, true) : null;
            if ($f['to_utc'] === null) {
                $errors['date_to'] = 'Формат YYYY-MM-DD';
            }
        }
        if ($errors) {
            throw new ApiException('VALIDATION_ERROR', 'Проверьте введённые данные', 422, $errors);
        }

        [$rows, $total] = $this->records->search($f, $per, ($page - 1) * $per);
        return [
            'items' => array_map(fn(array $r): array => $this->presentFor($actor, $r), $rows), 'page' => $page, 'per_page' => $per, 'total' => $total,
            'review_counts' => $this->records->reviewCounts($f),      // для вкладок «ждёт приёмки / принято / не принято»
        ];
    }

    public function get(array $actor, int $id): array
    {
        $row = $id > 0 ? $this->records->findDetailed($id) : null;
        // Чужую запись исполнителю не раскрываем даже фактом её существования
        if ($row === null || !$this->canView($actor, $row)) {
            throw new ApiException('NOT_FOUND', 'Запись о работе не найдена', 404);
        }
        return $this->presentFor($actor, $row) + ['photos' => $this->photos->forRecordId($id), 'reviews' => $this->presentReviews($id)];
    }

    /** Приёмка только назначенных работ (менеджер): нет ни общего просмотра, ни приёмки любых работ. */
    private function isAssignedReviewer(array $actor): bool
    {
        return !Permissions::can($actor['role'], 'work.view_all') && Permissions::can($actor['role'], 'work.review_assigned');
    }

    private function canReviewRow(array $actor, array $row): bool
    {
        return ReviewPolicy::canReview(
            Permissions::can($actor['role'], 'work.review'), Permissions::can($actor['role'], 'work.review_assigned'), (int) $actor['id'],
            $row['door_id'] === null ? null : (int) $row['door_id'],
            $row['review_manager_id'] === null ? null : (int) $row['review_manager_id']
        );
    }

    private function canView(array $actor, array $row): bool
    {
        if (Permissions::can($actor['role'], 'work.view_all')) {
            return true;
        }
        if ($this->isAssignedReviewer($actor)) {
            return $row['voided_at'] === null && $this->canReviewRow($actor, $row);
        }
        return (int) $row['user_id'] === (int) $actor['id'];
    }

    private function presentFor(array $actor, array $row): array
    {
        $p = WorkRecord::present($row);
        return $this->isAssignedReviewer($actor) ? WorkRecord::withoutMoney($p) : $p;
    }

    private function pickManager(?int $requested, ?int $doorId): ?int
    {
        $ids = array_column($this->users->activeManagers(), 'id');
        return ReviewPolicy::pickManager($ids, $requested, $doorId);
    }

    private function presentReviews(int $id): array
    {
        return array_map(static fn(array $r): array => [
            'action'     => $r['action'],
            'reason'     => $r['reason'],
            'can_fix'    => $r['can_fix'] === null ? null : (bool) (int) $r['can_fix'],
            'created_at' => Dates::toIso($r['created_at']),
            'actor'      => ['id' => (int) $r['actor_id'], 'full_name' => $r['actor_name']],
        ], $this->records->reviews($id));
    }

    /** Приёмка: только из состояния «ждёт приёмки», строка блокируется — повторный клик или директор и менеджер одновременно не создадут двойного решения. */
    public function accept(array $actor, int $id, string $ip): array
    {
        return Tx::run(function () use ($actor, $id, $ip) {
            $row = $this->lockForReview($actor, $id, 'pending');
            $now = Dates::nowUtc();
            $this->records->markAccepted($id, (int) $actor['id'], $now);
            $this->grades->applyOnAccept($actor, $row, $now, $ip);      // качество и склад двери (ТЗ 2.2, 23.4)
            $this->records->insertReview($id, 'accepted', (int) $actor['id'], null, null, $now);
            $this->audit->log((int) $actor['id'], 'work_record.accept', 'work_record', $id,
                ['review_status' => 'pending'], ['review_status' => 'accepted', 'total_amount' => $row['total_amount'], 'reviewer_role' => $actor['role']], null, $ip);
            return $this->presentFor($actor, $this->records->findDetailed($id)) + ['reviews' => $this->presentReviews($id)];
        });
    }

    /** Отклонение: причина обязательна, директор явно решает, можно ли исправить (can_fix). */
    public function reject(array $actor, int $id, array $input, string $ip): array
    {
        $d = WorkRecordValidator::reject($input);
        return Tx::run(function () use ($actor, $id, $d, $ip) {
            $this->lockForReview($actor, $id, 'pending');
            $now = Dates::nowUtc();
            $this->records->markRejected($id, (int) $actor['id'], $now, $d['reason'], $d['can_fix']);
            $this->records->insertReview($id, 'rejected', (int) $actor['id'], $d['reason'], $d['can_fix'], $now);
            $this->audit->log((int) $actor['id'], 'work_record.reject', 'work_record', $id,
                ['review_status' => 'pending'], ['review_status' => 'rejected', 'can_fix' => $d['can_fix'], 'reviewer_role' => $actor['role']], $d['reason'], $ip);
            return $this->presentFor($actor, $this->records->findDetailed($id)) + ['reviews' => $this->presentReviews($id)];
        });
    }

    /** Блокирует работу и проверяет, что решение по ней ещё можно принять. */
    private function lockForReview(array $actor, int $id, string $expected): array
    {
        $row = $id > 0 ? $this->records->lockRaw($id) : null;
        // Чужую для менеджера работу не раскрываем даже фактом существования
        if ($row === null || !$this->canReviewRow($actor, $row)) {
            throw new ApiException('NOT_FOUND', 'Запись о работе не найдена', 404);
        }
        if ($row['voided_at'] !== null) {
            throw new ApiException('ALREADY_VOIDED', 'Работа аннулирована, решение по ней принять нельзя', 409);
        }
        if ($row['review_status'] !== $expected) {
            throw new ApiException('ALREADY_REVIEWED', 'Решение по этой работе уже принято или работа не ожидает приёмки', 409, ['review_status' => $row['review_status']]);
        }
        return $row;
    }

    /**
     * Исправление отклонённой работы её исполнителем (только если принимающий разрешил — can_fix).
     * Можно добавить фото, изменить количество (сумма пересчитывается по ЗАФИКСИРОВАННОЙ цене работы) и комментарий.
     * Вид работы и дверь не меняются. После отправки работа снова ждёт приёмки; прежние фото и решение сохраняются.
     *
     * @param array<int,array{name:string,tmp_name:string,size:int,error:int}> $uploads
     */
    public function resubmit(array $actor, int $id, array $input, array $uploads, string $ip): array
    {
        $d = WorkRecordValidator::resubmit($input);
        $staged = $uploads ? $this->storage->stage($this->storage->prepare($uploads)) : [];
        $placed = [];
        try {
            return Tx::run(function () use ($actor, $id, $d, $ip, $staged, &$placed) {
                $this->storage->discard($placed);
                $placed = [];

                $row = $id > 0 ? $this->records->lockRaw($id) : null;
                // Чужую работу не раскрываем даже фактом существования
                if ($row === null || (int) $row['user_id'] !== (int) $actor['id']) {
                    throw new ApiException('NOT_FOUND', 'Запись о работе не найдена', 404);
                }
                if ($row['voided_at'] !== null) {
                    throw new ApiException('ALREADY_VOIDED', 'Работа аннулирована', 409);
                }
                if ($row['review_status'] !== 'rejected') {
                    throw new ApiException('NOT_REJECTED', 'Исправлять можно только отклонённую работу', 409, ['review_status' => $row['review_status']]);
                }
                if (!(int) $row['can_fix']) {
                    throw new ApiException('FIX_NOT_ALLOWED', 'Исправление этой работы не разрешено. При необходимости зарегистрируйте работу заново.', 409);
                }

                $quantity = $d['quantity'] ?? (string) $row['quantity'];
                $comment = $d['has_comment'] ? $d['comment'] : $row['comment'];
                $grade = $this->grades->resolveForUpdate((int) $row['work_type_id'], $row['door_grade'] ?? null, $d['door_grade']);
                $changed = $staged !== [] || bccomp($quantity, (string) $row['quantity'], 3) !== 0 || $comment !== $row['comment']
                    || $grade !== ($row['door_grade'] ?? null);
                if (!$changed) {
                    throw new ApiException('NOTHING_CHANGED', 'Для повторной отправки добавьте фото, измените количество или комментарий', 422);
                }
                $total = Money::multiply($quantity, (string) $row['unit_price']);
                $managerId = $this->pickManager(
                    $d['manager_id'] ?? ($row['review_manager_id'] === null ? null : (int) $row['review_manager_id']),
                    $row['door_id'] === null ? null : (int) $row['door_id']
                );

                $this->records->markResubmitted($id, $quantity, $total, $comment, $grade, $managerId);
                if ($staged) {
                    $this->photos->attach($id, $staged, $placed);
                }
                $now = Dates::nowUtc();
                $this->records->insertReview($id, 'resubmitted', (int) $actor['id'], $comment, null, $now);
                $this->audit->log((int) $actor['id'], 'work_record.resubmit', 'work_record', $id,
                    ['review_status' => 'rejected', 'quantity' => $row['quantity'], 'total_amount' => $row['total_amount']],
                    ['review_status' => 'pending', 'quantity' => $quantity, 'total_amount' => $total, 'door_grade' => $grade, 'new_photos' => count($staged), 'review_manager_id' => $managerId], null, $ip);
                return WorkRecord::present($this->records->findDetailed($id))
                    + ['photos' => $this->photos->forRecordId($id), 'reviews' => $this->presentReviews($id)];
            });
        } catch (Throwable $e) {
            $this->storage->discard($placed);
            throw $e;
        } finally {
            $this->storage->discardStaged($staged);
        }
    }

    public function assignManager(array $actor, int $id, array $input, string $ip): array
    {
        $managerId = isset($input['manager_id']) ? Input::id($input['manager_id']) : null;
        if ($managerId === null || !in_array($managerId, array_map('intval', array_column($this->users->activeManagers(), 'id')), true)) {
            throw new ApiException('MANAGER_INVALID', 'Выберите действующего менеджера', 422);
        }
        return Tx::run(function () use ($actor, $id, $managerId, $ip) {
            $row = $id > 0 ? $this->records->findDetailed($id, true) : null;
            if ($row === null) {
                throw new ApiException('NOT_FOUND', 'Запись о работе не найдена', 404);
            }
            if ($row['voided_at'] !== null) {
                throw new ApiException('ALREADY_VOIDED', 'Запись уже аннулирована', 409);
            }
            if ($row['door_id'] === null) {
                throw new ApiException('MANAGER_NEEDS_DOOR', 'Менеджер назначается только на работу с дверью', 409);
            }
            $old = $row['review_manager_id'] === null ? null : (int) $row['review_manager_id'];
            if ($old !== $managerId) {
                // Меняется только закрепление: статус приёмки, кто принял и суммы не трогаем
                $this->records->setReviewManager($id, $managerId);
                $this->audit->log((int) $actor['id'], 'work_record.assign_manager', 'work_record', $id,
                    ['review_manager_id' => $old], ['review_manager_id' => $managerId], null, $ip);
            }
            return $this->presentFor($actor, $this->records->findDetailed($id));
        });
    }

    public function void(array $actor, int $id, array $input, string $ip): array
    {
        $reason = WorkRecordValidator::reason($input);

        return Tx::run(function () use ($actor, $id, $reason, $ip) {
            $row = $id > 0 ? $this->records->findDetailed($id, true) : null;
            if ($row === null) {
                throw new ApiException('NOT_FOUND', 'Запись о работе не найдена', 404);
            }
            // Кто может аннулировать: директор — любую работу, мастер — только свою и пока она не принята.
            // Проверка под блокировкой строки: приёмка одновременно с аннулированием не проскочит
            $deny = VoidPolicy::deny(
                Permissions::can($actor['role'], 'work.void'), Permissions::can($actor['role'], 'work.void_own'),
                (int) $actor['id'], (int) $row['user_id'], (string) $row['review_status']
            );
            if ($deny === VoidPolicy::NOT_FOUND) {
                throw new ApiException('NOT_FOUND', 'Запись о работе не найдена', 404);
            }
            if ($row['voided_at'] !== null) {
                throw new ApiException('ALREADY_VOIDED', 'Запись уже аннулирована', 409);
            }
            if ($deny === VoidPolicy::ACCEPTED) {
                throw new ApiException('VOID_ACCEPTED_FORBIDDEN', 'Работа уже принята: аннулировать её может только директор.', 409);
            }
            // Финансовые последствия (ТЗ 6.1): историю выплат не удаляем и не переписываем — фиксируем корректировками
            $run = $this->payroll->activeRunForRecord($id);
            if ($run !== null && $run['status'] === 'draft') {
                throw new ApiException('WORK_IN_DRAFT_PAYROLL', 'Работа включена в черновик расчёта. Отмените черновик расчёта и повторите.', 409);
            }
            $paid = $this->finance->postedAllocatedSumLocked($id);

            $this->records->markVoided($id, (int) $actor['id'], $reason, Dates::nowUtc());
            $this->audit->log((int) $actor['id'], 'work_record.void', 'work_record', $id,
                ['status' => 'active'], ['status' => 'voided'], $reason, $ip);

            $userId = (int) $row['user_id'];
            if (Money::cmp($paid, '0') > 0) {
                // За работу уже выплачено: образуется переплата, она видна в остатке отдельно
                $this->adjustments->insert([
                    'user_id' => $userId, 'type' => 'void_paid_work', 'amount' => bcmul($paid, '-1', 2), 'affects_balance' => 0,
                    'work_record_id' => $id, 'payment_id' => null, 'payroll_run_id' => $run === null ? null : (int) $run['payroll_run_id'],
                    'reason' => $reason, 'created_by' => (int) $actor['id'],
                ]);
            }
            if ($run !== null) {
                // Работа входила в подтверждённый расчёт: снимок расчёта не меняется, отклонение фиксируется корректировкой
                $this->adjustments->insert([
                    'user_id' => $userId, 'type' => 'payroll_correction', 'amount' => bcmul((string) $row['total_amount'], '-1', 2), 'affects_balance' => 0,
                    'work_record_id' => $id, 'payment_id' => null, 'payroll_run_id' => (int) $run['payroll_run_id'],
                    'reason' => $reason, 'created_by' => (int) $actor['id'],
                ]);
            }
            return WorkRecord::present($this->records->findDetailed($id));
        });
    }
}
