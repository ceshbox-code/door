<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use App\Helpers\Dates;
use App\Repositories\PushSubscriptionRepository;
use Throwable;

/**
 * Отправка push-сообщений на устройства (ТЗ 2.3): ключи VAPID, проверка адресов подписок, параллельная отправка через curl.
 * Любая ошибка здесь только пишется в журнал: push — дополнение к уведомлениям внутри приложения и не должен ломать операции.
 */
final class WebPushService
{
    /** Push-службы браузеров (суффиксы имён хостов). Подписки на другие адреса не принимаются (защита от SSRF). */
    public const ALLOWED_HOST_SUFFIXES = [
        'googleapis.com', 'push.apple.com', 'mozilla.com', 'notify.windows.com', 'yandex.net', 'yandex.ru', 'yandex.com',
    ];
    private const TTL_SECONDS = 86400;
    private const MAX_FAILURES = 5;

    private PushSubscriptionRepository $repo;

    public function __construct(?PushSubscriptionRepository $repo = null)
    {
        $this->repo = $repo ?? new PushSubscriptionRepository();
    }

    /** Адрес подписки допустим: https, порт 443, имя хоста (не IP, не localhost) из списка push-служб, без логина и фрагмента. */
    public static function endpointAllowed(string $endpoint): bool
    {
        if (strlen($endpoint) > 600) {
            return false;
        }
        $p = parse_url($endpoint);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) {
            return false;
        }
        $port = $p['port'] ?? 443;
        $host = strtolower((string) ($p['host'] ?? ''));
        if ($port !== 443 || $host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false || !str_contains($host, '.')) {
            return false;
        }
        foreach (self::ALLOWED_HOST_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return true;
            }
        }
        return false;
    }

    public function isAvailable(): bool
    {
        return WebPushCrypto::isSupported() && function_exists('curl_multi_init');
    }

    /**
     * Проверка готовности push на сервере для администратора: расширения PHP, таблицы БД, ключи VAPID, пробное шифрование и
     * (по желанию) доступность push-служб из контейнера. Ничего не изменяет, кроме создания ключей VAPID при первой проверке.
     *
     * @return array{ok:bool,checks:array<int,array{key:string,title:string,ok:bool,detail:string}>}
     */
    public function diagnose(bool $withNetwork = true): array
    {
        $checks = [];
        $add = static function (string $key, string $title, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['key' => $key, 'title' => $title, 'ok' => $ok, 'detail' => $ok ? '' : $detail];
        };
        $hasOpenssl = extension_loaded('openssl');
        $add('openssl', 'Расширение PHP openssl', $hasOpenssl, 'Подключите расширение openssl в PHP контейнера приложения.');
        $add('ecdh', 'Обмен ключами ECDH (openssl_pkey_derive)', function_exists('openssl_pkey_derive'), 'Нужен PHP 7.3 или новее с OpenSSL.');
        $add('aes_gcm', 'Шифр AES-128-GCM', $hasOpenssl && in_array('aes-128-gcm', openssl_get_cipher_methods(), true), 'OpenSSL на сервере не поддерживает AES-128-GCM.');
        $add('curl', 'Расширение PHP curl', function_exists('curl_multi_init'), 'Подключите расширение curl в PHP контейнера приложения.');

        $tablesOk = true;
        foreach (['push_vapid', 'push_subscriptions', 'notifications'] as $table) {
            try {
                Database::pdo()->query('SELECT 1 FROM ' . $table . ' LIMIT 1')->fetchAll();
            } catch (Throwable $e) {
                $tablesOk = false;
                break;
            }
        }
        $add('tables', 'Таблицы уведомлений в базе данных', $tablesOk, 'Таблиц нет: примените миграцию 022_notifications.sql (установщик релиза делает это сам, если запустить его ещё раз).');

        $prereq = $hasOpenssl && function_exists('openssl_pkey_derive') && WebPushCrypto::isSupported() && function_exists('curl_multi_init');
        $keysOk = false;
        if ($prereq && $tablesOk) {
            try {
                $keysOk = $this->vapid() !== null;
            } catch (Throwable $e) {
                Logger::error('push: ключи VAPID: ' . $e->getMessage());
            }
        }
        $add('vapid', 'Ключи сервера (VAPID)', $keysOk, $prereq && $tablesOk ? 'Не удалось создать или прочитать ключи (см. журнал ошибок сервера).' : 'Будут созданы автоматически, когда выполнятся предыдущие проверки.');

        $cryptoOk = false;
        $cryptoDetail = 'Проверка шифрования не выполнялась.';
        if ($prereq) {
            try {
                $ua = WebPushCrypto::generateKeyPair();
                $key = WebPushCrypto::generateKeyPair();
                $body = WebPushCrypto::encrypt('{"title":"test"}', $ua['public'], random_bytes(16));
                $jwt = WebPushCrypto::vapidJwt('https://fcm.googleapis.com', 'https://localhost', $key['pem'], time() + 3600);
                $cryptoOk = strlen($body) > 100 && substr_count($jwt, '.') === 2;
            } catch (Throwable $e) {
                $cryptoDetail = 'Ошибка пробного шифрования: ' . $e->getMessage();
            }
        }
        $add('crypto', 'Пробное шифрование сообщения и подпись VAPID', $cryptoOk, $cryptoDetail);

        if ($withNetwork) {
            $netOk = false;
            $netDetail = 'Проверка сети не выполнялась.';
            if (function_exists('curl_init')) {
                $ch = curl_init('https://fcm.googleapis.com/');
                curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 6, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
                curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $err = curl_error($ch);
                curl_close($ch);
                $netOk = $code > 0;
                $netDetail = 'Контейнер не может подключиться к push-службе (' . ($err !== '' ? $err : 'нет ответа') . '). Проверьте выход в интернет у контейнера door-app, DNS и файрвол Synology.';
            }
            $add('network', 'Доступ к push-службам из контейнера (fcm.googleapis.com)', $netOk, $netDetail);
        }
        return ['ok' => self::allOk($checks), 'checks' => $checks];
    }

    /** @param array<int,array{ok:bool}> $checks */
    public static function allOk(array $checks): bool
    {
        foreach ($checks as $c) {
            if (!$c['ok']) {
                return false;
            }
        }
        return true;
    }

    /** Первая неудавшаяся проверка в виде одной фразы для сообщения администратору; null — всё в порядке. @param array<int,array{title:string,ok:bool,detail:string}> $checks */
    public static function firstProblem(array $checks): ?string
    {
        foreach ($checks as $c) {
            if (!$c['ok']) {
                return $c['title'] . ': ' . $c['detail'];
            }
        }
        return null;
    }

    /** Ключи VAPID: создаются при первом обращении. @return array{public_key:string,private_pem:string}|null null — push недоступен на сервере */
    public function vapid(): ?array
    {
        if (!$this->isAvailable()) {
            return null;
        }
        $v = $this->repo->vapid();
        if ($v === null) {
            $pair = WebPushCrypto::generateKeyPair();
            $this->repo->saveVapidIfMissing(WebPushCrypto::b64uEncode($pair['public']), $pair['pem'], Dates::nowUtc());
            $v = $this->repo->vapid();
        }
        return $v === null ? null : ['public_key' => (string) $v['public_key'], 'private_pem' => (string) $v['private_pem']];
    }

    /**
     * Отправляет сообщения параллельно. Каждый элемент: ['sub' => строка подписки, 'payload' => JSON-строка].
     * Результат — HTTP-статус по каждому элементу (0 — сеть, -1 — не отправлялось). Побочный эффект: учёт успехов и сбоев подписок,
     * подписки с ответом 404/410 и после нескольких сбоев подряд удаляются.
     *
     * @param array<int,array{sub:array,payload:string}> $jobs
     * @return array<int,int>
     */
    public function sendBatch(array $jobs): array
    {
        $out = [];
        $vapid = $jobs ? $this->vapid() : null;
        if ($vapid === null || !$jobs) {
            return array_fill_keys(array_keys($jobs), -1);
        }
        $publicPoint = WebPushCrypto::b64uDecode($vapid['public_key']);
        $host = preg_replace('/[^a-z0-9.\-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
        $subject = 'https://' . $host;
        $mh = curl_multi_init();
        $handles = [];
        foreach ($jobs as $i => $job) {
            $endpoint = (string) $job['sub']['endpoint'];
            if (!self::endpointAllowed($endpoint)) {
                $out[$i] = -1;
                continue;
            }
            try {
                $body = WebPushCrypto::encrypt($job['payload'], WebPushCrypto::b64uDecode((string) $job['sub']['p256dh']), WebPushCrypto::b64uDecode((string) $job['sub']['auth']));
                $p = parse_url($endpoint);
                $audience = $p['scheme'] . '://' . $p['host'];
                $jwt = WebPushCrypto::vapidJwt($audience, $subject, $vapid['private_pem'], time() + 12 * 3600);
            } catch (Throwable $e) {
                Logger::error('push: подготовка сообщения не удалась: ' . $e->getMessage());
                $out[$i] = -1;
                continue;
            }
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 6,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'Content-Length: ' . strlen($body),
                    'TTL: ' . self::TTL_SECONDS, 'Urgency: normal', 'Authorization: ' . WebPushCrypto::vapidHeader($jwt, $publicPoint),
                ],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = $ch;
        }
        if ($handles) {
            $running = 0;
            do {
                $status = curl_multi_exec($mh, $running);
                if ($running > 0) {
                    curl_multi_select($mh, 1.0);
                }
            } while ($running > 0 && $status === CURLM_OK);
        }
        $now = Dates::nowUtc();
        foreach ($handles as $i => $ch) {
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $out[$i] = $code;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $id = (int) $jobs[$i]['sub']['id'];
            try {
                if ($code >= 200 && $code < 300) {
                    $this->repo->markSuccess($id, $now);
                } elseif ($code === 404 || $code === 410) {
                    $this->repo->deleteById($id);                      // подписка отозвана на устройстве
                } elseif ($this->repo->addFailure($id) >= self::MAX_FAILURES) {
                    $this->repo->deleteById($id);
                }
            } catch (Throwable $e) {
                Logger::error('push: учёт результата не удался: ' . $e->getMessage());
            }
        }
        curl_multi_close($mh);
        ksort($out);
        return $out;
    }
}
