<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Helpers\Format;
use App\Services\NotificationRules;
use PHPUnit\Framework\TestCase;

/** Правила уведомлений (ТЗ 2.3): события, адресаты, тексты. Если в проекте другое пространство имён тестов — поправьте namespace. */
final class NotificationRulesTest extends TestCase
{
    public function testHandledActions(): void
    {
        foreach (['work_record.create', 'work_record.resubmit', 'work_record.accept', 'work_record.reject', 'work_record.void',
                  'door_price.propose', 'door_price.approve', 'door_price.reject', 'sale.create', 'sale.void', 'payment.post'] as $a) {
            $this->assertTrue(NotificationRules::handles($a), $a);
            $this->assertNotNull(NotificationRules::typeOf($a), $a);
        }
        foreach (['auth.login', 'user.create', 'payment.cancel', 'work_record.edit', ''] as $a) {
            $this->assertFalse(NotificationRules::handles($a), $a);
            $this->assertNull(NotificationRules::build($a, ['executor_id' => 1]), $a);
        }
    }

    public function testSubmittedWorkGoesToDirectors(): void
    {
        $n = NotificationRules::build('work_record.create', ['executor_id' => 5, 'executor_name' => 'Иван', 'type_name' => 'Ремонт двери', 'door_number' => 'D-000012']);
        $this->assertSame('work_submitted', $n['type']);
        $this->assertSame(['director'], $n['roles']);
        $this->assertSame([], $n['user_ids']);
        $this->assertSame('#/review', $n['link']);
        $this->assertSame('Иван: Ремонт двери, дверь D-000012', $n['body']);
        $this->assertSame('Исправленная работа ждёт приёмки', NotificationRules::build('work_record.resubmit', ['executor_name' => 'Иван', 'type_name' => 'Ремонт двери'])['title']);
    }

    public function testWorkDecisionsGoToTheExecutor(): void
    {
        $ctx = ['executor_id' => 5, 'executor_name' => 'Иван', 'type_name' => 'Ремонт двери', 'door_number' => 'D-000012', 'amount' => '500.00'];
        $a = NotificationRules::build('work_record.accept', $ctx);
        $this->assertSame([5], $a['user_ids']);
        $this->assertSame([], $a['roles']);
        $this->assertStringContainsString(Format::money('500.00'), $a['body']);
        $r = NotificationRules::build('work_record.reject', $ctx + ['reason' => 'Нет фото замка', 'can_fix' => true]);
        $this->assertSame('Работа отклонена — можно исправить', $r['title']);
        $this->assertStringContainsString('Причина: Нет фото замка', $r['body']);
        $this->assertSame('Работа отклонена', NotificationRules::build('work_record.reject', $ctx + ['reason' => 'x', 'can_fix' => false])['title']);
        $this->assertSame([5], NotificationRules::build('work_record.void', $ctx + ['reason' => 'Ошибка'])['user_ids']);
    }

    public function testPricesAndSales(): void
    {
        $p = NotificationRules::build('door_price.propose', ['door_number' => 'D-000009', 'price' => '4500.00', 'manager_id' => 7, 'manager_name' => 'Пётр']);
        $this->assertSame(['director'], $p['roles']);
        $this->assertSame('#/prices', $p['link']);
        $this->assertStringContainsString('Пётр', $p['body']);
        $this->assertSame([7], NotificationRules::build('door_price.approve', ['door_number' => 'D-000009', 'price' => '4500.00', 'manager_id' => 7])['user_ids']);
        $rej = NotificationRules::build('door_price.reject', ['door_number' => 'D-000009', 'price' => '4500.00', 'manager_id' => 7, 'reason' => 'Дорого']);
        $this->assertSame([7], $rej['user_ids']);
        $this->assertStringContainsString('Причина: Дорого', $rej['body']);
        $s = NotificationRules::build('sale.create', ['door_number' => 'D-000004', 'price' => '9000.00', 'seller_name' => 'Пётр']);
        $this->assertSame(['director', 'owner'], $s['roles']);
        $this->assertSame('Продана дверь D-000004', $s['title']);
        $this->assertSame(['director', 'owner'], NotificationRules::build('sale.void', ['door_number' => 'D-000004', 'seller_name' => 'Пётр', 'reason' => 'Отказ'])['roles']);
        $pay = NotificationRules::build('payment.post', ['payee_id' => 5, 'amount' => '12000.00']);
        $this->assertSame([5], $pay['user_ids']);
        $this->assertSame('#/finance', $pay['link']);
    }

    public function testNoRecipientMeansNoNotification(): void
    {
        $this->assertNull(NotificationRules::build('work_record.accept', ['type_name' => 'Ремонт двери']));
        $this->assertNull(NotificationRules::build('door_price.approve', ['price' => '1.00']));
        $this->assertNull(NotificationRules::build('payment.post', ['amount' => '1.00']));
    }

    public function testTextIsTrimmedToColumnLimits(): void
    {
        $n = NotificationRules::build('work_record.reject', ['executor_id' => 5, 'type_name' => 'Ремонт двери', 'reason' => str_repeat('причина ', 200), 'can_fix' => false]);
        $this->assertLessThanOrEqual(480, mb_strlen($n['body']));
        $this->assertStringEndsWith('…', $n['body']);
        $this->assertLessThanOrEqual(190, mb_strlen($n['title']));
        $this->assertStringNotContainsString("\n", NotificationRules::build('work_record.void', ['executor_id' => 5, 'reason' => "строка1\n\nстрока2"])['body']);
    }
}
