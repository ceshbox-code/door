<?php
declare(strict_types=1);

namespace Modules\Notifications;

use RuntimeException;

/**
 * Шифрование Web Push (RFC 8291, aes128gcm) и подпись VAPID (RFC 8292, ES256) на встроенном OpenSSL, без внешних библиотек.
 * Чистые статические функции: не обращаются ни к БД, ни к сети. Проверяются тестом tests/Unit/WebPushCryptoTest.php
 * по контрольному примеру из RFC 8291 (приложение A).
 */
final class WebPushCrypto
{
    /** Префикс SubjectPublicKeyInfo для кривой P-256 (prime256v1); после него идёт несжатая точка из 65 байт. */
    private const SPKI_P256_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function b64uEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $s): string
    {
        $bin = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        if ($bin === false) {
            throw new RuntimeException('Некорректная строка base64url');
        }
        return $bin;
    }

    public static function hkdfExtract(string $salt, string $ikm): string
    {
        return hash_hmac('sha256', $ikm, $salt, true);
    }

    /** HKDF-Expand для длины не более 32 байт (один блок HMAC-SHA256), как требуют RFC 8291 и RFC 8188. */
    public static function hkdfExpand(string $prk, string $info, int $length): string
    {
        return substr(hash_hmac('sha256', $info . "\x01", $prk, true), 0, $length);
    }

    /** Закрытый ключ EC (SEC1, PEM) из 32 байт «d» и несжатой точки из 65 байт. */
    public static function ecPrivatePem(string $d, string $publicPoint): string
    {
        if (strlen($d) !== 32 || strlen($publicPoint) !== 65) {
            throw new RuntimeException('Неверная длина ключа EC');
        }
        $der = "\x30\x77\x02\x01\x01\x04\x20" . $d . "\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\xa1\x44\x03\x42\x00" . $publicPoint;
        return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
    }

    /** Открытый ключ (PEM) из несжатой точки P-256 из 65 байт. */
    public static function publicPemFromPoint(string $publicPoint): string
    {
        if (strlen($publicPoint) !== 65 || $publicPoint[0] !== "\x04") {
            throw new RuntimeException('Открытый ключ должен быть несжатой точкой P-256 из 65 байт');
        }
        $der = hex2bin(self::SPKI_P256_PREFIX) . $publicPoint;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** @return array{d:string,public:string,pem:string} новая пара ключей P-256: d (32 байта), точка (65 байт), закрытый ключ в PEM */
    public static function generateKeyPair(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new RuntimeException('OpenSSL не смог создать ключ EC');
        }
        $ec = (openssl_pkey_get_details($key) ?: [])['ec'] ?? null;
        if (!$ec || !isset($ec['x'], $ec['y'], $ec['d'])) {
            throw new RuntimeException('OpenSSL не вернул параметры ключа EC');
        }
        $pem = '';
        openssl_pkey_export($key, $pem);
        return [
            'd' => str_pad($ec['d'], 32, "\0", STR_PAD_LEFT),
            'public' => "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT),
            'pem' => $pem,
        ];
    }

    /**
     * Тело push-сообщения (RFC 8291, aes128gcm, одна запись).
     *
     * @param string $uaPublic   ключ p256dh получателя (65 байт)
     * @param string $authSecret секрет auth получателя (16 байт)
     * @param array{d:string,public:string}|null $asKey временный ключ сервера (для тестов задаётся явно; обычно создаётся заново)
     * @param string|null $salt  соль из 16 байт (для тестов; обычно случайная)
     */
    public static function encrypt(string $plaintext, string $uaPublic, string $authSecret, ?array $asKey = null, ?string $salt = null, int $recordSize = 4096): string
    {
        if (strlen($uaPublic) !== 65 || strlen($authSecret) !== 16) {
            throw new RuntimeException('Неверная длина ключей подписки');
        }
        if (strlen($plaintext) > $recordSize - 17) {
            throw new RuntimeException('Сообщение слишком длинное для одной записи');
        }
        if ($asKey === null) {
            $asKey = self::generateKeyPair();
        }
        $salt = $salt ?? random_bytes(16);
        if (strlen($salt) !== 16) {
            throw new RuntimeException('Неверная длина соли');
        }

        $own = openssl_pkey_get_private(self::ecPrivatePem($asKey['d'], $asKey['public']));
        $peer = openssl_pkey_get_public(self::publicPemFromPoint($uaPublic));
        if ($own === false || $peer === false) {
            throw new RuntimeException('Не удалось загрузить ключи для ECDH');
        }
        $ecdh = openssl_pkey_derive($peer, $own, 32);
        if ($ecdh === false || strlen($ecdh) !== 32) {
            throw new RuntimeException('Не удалось вычислить общий секрет ECDH');
        }

        $prkKey = self::hkdfExtract($authSecret, $ecdh);
        $ikm = self::hkdfExpand($prkKey, "WebPush: info\0" . $uaPublic . $asKey['public'], 32);
        $prk = self::hkdfExtract($salt, $ikm);
        $cek = self::hkdfExpand($prk, "Content-Encoding: aes128gcm\0", 16);
        $nonce = self::hkdfExpand($prk, "Content-Encoding: nonce\0", 12);

        $tag = '';
        $cipher = openssl_encrypt($plaintext . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false || strlen($tag) !== 16) {
            throw new RuntimeException('Не удалось зашифровать сообщение');
        }
        return $salt . pack('N', $recordSize) . chr(65) . $asKey['public'] . $cipher . $tag;
    }

    /** Подпись ECDSA в формате DER -> «сырой» формат JWT (R и S по 32 байта). */
    public static function derSignatureToRaw(string $der): string
    {
        if (strlen($der) < 8 || $der[0] !== "\x30") {
            throw new RuntimeException('Неверная подпись DER');
        }
        $pos = 2;
        if ((ord($der[1]) & 0x80) !== 0) {
            $pos += ord($der[1]) & 0x7f;                  // длинная форма длины
        }
        if (($der[$pos] ?? '') !== "\x02") {
            throw new RuntimeException('Неверная подпись DER (R)');
        }
        $rLen = ord($der[$pos + 1]);
        $r = substr($der, $pos + 2, $rLen);
        $pos += 2 + $rLen;
        if (($der[$pos] ?? '') !== "\x02") {
            throw new RuntimeException('Неверная подпись DER (S)');
        }
        $sLen = ord($der[$pos + 1]);
        $s = substr($der, $pos + 2, $sLen);
        $r = ltrim($r, "\0");
        $s = ltrim($s, "\0");
        if (strlen($r) > 32 || strlen($s) > 32) {
            throw new RuntimeException('Неверная длина подписи');
        }
        return str_pad($r, 32, "\0", STR_PAD_LEFT) . str_pad($s, 32, "\0", STR_PAD_LEFT);
    }

    /** JWT VAPID (ES256): aud — источник адреса push-службы (https://хост), sub — контакт (mailto: или https:). */
    public static function vapidJwt(string $audience, string $subject, string $privatePem, int $expiresAt): string
    {
        $header = self::b64uEncode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64uEncode((string) json_encode(['aud' => $audience, 'exp' => $expiresAt, 'sub' => $subject], JSON_UNESCAPED_SLASHES));
        $input = $header . '.' . $claims;
        $der = '';
        if (!openssl_sign($input, $der, $privatePem, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Не удалось подписать токен VAPID');
        }
        return $input . '.' . self::b64uEncode(self::derSignatureToRaw($der));
    }

    /** Заголовок Authorization для push-службы. */
    public static function vapidHeader(string $jwt, string $publicPoint): string
    {
        return 'vapid t=' . $jwt . ', k=' . self::b64uEncode($publicPoint);
    }

    public static function isSupported(): bool
    {
        return function_exists('openssl_pkey_derive') && function_exists('openssl_encrypt')
            && in_array('aes-128-gcm', openssl_get_cipher_methods(), true);
    }
}
