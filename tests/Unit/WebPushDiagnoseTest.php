<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\WebPushService;
use PHPUnit\Framework\TestCase;

/** Чистые функции проверки готовности push: итог и первая проблема для сообщения администратору. */
final class WebPushDiagnoseTest extends TestCase
{
    public function testAllOk(): void
    {
        $this->assertTrue(WebPushService::allOk([]));
        $this->assertTrue(WebPushService::allOk([['ok' => true], ['ok' => true]]));
        $this->assertFalse(WebPushService::allOk([['ok' => true], ['ok' => false]]));
    }

    public function testFirstProblem(): void
    {
        $this->assertNull(WebPushService::firstProblem([['title' => 'A', 'ok' => true, 'detail' => '']]));
        $this->assertSame('B: нет таблицы', WebPushService::firstProblem([
            ['title' => 'A', 'ok' => true, 'detail' => ''],
            ['title' => 'B', 'ok' => false, 'detail' => 'нет таблицы'],
            ['title' => 'C', 'ok' => false, 'detail' => 'нет сети'],
        ]));
    }
}
