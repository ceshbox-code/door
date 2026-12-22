<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Core\ApiException;
use App\Core\Events;
use App\Core\ModuleRegistry;
use App\Core\Request;
use App\Core\Router;
use PHPUnit\Framework\TestCase;

/** Реестр модулей: изоляция сбоев, права, маршруты, файлы. БД не нужна: состояние подставляется функцией. */
final class ModuleRegistryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/door-mod-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/builtin', 0777, true);
        mkdir($this->root . '/external', 0777, true);
    }

    protected function tearDown(): void
    {
        Events::reset();
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->root);
    }

    /** @param array<string,mixed> $manifest */
    private function module(string $where, string $name, array $manifest = [], ?string $routes = null): string
    {
        $dir = $this->root . '/' . $where . '/' . $name;
        mkdir($dir . '/assets', 0777, true);
        $m = array_merge(['name' => $name, 'title' => ucfirst($name), 'version' => '1.0.0'], $manifest);
        file_put_contents($dir . '/module.json', json_encode($m, JSON_UNESCAPED_UNICODE));
        if ($routes !== null) {
            file_put_contents($dir . '/routes.php', $routes);
        }
        return $dir;
    }

    private function registry(?callable $state = null): ModuleRegistry
    {
        return new ModuleRegistry(
            [[$this->root . '/builtin', 'builtin'], [$this->root . '/external', 'external']],
            $state ?? static fn(): array => []
        );
    }

    private function statusOf(ModuleRegistry $r, string $name): ?string
    {
        foreach ($r->all() as $row) {
            if ($row['name'] === $name) {
                return $row['status'];
            }
        }
        return null;
    }

    public function testBuiltinWithoutStateIsEnabledExternalIsNew(): void
    {
        $this->module('builtin', 'alpha');
        $this->module('external', 'beta');
        $r = $this->registry();
        $this->assertSame('enabled', $this->statusOf($r, 'alpha'));
        $this->assertSame('new', $this->statusOf($r, 'beta'));
        $this->assertSame(['alpha'], array_keys($r->active()));
    }

    public function testDatabaseFailureKeepsBuiltinAndDisablesExternal(): void
    {
        $this->module('builtin', 'alpha');
        $this->module('external', 'beta');
        $r = $this->registry(static function (): array {
            throw new \RuntimeException('БД недоступна');
        });
        $this->assertSame(['alpha'], array_keys($r->active()));
    }

    public function testStateFromDatabaseOverridesDefaults(): void
    {
        $this->module('builtin', 'alpha');
        $this->module('external', 'beta');
        $r = $this->registry(static fn(): array => [
            'alpha' => ['is_enabled' => false, 'version' => '1.0.0'],
            'beta'  => ['is_enabled' => true, 'version' => '1.0.0'],
        ]);
        $this->assertSame(['beta'], array_keys($r->active()));
        $this->assertSame('disabled', $this->statusOf($r, 'alpha'));
    }

    public function testRowWithoutFolderIsMissingAndNotActive(): void
    {
        $r = $this->registry(static fn(): array => ['ghost' => ['is_enabled' => true, 'version' => '1.0.0']]);
        $this->assertSame('missing', $this->statusOf($r, 'ghost'));
        $this->assertSame([], $r->active());
    }

    public function testBrokenManifestOnlyAffectsItsModule(): void
    {
        $this->module('builtin', 'good');
        $dir = $this->module('builtin', 'bad');
        file_put_contents($dir . '/module.json', '{ не json');
        $r = $this->registry();
        $this->assertSame('error', $this->statusOf($r, 'bad'));
        $this->assertSame(['good'], array_keys($r->active()));
    }

    public function testMissingManifestIsError(): void
    {
        mkdir($this->root . '/builtin/nomanifest', 0777, true);
        $this->assertSame('error', $this->statusOf($this->registry(), 'nomanifest'));
    }

    public function testManifestNameMustMatchFolder(): void
    {
        $this->module('builtin', 'alpha', ['name' => 'other']);
        $this->assertSame('error', $this->statusOf($this->registry(), 'alpha'));
    }

    public function testInvalidAndReservedNamesAreSkipped(): void
    {
        $this->module('builtin', 'Bad-Name');
        $this->module('builtin', 'users');
        $this->assertSame([], $this->registry()->all());
    }

    public function testBuiltinWinsOverExternalWithSameName(): void
    {
        $this->module('builtin', 'alpha', ['title' => 'Builtin']);
        $this->module('external', 'alpha', ['title' => 'External']);
        $rows = $this->registry()->all();
        $this->assertCount(1, $rows);
        $this->assertSame('Builtin', $rows[0]['title']);
    }

    public function testPermissionMustStartWithModuleName(): void
    {
        $this->module('builtin', 'alpha', ['permissions' => ['owner' => ['finance.manage']]]);
        $this->assertSame('error', $this->statusOf($this->registry(), 'alpha'));
    }

    public function testPermissionGrantsComeOnlyFromActiveModules(): void
    {
        $this->module('builtin', 'alpha', ['permissions' => ['owner' => ['alpha.view']]]);
        $this->module('external', 'beta', ['permissions' => ['owner' => ['beta.view']]]);
        $r = $this->registry();
        $this->assertSame(['alpha.view'], $r->permissionGrants('owner'));
        $this->assertSame([], $r->permissionGrants('master'));
    }

    public function testScriptFileMustExist(): void
    {
        $this->module('builtin', 'alpha', ['ui' => ['scripts' => ['a.js']]]);
        $this->assertSame('error', $this->statusOf($this->registry(), 'alpha'));
    }

    public function testRoutesAreRegisteredAndWrappedFor503(): void
    {
        $this->module('builtin', 'alpha', [], '<?php use App\Core\Router; return static function (Router $r): void {
            $r->get("/api/v1/alpha/boom", static function ($req) { throw new \LogicException("внутренняя ошибка"); });
        };');
        $router = new Router();
        $this->registry()->registerRoutes($router);
        $routes = $router->routes();
        $this->assertCount(1, $routes);
        $handler = $routes[0][2];
        $request = (new \ReflectionClass(Request::class))->newInstanceWithoutConstructor();
        try {
            $handler($request);
            $this->fail('Ожидалась ApiException');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->httpStatus);
            $this->assertSame('MODULE_UNAVAILABLE', $e->errorCode);
            $this->assertStringNotContainsString('внутренняя', $e->getMessage());
        }
    }

    public function testRouteOutsideModulePrefixDisablesModuleOnly(): void
    {
        $this->module('builtin', 'evil', [], '<?php use App\Core\Router; return static function (Router $r): void {
            $r->get("/api/v1/evil/ok", static fn($q) => null);
            $r->get("/api/v1/finance/summary", static fn($q) => null);
        };');
        $this->module('builtin', 'good', [], '<?php use App\Core\Router; return static function (Router $r): void {
            $r->get("/api/v1/good/ok", static fn($q) => null);
        };');
        $router = new Router();
        $reg = $this->registry();
        $reg->registerRoutes($router);
        $patterns = array_column($router->routes(), 1);
        $this->assertSame(['/api/v1/good/ok'], $patterns);
        $this->assertSame('error', $this->statusOf($reg, 'evil'));
    }

    public function testBrokenRoutesFileDoesNotStopOtherModules(): void
    {
        $this->module('builtin', 'aaa', [], '<?php это не php;');
        $this->module('builtin', 'zzz', [], '<?php use App\Core\Router; return static function (Router $r): void {
            $r->get("/api/v1/zzz/ok", static fn($q) => null);
        };');
        $router = new Router();
        $reg = $this->registry();
        $reg->registerRoutes($router);
        $this->assertSame(['/api/v1/zzz/ok'], array_column($router->routes(), 1));
        $this->assertSame('error', $this->statusOf($reg, 'aaa'));
        $this->assertSame(['zzz'], array_keys($reg->active()));
    }

    public function testRoutesOfDisabledModuleAreNotLoaded(): void
    {
        $this->module('external', 'beta', [], '<?php use App\Core\Router; return static function (Router $r): void {
            $r->get("/api/v1/beta/ok", static fn($q) => null);
        };');
        $router = new Router();
        $this->registry()->registerRoutes($router);          // external без записи в БД — выключен
        $this->assertSame([], $router->routes());
    }

    public function testAssetPathAllowsOnlyFilesInsideAssets(): void
    {
        $dir = $this->module('builtin', 'alpha', ['ui' => ['scripts' => ['a.js']]]);
        file_put_contents($dir . '/assets/a.js', '// ok');
        file_put_contents($dir . '/secret.js', '// secret');
        $r = $this->registry();
        $this->assertNotNull($r->assetPath('alpha', 'a.js'));
        $this->assertNull($r->assetPath('alpha', '../secret.js'));
        $this->assertNull($r->assetPath('alpha', 'secret.js'));
        $this->assertNull($r->assetPath('alpha', 'a.php'));
        $this->assertNull($r->assetPath('nope', 'a.js'));
    }

    public function testAssetOfDisabledModuleIsNotServed(): void
    {
        $dir = $this->module('external', 'beta', ['ui' => ['scripts' => ['a.js']]]);
        file_put_contents($dir . '/assets/a.js', '// ok');
        $this->assertNull($this->registry()->assetPath('beta', 'a.js'));
    }

    public function testStudlyName(): void
    {
        $this->assertSame('Backups', ModuleRegistry::studly('backups'));
        $this->assertSame('MyModule', ModuleRegistry::studly('my_module'));
    }

    // ---------------------------------------------------------------- api_prefixes, events, reachable

    public function testExtraApiPrefixIsAllowedForRoutes(): void
    {
        $this->module('builtin', 'notif', ['api_prefixes' => ['push']], '<?php use App\Core\Router; return static function (Router $r): void {
            $r->get("/api/v1/notif/a", static fn($q) => null);
            $r->get("/api/v1/push/b", static fn($q) => null);
        };');
        $router = new Router();
        $this->registry()->registerRoutes($router);
        $this->assertSame(['/api/v1/notif/a', '/api/v1/push/b'], array_column($router->routes(), 1));
    }

    public function testReservedApiPrefixIsRejected(): void
    {
        $this->module('builtin', 'alpha', ['api_prefixes' => ['users']]);
        $this->assertSame('error', $this->statusOf($this->registry(), 'alpha'));
    }

    public function testTwoModulesCannotClaimSamePrefix(): void
    {
        $routes = '<?php use App\Core\Router; return static function (Router $r): void {
            $r->get("/api/v1/shared/x", static fn($q) => null);
        };';
        $this->module('builtin', 'aaa', ['api_prefixes' => ['shared']], $routes);
        $this->module('builtin', 'bbb', ['api_prefixes' => ['shared']], $routes);
        $router = new Router();
        $reg = $this->registry();
        $reg->registerRoutes($router);
        $this->assertCount(1, $router->routes());
        $this->assertSame('enabled', $this->statusOf($reg, 'aaa'));
        $this->assertSame('error', $this->statusOf($reg, 'bbb'));
    }

    public function testRouteOutsideAllPrefixesStillRejected(): void
    {
        $this->module('builtin', 'alpha', ['api_prefixes' => ['push']], '<?php use App\Core\Router; return static function (Router $r): void {
            $r->get("/api/v1/finance/x", static fn($q) => null);
        };');
        $router = new Router();
        $this->registry()->registerRoutes($router);
        $this->assertSame([], $router->routes());
    }

    public function testEventHandlerMustBelongToModuleNamespace(): void
    {
        $this->module('builtin', 'alpha', ['events' => ['audit.logged' => ['App\Services\NotificationService::fromAudit']]]);
        $this->assertSame('error', $this->statusOf($this->registry(), 'alpha'));
    }

    public function testUnknownEventIsRejected(): void
    {
        $this->module('builtin', 'alpha', ['events' => ['something.happened' => ['Modules\Alpha\L::h']]]);
        $this->assertSame('error', $this->statusOf($this->registry(), 'alpha'));
    }

    public function testReachableMustUseKnownRoles(): void
    {
        $this->module('builtin', 'alpha', ['ui' => ['routes' => [['path' => 'alpha', 'view' => 'alpha', 'need' => [], 'reachable' => ['hacker']]]]]);
        $this->assertSame('error', $this->statusOf($this->registry(), 'alpha'));
    }

    public function testEventsAreDeliveredToActiveModulesAndFailuresAreIsolated(): void
    {
        $dir = $this->module('builtin', 'evtgood', ['events' => ['audit.logged' => ['Modules\Evtgood\Listener::handle']]]);
        mkdir($dir . '/src');
        file_put_contents($dir . '/src/Listener.php', '<?php namespace Modules\Evtgood; final class Listener {
            public static array $calls = [];
            public static function handle(...$a): void { self::$calls[] = $a; }
        }');
        // подписчик с отсутствующим классом: сбой не должен ни прерывать операцию, ни мешать соседям
        $this->module('builtin', 'evtbad', ['events' => ['audit.logged' => ['Modules\Evtbad\Missing::handle']]]);
        // выключенный модуль событий не получает
        $dir3 = $this->module('external', 'evtoff', ['events' => ['audit.logged' => ['Modules\Evtoff\Listener::handle']]]);
        mkdir($dir3 . '/src');
        file_put_contents($dir3 . '/src/Listener.php', '<?php namespace Modules\Evtoff; final class Listener {
            public static function handle(...$a): void { throw new \LogicException("не должен вызываться"); }
        }');

        $reg = $this->registry();
        $reg->registerAutoload();
        $reg->registerEvents();
        Events::dispatch('audit.logged', [7, 'work.registered', 'work_record', 42, ['x' => 1], null]);

        $this->assertSame([[7, 'work.registered', 'work_record', 42, ['x' => 1], null]], \Modules\Evtgood\Listener::$calls);
    }

    public function testDispatchWithoutListenersIsNoop(): void
    {
        Events::dispatch('audit.logged', [null, 'a', 'b', null, null, null]);
        $this->assertTrue(true);
    }

    // ---------------------------------------------------------------- titles, bottom_nav (этап 3)

    public function testTitlesAndBottomNavAreExposedToClient(): void
    {
        $dir = $this->module('builtin', 'alpha', ['ui' => [
            'scripts' => ['a.js'],
            'routes' => [['path' => 'alpha', 'view' => 'alpha', 'need' => [], 'title' => 'Альфа']],
            'menu' => [['role' => 'manager', 'path' => 'alpha', 'after' => 'home']],
            'titles' => [['role' => 'manager', 'path' => 'alpha', 'title' => 'Малая альфа']],
            'bottom_nav' => [['role' => 'manager', 'path' => 'alpha', 'label' => 'Альфа', 'after' => 'home']],
        ]]);
        file_put_contents($dir . '/assets/a.js', '// ok');
        $client = $this->registry()->activeForClient();
        $this->assertCount(1, $client);
        $this->assertSame('Малая альфа', $client[0]['titles'][0]['title']);
        $this->assertSame('Альфа', $client[0]['bottom_nav'][0]['label']);
        $this->assertSame('home', $client[0]['bottom_nav'][0]['after']);
    }

    public function testTitleForUndeclaredRouteIsError(): void
    {
        $this->module('builtin', 'alpha', ['ui' => [
            'routes' => [['path' => 'alpha', 'view' => 'alpha', 'need' => []]],
            'titles' => [['role' => 'manager', 'path' => 'other', 'title' => 'X']],
        ]]);
        $this->assertSame('error', $this->statusOf($this->registry(), 'alpha'));
    }

    public function testBottomNavWithoutLabelIsError(): void
    {
        $this->module('builtin', 'alpha', ['ui' => [
            'routes' => [['path' => 'alpha', 'view' => 'alpha', 'need' => []]],
            'bottom_nav' => [['role' => 'manager', 'path' => 'alpha', 'label' => '']],
        ]]);
        $this->assertSame('error', $this->statusOf($this->registry(), 'alpha'));
    }

    public function testStockSalesPricesNamesAreNoLongerReserved(): void
    {
        $this->module('builtin', 'warehouse', ['api_prefixes' => ['stock', 'prices', 'sales']]);
        $this->assertSame('enabled', $this->statusOf($this->registry(), 'warehouse'));
    }

    public function testRealModulesManifestsAreValid(): void
    {
        $reg = new ModuleRegistry([[dirname(__DIR__, 2) . '/modules', 'builtin']], static fn(): array => []);
        foreach ($reg->all() as $row) {
            $this->assertNull($row['error'], 'module.json модуля ' . $row['name'] . ': ' . $row['error']);
            $this->assertSame('enabled', $row['status']);
        }
        $names = array_column($reg->all(), 'name');
        sort($names);
        $this->assertSame(['backups', 'notifications', 'warehouse'], $names);
    }
}
