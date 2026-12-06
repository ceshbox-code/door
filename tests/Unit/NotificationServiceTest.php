<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\NotificationRules;
use App\Services\NotificationService;
use PHPUnit\Framework\TestCase;

/** Чистые функции тестового уведомления администратора: название устройства и пояснение к ответу push-службы. */
final class NotificationServiceTest extends TestCase
{
    /** @dataProvider agents */
    public function testDeviceLabel(string $ua, string $expected): void
    {
        $this->assertSame($expected, NotificationService::deviceLabel($ua));
    }

    public static function agents(): array
    {
        return [
            'iPhone Safari' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1', 'iPhone, Safari'],
            'Android Chrome' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Mobile Safari/537.36', 'Android, Chrome'],
            'Windows Яндекс' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 YaBrowser/26.11.0.0 Safari/537.36', 'Windows, Яндекс Браузер'],
            'Windows Edge' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0 Safari/537.36 Edg/150.0', 'Windows, Edge'],
            'Firefox' => ['Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'Linux, Firefox'],
            'пусто' => ['', 'Устройство'],
            'неизвестное' => ['curl/8', 'Устройство'],
        ];
    }

    /** @dataProvider statuses */
    public function testStatusNote(int $status, string $needle): void
    {
        $this->assertStringContainsString($needle, NotificationService::statusNote($status));
    }

    public static function statuses(): array
    {
        return [
            [201, 'Принято'], [200, 'Принято'], [404, 'недействительна'], [410, 'недействительна'], [401, 'отклонила ключи'], [403, 'отклонила ключи'],
            [413, 'слишком большое'], [429, 'Слишком много'], [0, 'Нет связи'], [-1, 'Не отправлялось'], [500, 'код 500'], [502, 'код 502'],
        ];
    }

    public function testTestTypeIsKnownButNotTriggeredByAudit(): void
    {
        $this->assertSame('Проверка', NotificationRules::TYPE_NAMES['test']);
        $this->assertFalse(NotificationRules::handles('notification.test'), 'тестовое уведомление создаётся напрямую, а не из аудита: иначе оно создавало бы уведомления само себе');
    }
}
