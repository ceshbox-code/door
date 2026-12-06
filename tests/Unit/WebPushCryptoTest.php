<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\WebPushCrypto;
use App\Services\WebPushService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Шифрование Web Push (RFC 8291) и подпись VAPID (RFC 8292). Если в проекте другое пространство имён тестов — поправьте namespace. */
final class WebPushCryptoTest extends TestCase
{
    protected function setUp(): void
    {
        if (!WebPushCrypto::isSupported()) {
            $this->markTestSkipped('В OpenSSL нет ECDH или AES-128-GCM');
        }
    }

    /** Контрольный пример из RFC 8291, приложение A: те же ключи, соль и открытый текст дают то же тело сообщения. */
    public function testRfc8291ExampleVector(): void
    {
        $d = fn(string $s): string => WebPushCrypto::b64uDecode($s);
        $body = WebPushCrypto::encrypt(
            'When I grow up, I want to be a watermelon',
            $d('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'),
            $d('BTBZMqHH6r4Tts7J_aSIgg'),
            ['d' => $d('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'),
             'public' => $d('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8')],
            $d('DGv6ra1nlYgDCS1FRnbzlw')
        );
        $this->assertSame(
            'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
            WebPushCrypto::b64uEncode($body)
        );
    }

    public function testEncryptWithFreshKeysHasExpectedLayout(): void
    {
        $ua = WebPushCrypto::generateKeyPair();
        $this->assertSame(65, strlen($ua['public']));
        $this->assertSame("\x04", $ua['public'][0]);
        $plain = json_encode(['title' => 'Работа сдана', 'body' => 'Иван: Ремонт двери'], JSON_UNESCAPED_UNICODE);
        $body = WebPushCrypto::encrypt($plain, $ua['public'], random_bytes(16));
        $this->assertSame(16 + 4 + 1 + 65 + strlen($plain) + 1 + 16, strlen($body));
        $this->assertSame(4096, unpack('N', substr($body, 16, 4))[1]);
        $this->assertSame(65, ord($body[20]));
        $this->assertSame("\x04", $body[21]);
        $this->assertNotSame($body, WebPushCrypto::encrypt($plain, $ua['public'], random_bytes(16)), 'соль и временный ключ каждый раз новые');
    }

    public function testEncryptRejectsBadInput(): void
    {
        $ua = WebPushCrypto::generateKeyPair();
        $this->expectException(RuntimeException::class);
        WebPushCrypto::encrypt('x', substr($ua['public'], 0, 64), random_bytes(16));
    }

    public function testEncryptRejectsTooLongPayload(): void
    {
        $ua = WebPushCrypto::generateKeyPair();
        $this->expectException(RuntimeException::class);
        WebPushCrypto::encrypt(str_repeat('a', 4100), $ua['public'], random_bytes(16));
    }

    public function testBase64UrlRoundTripAndInvalidInput(): void
    {
        $bin = random_bytes(37);
        $this->assertSame($bin, WebPushCrypto::b64uDecode(WebPushCrypto::b64uEncode($bin)));
        $this->assertStringNotContainsString('=', WebPushCrypto::b64uEncode($bin));
        $this->expectException(RuntimeException::class);
        WebPushCrypto::b64uDecode('***');
    }

    /** DER с ведущим нулём у R и короткой S превращается в «сырые» 64 байта. */
    public function testDerSignatureToRaw(): void
    {
        $der = hex2bin('3027022100800102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f02020102');
        $this->assertSame(
            '800102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f' . str_repeat('00', 30) . '0102',
            bin2hex(WebPushCrypto::derSignatureToRaw($der))
        );
        $this->expectException(RuntimeException::class);
        WebPushCrypto::derSignatureToRaw('not der');
    }

    public function testVapidJwtIsVerifiable(): void
    {
        $key = WebPushCrypto::generateKeyPair();
        $jwt = WebPushCrypto::vapidJwt('https://fcm.googleapis.com', 'https://door.example.ru', $key['pem'], 2000000000);
        [$h, $c, $s] = explode('.', $jwt);
        $this->assertSame(['typ' => 'JWT', 'alg' => 'ES256'], json_decode(WebPushCrypto::b64uDecode($h), true));
        $this->assertSame(['aud' => 'https://fcm.googleapis.com', 'exp' => 2000000000, 'sub' => 'https://door.example.ru'], json_decode(WebPushCrypto::b64uDecode($c), true));
        $raw = WebPushCrypto::b64uDecode($s);
        $this->assertSame(64, strlen($raw));
        $enc = static function (string $x): string {
            $x = ltrim($x, "\0");
            if ($x === '' || (ord($x[0]) & 0x80)) {
                $x = "\0" . $x;
            }
            return "\x02" . chr(strlen($x)) . $x;
        };
        $body = $enc(substr($raw, 0, 32)) . $enc(substr($raw, 32));
        $der = "\x30" . chr(strlen($body)) . $body;
        $pub = openssl_pkey_get_public(WebPushCrypto::publicPemFromPoint($key['public']));
        $this->assertSame(1, openssl_verify($h . '.' . $c, $der, $pub, OPENSSL_ALGO_SHA256), 'подпись проверяется открытым ключом VAPID');
        $this->assertStringStartsWith('vapid t=' . $jwt . ', k=', WebPushCrypto::vapidHeader($jwt, $key['public']));
    }

    /** @dataProvider endpoints */
    public function testEndpointAllowList(string $endpoint, bool $allowed): void
    {
        $this->assertSame($allowed, WebPushService::endpointAllowed($endpoint), $endpoint);
    }

    public static function endpoints(): array
    {
        return [
            'chrome/yandex (FCM)' => ['https://fcm.googleapis.com/fcm/send/abc123', true],
            'safari/ios' => ['https://web.push.apple.com/QWERTY', true],
            'firefox' => ['https://updates.push.services.mozilla.com/wpush/v2/gAAA', true],
            'edge (WNS)' => ['https://wns2-par02p.notify.windows.com/w/?token=abc', true],
            'http' => ['http://fcm.googleapis.com/fcm/send/abc', false],
            'ip' => ['https://127.0.0.1/fcm/send/abc', false],
            'localhost' => ['https://localhost/x', false],
            'внутренний адрес' => ['https://192.168.1.10/x', false],
            'чужой хост со словом в пути' => ['https://evil.example.com/fcm.googleapis.com', false],
            'суффикс другого домена' => ['https://fcm.googleapis.com.evil.example.com/x', false],
            'похожее имя' => ['https://notgoogleapis.com/x', false],
            'нестандартный порт' => ['https://fcm.googleapis.com:8443/x', false],
            'логин в адресе' => ['https://user@fcm.googleapis.com/x', false],
            'пусто' => ['', false],
            'слишком длинный' => ['https://fcm.googleapis.com/' . str_repeat('a', 700), false],
        ];
    }
}
