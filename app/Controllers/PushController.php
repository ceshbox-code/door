<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Logger;
use App\Core\Permissions;
use App\Core\Request;
use App\Core\Response;
use App\Helpers\Dates;
use App\Repositories\PushSubscriptionRepository;
use App\Services\WebPushCrypto;
use App\Services\WebPushService;
use Throwable;

/** Подписка устройства на push (ТЗ 2.3): открытый ключ сервера, добавление и удаление подписки текущего пользователя. */
final class PushController extends BaseController
{
    private PushSubscriptionRepository $subs;
    private WebPushService $push;

    public function __construct()
    {
        $this->subs = new PushSubscriptionRepository();
        $this->push = new WebPushService($this->subs);
    }

    public function config(Request $r): Response
    {
        $v = null;
        try {
            $v = $this->push->vapid();
        } catch (Throwable $e) {                                 // нет таблиц (миграция 022) или OpenSSL: push недоступен, остальное работает
            Logger::error('push: конфигурация недоступна: ' . $e->getMessage());
        }
        if ($v !== null) {
            return Response::ok(['enabled' => true, 'public_key' => $v['public_key'], 'message' => null]);
        }
        // Причину подробно видит только администратор; остальным — общий текст без технических подробностей сервера
        $message = 'Push-уведомления на сервере ещё не настроены. Обратитесь к администратору.';
        if (Permissions::can((string) $r->user['role'], 'users.manage')) {
            try {
                $message = WebPushService::firstProblem($this->push->diagnose(false)['checks']) ?? 'Push на сервере недоступен по неизвестной причине: нажмите «Проверить push на сервере» в настройках.';
            } catch (Throwable $e) {
                $message = 'Push на сервере недоступен: ' . $e->getMessage();
            }
        }
        return Response::ok(['enabled' => false, 'public_key' => null, 'message' => $message]);
    }

    /** GET /push/diagnose — проверка готовности push (только администратор, право users.manage проверяет Guard). */
    public function diagnose(Request $r): Response
    {
        return Response::ok($this->push->diagnose(true));
    }

    public function subscribe(Request $r): Response
    {
        $in = $r->json();
        $endpoint = is_string($in['endpoint'] ?? null) ? trim($in['endpoint']) : '';
        $keys = is_array($in['keys'] ?? null) ? $in['keys'] : [];
        $errors = [];
        if (!WebPushService::endpointAllowed($endpoint)) {
            $errors['endpoint'] = 'Адрес push-службы не поддерживается';
        }
        $p256dh = is_string($keys['p256dh'] ?? null) ? $keys['p256dh'] : '';
        $auth = is_string($keys['auth'] ?? null) ? $keys['auth'] : '';
        try {
            if (strlen(WebPushCrypto::b64uDecode($p256dh)) !== 65 || WebPushCrypto::b64uDecode($p256dh)[0] !== "\x04") {
                $errors['keys.p256dh'] = 'Некорректный ключ';
            }
            if (strlen(WebPushCrypto::b64uDecode($auth)) !== 16) {
                $errors['keys.auth'] = 'Некорректный секрет';
            }
        } catch (Throwable $e) {
            $errors['keys'] = 'Некорректные ключи подписки';
        }
        if ($errors) {
            throw new ApiException('VALIDATION_ERROR', 'Проверьте введённые данные', 422, $errors);
        }
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 190) : null;
        $this->subs->upsert((int) $r->user['id'], $endpoint, $p256dh, $auth, $ua, Dates::nowUtc());
        return Response::ok(['subscribed' => true], 201);
    }

    public function unsubscribe(Request $r): Response
    {
        $in = $r->json();
        $endpoint = is_string($in['endpoint'] ?? null) ? trim($in['endpoint']) : '';
        if ($endpoint === '' || strlen($endpoint) > 600) {
            throw new ApiException('VALIDATION_ERROR', 'Проверьте введённые данные', 422, ['endpoint' => 'Укажите адрес подписки']);
        }
        $this->subs->deleteForUser((int) $r->user['id'], $endpoint);
        return Response::ok(['subscribed' => false]);
    }
}
