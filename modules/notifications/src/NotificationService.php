<?php
declare(strict_types=1);

namespace Modules\Notifications;

use App\Core\ApiException;
use App\Core\Logger;
use App\Helpers\Dates;
use App\Helpers\Input;
use PDOException;
use Throwable;
use App\Services\AuditService;

/**
 * Уведомления пользователей (ТЗ 2.3). Создаются из записей аудита (AuditService::log) внутри той же транзакции, поэтому
 * при откате операции откатывается и уведомление. Push на устройства отправляется после ответа клиенту, когда транзакция
 * подтверждена. Сбой уведомлений никогда не прерывает основную операцию.
 */
final class NotificationService
{
    /** @var int[] идентификаторы созданных уведомлений, для которых после ответа нужно отправить push */
    private static array $pushQueue = [];
    private static bool $shutdownRegistered = false;

    private NotificationRepository $repo;

    public function __construct(?NotificationRepository $repo = null)
    {
        $this->repo = $repo ?? new NotificationRepository();
    }

    // ------------------------------------------------------------------ создание

    /** Точка входа из AuditService. Дёшево отсеивает неинтересные действия и не бросает исключений. */
    public static function fromAudit(?int $actorId, string $action, string $entityType, ?int $entityId, ?array $new, ?string $reason): void
    {
        if ($entityId === null || !NotificationRules::handles($action)) {
            return;
        }
        try {
            (new self())->createFromAudit($actorId, $action, $entityType, $entityId, $new, $reason);
        } catch (Throwable $e) {
            Logger::error('notifications: ' . $action . ': ' . $e->getMessage());
        }
    }

    private function context(string $action, int $entityId, ?array $new, ?string $reason): ?array
    {
        $c = ['reason' => $reason];
        switch (NotificationRules::kindOf($action)) {
            case 'work':
                $r = $this->repo->workContext($entityId);
                if ($r === null) {
                    return null;
                }
                return $c + ['executor_id' => (int) $r['user_id'], 'executor_name' => $r['full_name'], 'type_name' => $r['type_name'],
                    'door_number' => $r['door_number'], 'amount' => $r['total_amount'], 'can_fix' => $new['can_fix'] ?? null,
                    'review_manager_id' => (int) ($r['review_manager_id'] ?? 0)];
            case 'price':
                $r = $this->repo->priceContext($entityId);
                return $r === null ? null : $c + ['manager_id' => (int) $r['proposed_by'], 'manager_name' => $r['manager_name'], 'door_number' => $r['door_number'], 'price' => $r['price']];
            case 'sale':
                $r = $this->repo->saleContext($entityId);
                return $r === null ? null : $c + ['seller_name' => $r['seller_name'], 'door_number' => $r['door_number'], 'price' => $r['sale_price']];
            case 'payment':
                $r = $this->repo->paymentContext($entityId);
                return $r === null ? null : $c + ['payee_id' => (int) $r['user_id'], 'amount' => $r['amount']];
        }
        return null;
    }

    private function createFromAudit(?int $actorId, string $action, string $entityType, int $entityId, ?array $new, ?string $reason): void
    {
        $ctx = $this->context($action, $entityId, $new, $reason);
        if ($ctx === null) {
            return;
        }
        $n = NotificationRules::build($action, $ctx);
        if ($n === null) {
            return;
        }
        $recipients = array_merge($this->repo->userIdsByRoles($n['roles']), $this->repo->activeIds($n['user_ids']));
        $recipients = array_values(array_unique($recipients));
        if ($actorId !== null) {
            $recipients = array_values(array_filter($recipients, static fn(int $id): bool => $id !== $actorId));   // о своём действии не уведомляем
        }
        $now = Dates::nowUtc();
        foreach ($recipients as $userId) {
            self::$pushQueue[] = $this->repo->insert($userId, $n['type'], $n['title'], $n['body'], $n['link'], $entityType, $entityId, $now);
        }
        if ($recipients) {
            self::registerShutdown();
        }
    }

    // ------------------------------------------------------------------ чтение и отметки

    public function unreadCount(array $actor): array
    {
        try {
            return ['count' => $this->repo->unreadCount((int) $actor['id']), 'enabled' => true];
        } catch (PDOException $e) {                                   // миграция 022 ещё не применена: интерфейс использует прежние счётчики
            return ['count' => 0, 'enabled' => false];
        }
    }

    public function list(array $actor, array $query): array
    {
        [$page, $per] = Input::paging($query, 30, 100);
        $unreadOnly = isset($query['unread']) && in_array((string) $query['unread'], ['1', 'true'], true);
        try {
            [$rows, $total] = $this->repo->search((int) $actor['id'], $unreadOnly, $per, ($page - 1) * $per);
            $unread = $this->repo->unreadCount((int) $actor['id']);
        } catch (PDOException $e) {
            return ['items' => [], 'total' => 0, 'page' => 1, 'per_page' => $per, 'unread' => 0, 'enabled' => false];
        }
        $items = array_map(static fn(array $r): array => [
            'id' => (int) $r['id'], 'type' => $r['type'], 'type_name' => NotificationRules::TYPE_NAMES[$r['type']] ?? $r['type'],
            'title' => $r['title'], 'body' => $r['body'], 'link' => $r['link'],
            'created_at' => Dates::toIso($r['created_at']), 'read' => $r['read_at'] !== null,
        ], $rows);
        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $per, 'unread' => $unread, 'enabled' => true];
    }

    public function markRead(array $actor, int $id): array
    {
        if ($id <= 0 || !$this->repo->markRead((int) $actor['id'], $id, Dates::nowUtc())) {
            throw new ApiException('NOT_FOUND', 'Уведомление не найдено', 404);
        }
        return ['unread' => $this->repo->unreadCount((int) $actor['id'])];
    }

    public function markAllRead(array $actor): array
    {
        $this->repo->markAllRead((int) $actor['id'], Dates::nowUtc());
        return ['unread' => 0];
    }

    // ------------------------------------------------------------------ push после ответа клиенту

    private static function registerShutdown(): void
    {
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'flushPush']);
        }
    }

    /** Вызывается в конце запроса. Уведомления, откатившиеся вместе с транзакцией, в БД не найдутся и не отправятся. */
    public static function flushPush(): void
    {
        $ids = array_values(array_unique(self::$pushQueue));
        self::$pushQueue = [];
        if (!$ids) {
            return;
        }
        try {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();                           // ответ клиенту уже отправлен, дальше работаем в фоне
            }
            (new self())->deliverPush($ids);
        } catch (Throwable $e) {
            Logger::error('push: ' . $e->getMessage());
        }
    }

    /**
     * Отправляет push по созданным уведомлениям. Возвращает сводку (нужна администратору для тестового уведомления):
     * available — push работает на сервере, subscriptions — сколько устройств адресатов, results — результат по каждому.
     *
     * @param int[] $ids
     * @return array{available:bool,subscriptions:int,results:array<int,array{device:string,status:int,ok:bool,note:string}>}
     */
    public function deliverPush(array $ids): array
    {
        $empty = ['available' => false, 'subscriptions' => 0, 'results' => []];
        $rows = $this->repo->unpushedByIds($ids);
        if (!$rows) {
            return $empty;
        }
        $subsRepo = new PushSubscriptionRepository();
        $push = new WebPushService($subsRepo);
        $jobs = [];
        $devices = [];
        foreach ($rows as $r) {
            $unread = $this->repo->unreadCount((int) $r['user_id']);
            $payload = (string) json_encode([
                'title' => $r['title'], 'body' => $r['body'], 'url' => $r['link'] !== '' ? $r['link'] : '#/notifications',
                'tag' => 'door-n' . $r['id'], 'unread' => $unread,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            foreach ($subsRepo->forUser((int) $r['user_id']) as $sub) {
                $jobs[] = ['sub' => $sub, 'payload' => $payload];
                $devices[] = self::deviceLabel((string) ($sub['user_agent'] ?? ''));
            }
        }
        $this->repo->markPushed(array_map(static fn(array $r): int => (int) $r['id'], $rows), Dates::nowUtc());   // уведомление обработано, повторно не отправляется
        $available = false;
        try {
            $available = $push->isAvailable() && $push->vapid() !== null;
        } catch (Throwable $e) {
            Logger::error('push: ключи VAPID недоступны: ' . $e->getMessage());
        }
        if (!$jobs || !$available) {
            return ['available' => $available, 'subscriptions' => count($jobs), 'results' => []];
        }
        $statuses = $push->sendBatch($jobs);
        $results = [];
        foreach ($jobs as $i => $_) {
            $code = (int) ($statuses[$i] ?? -1);
            $results[] = ['device' => $devices[$i], 'status' => $code, 'ok' => $code >= 200 && $code < 300, 'note' => self::statusNote($code)];
        }
        return ['available' => true, 'subscriptions' => count($jobs), 'results' => $results];
    }

    /** Тестовое уведомление администратору (ТЗ: настройки): создаётся ему самому, push уходит сразу, результат возвращается. */
    public function sendTest(array $actor): array
    {
        $id = $this->repo->insert((int) $actor['id'], 'test', 'Тестовое уведомление', 'Если вы видите это сообщение, уведомления работают на этом устройстве.',
            '#/notifications', 'notification', null, Dates::nowUtc());
        return ['notification_id' => $id, 'push' => $this->deliverPush([$id])];
    }

    /** Короткое название устройства по строке User-Agent (для списка результатов). */
    public static function deviceLabel(string $ua): string
    {
        if ($ua === '') {
            return 'Устройство';
        }
        $os = 'Устройство';
        foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Macintosh' => 'Mac', 'Linux' => 'Linux'] as $needle => $name) {
            if (stripos($ua, $needle) !== false) {
                $os = $name;
                break;
            }
        }
        $browser = '';
        foreach (['YaBrowser' => 'Яндекс Браузер', 'Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'CriOS' => 'Chrome', 'Safari' => 'Safari'] as $needle => $name) {
            if (stripos($ua, $needle) !== false) {
                $browser = $name;
                break;
            }
        }
        return $browser !== '' ? $os . ', ' . $browser : $os;
    }

    /** Пояснение к HTTP-статусу push-службы: 0 — нет связи, -1 — сообщение не отправлялось. */
    public static function statusNote(int $status): string
    {
        if ($status >= 200 && $status < 300) {
            return 'Принято push-службой';
        }
        switch ($status) {
            case -1:
                return 'Не отправлялось (адрес подписки не поддерживается или не удалось зашифровать)';
            case 0:
                return 'Нет связи с push-службой';
            case 401:
            case 403:
                return 'Push-служба отклонила ключи сервера';
            case 404:
            case 410:
                return 'Подписка недействительна и удалена: включите уведомления на устройстве заново';
            case 413:
                return 'Сообщение слишком большое';
            case 429:
                return 'Слишком много запросов к push-службе, повторите позже';
        }
        return 'Ошибка push-службы (код ' . $status . ')';
    }
}
