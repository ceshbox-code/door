<?php
declare(strict_types=1);

use App\Core\Permissions;
use PHPUnit\Framework\TestCase;

/** Роль «менеджер» и права склада/продаж (ТЗ 2.2, 23.9). */
final class PermissionsManagerTest extends TestCase
{
    public function testManagerHasOnlyStockAndSalesPermissions(): void
    {
        $this->assertEqualsCanonicalizing(
            ['stock.view', 'prices.propose', 'sales.create', 'sales.void'],
            Permissions::forRole('manager')
        );
    }

    public function testManagerCannotSeeExecutorsMoneyOrPhotos(): void
    {
        foreach (['doors.view', 'doors.lookup', 'photos.view', 'work.view_all', 'work.view_own', 'finance.view_own', 'finance.view_all',
                  'finance.manage', 'rates.view', 'stats.view', 'reports.export', 'audit.view', 'users.manage', 'prices.approve'] as $p) {
            $this->assertFalse(Permissions::can('manager', $p), $p);
        }
    }

    public function testDirectorApprovesPricesAndCorrectsGrade(): void
    {
        foreach (['prices.approve', 'doors.grade', 'sales.view_all', 'stock.view'] as $p) {
            $this->assertTrue(Permissions::can('director', $p), $p);
        }
        foreach (['prices.propose', 'sales.create', 'sales.void'] as $p) {
            $this->assertFalse(Permissions::can('director', $p), $p);
        }
    }

    public function testOwnerOnlyViewsStockAndSales(): void
    {
        $this->assertTrue(Permissions::can('owner', 'stock.view'));
        $this->assertTrue(Permissions::can('owner', 'sales.view_all'));
        foreach (['prices.propose', 'prices.approve', 'sales.create', 'sales.void', 'doors.grade'] as $p) {
            $this->assertFalse(Permissions::can('owner', $p), $p);
        }
    }

    public function testMasterHasNoStockPermissions(): void
    {
        foreach (['stock.view', 'prices.propose', 'prices.approve', 'sales.create', 'sales.void', 'sales.view_all', 'doors.grade'] as $p) {
            $this->assertFalse(Permissions::can('master', $p), $p);
        }
    }

    public function testUnknownRoleHasNothing(): void
    {
        $this->assertSame([], Permissions::forRole('hacker'));
    }

    public function testExistingPermissionsOfOtherRolesUnchanged(): void
    {
        $this->assertEqualsCanonicalizing(
            ['work.register', 'work.view_own', 'work_types.view', 'doors.lookup', 'finance.view_own'],
            Permissions::forRole('master')
        );
        $this->assertTrue(Permissions::can('director', 'work.review'));
        $this->assertFalse(Permissions::can('owner', 'work.review'));
        $this->assertFalse(Permissions::can('owner', 'finance.manage'));
    }
}
