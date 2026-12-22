<?php
declare(strict_types=1);

namespace App\Core;

use Throwable;
use UnexpectedValueException;

/**
 * Реестр модулей. Модуль — папка с файлом module.json в modules/ (встроенные, входят в образ) или modules-ext/
 * (добавленные администратором сервера, монтируются в контейнер только на чтение).
 *
 * Принципы изоляции:
 *   - список модулей и их описание читаются из module.json БЕЗ выполнения кода модуля;
 *   - код модуля (routes.php, классы Modules\<Имя>\…) подключается только для включённого и исправного модуля;
 *   - любая ошибка модуля (нет файла, ошибка разбора, исключение) приводит к отключению только этого модуля в текущем запросе;
 *   - модуль не может занять маршруты ядра: его маршруты должны начинаться с /api/v1/<имя_модуля>;
 *   - модуль может объявлять только права, имя которых начинается с «<имя_модуля>.».
 * Если БД недоступна, встроенные модули считаются включёнными, добавленные — выключенными.
 *
 * Ограничение PHP: фатальную ошибку, которую нельзя перехватить (исчерпание памяти, повторное объявление класса),
 * реестр предотвратить не может; она затронет только запрос, в котором произошла.
 */
final class ModuleRegistry
{
    public const NAME_RE = '/^[a-z][a-z0-9_]{1,39}$/';
    private const FILE_RE = '/^[a-z0-9][a-z0-9._-]{0,80}\.(js|css)$/';
    private const PATH_RE = '/^[a-z][a-z0-9-]{1,40}$/';
    private const VIEW_RE = '/^[A-Za-z][A-Za-z0-9_]{0,40}$/';
    private const PERM_RE = '/^[a-z][a-z0-9_.]{1,60}$/';
    private const VERSION_RE = '/^\d{1,3}\.\d{1,3}\.\d{1,3}$/';
    private const ROLES = ['owner', 'master', 'director', 'manager'];
    /** Имена, зарезервированные за ядром (первый сегмент /api/v1/<имя>). По мере выноса блоков в модули список сокращается. */
    public const RESERVED = [
        'auth', 'users', 'doors', 'rates', 'photos', 'finance', 'payments', 'stats', 'export', 'audit', 'modules',
        'health', 'settings',
    ];
    /** События ядра, на которые модуль может подписаться (раздел events в module.json). */
    public const EVENTS = ['audit.logged'];

    private static ?self $instance = null;

    /** @var array<string,array<string,mixed>> */
    private array $modules = [];
    /** @var array<string,array{is_enabled:bool,version:?string}> */
    private array $state = [];
    private bool $autoloadRegistered = false;

    /**
     * @param array<int,array{0:string,1:string}> $roots пары [каталог, 'builtin'|'external']; при совпадении имён побеждает первый
     * @param callable $stateLoader возвращает name => ['is_enabled'=>bool,'version'=>?string]; может бросить исключение
     */
    public function __construct(array $roots, callable $stateLoader)
    {
        $this->discover($roots);
        try {
            $this->state = $stateLoader();
        } catch (Throwable $e) {
            Logger::error('Модули: состояние не прочитано, действуют значения по умолчанию: ' . $e->getMessage());
        }
    }

    public static function boot(): self
    {
        if (self::$instance === null) {
            $root = (string) Config::get('paths.root');
            self::$instance = new self(
                [[$root . '/modules', 'builtin'], [$root . '/modules-ext', 'external']],
                static function (): array {
                    $map = [];
                    $rows = Database::pdo()->query('SELECT name, is_enabled, version FROM modules')->fetchAll();
                    foreach ($rows as $r) {
                        $map[(string) $r['name']] = ['is_enabled' => (bool) (int) $r['is_enabled'], 'version' => $r['version']];
                    }
                    return $map;
                }
            );
            self::$instance->registerAutoload();
        }
        return self::$instance;
    }

    public static function isBooted(): bool
    {
        return self::$instance !== null;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    /** @return string[] */
    public static function grantsFor(string $role): array
    {
        return self::$instance === null ? [] : self::$instance->permissionGrants($role);
    }

    public static function studly(string $name): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $name)));
    }

    // ---------------------------------------------------------------- обнаружение

    private function discover(array $roots): void
    {
        foreach ($roots as [$dir, $source]) {
            if (!is_dir($dir)) {
                continue;
            }
            $entries = scandir($dir) ?: [];
            sort($entries, SORT_STRING);
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || !is_dir($dir . '/' . $entry)) {
                    continue;
                }
                if (!preg_match(self::NAME_RE, $entry) || in_array($entry, self::RESERVED, true)) {
                    Logger::error("Модули: папка '{$entry}' пропущена (недопустимое или зарезервированное имя)");
                    continue;
                }
                if (isset($this->modules[$entry])) {
                    Logger::error("Модули: '{$entry}' ({$source}) пропущен: такое имя уже занято");
                    continue;
                }
                $this->modules[$entry] = $this->readManifest($entry, $dir . '/' . $entry, $source);
            }
        }
    }

    /** @return array<string,mixed> */
    private function readManifest(string $name, string $path, string $source): array
    {
        $info = [
            'name' => $name, 'source' => $source, 'path' => $path, 'title' => $name, 'version' => '', 'description' => '',
            'ui' => ['scripts' => [], 'routes' => [], 'menu' => [], 'titles' => [], 'bottom_nav' => []], 'permissions' => [], 'error' => null,
            'prefixes' => [$name], 'events' => [],
        ];
        try {
            $file = $path . '/module.json';
            if (!is_file($file)) {
                throw new UnexpectedValueException('нет файла module.json');
            }
            $m = json_decode((string) file_get_contents($file), true, 16);
            if (!is_array($m)) {
                throw new UnexpectedValueException('module.json не читается как JSON');
            }
            if (($m['name'] ?? null) !== $name) {
                throw new UnexpectedValueException('имя в module.json не совпадает с именем папки');
            }
            $version = $m['version'] ?? null;
            if (!is_string($version) || !preg_match(self::VERSION_RE, $version)) {
                throw new UnexpectedValueException('версия должна иметь вид 1.0.0');
            }
            $info['version'] = $version;
            $info['title'] = self::text($m['title'] ?? $name, 120, 'title');
            $info['description'] = self::text($m['description'] ?? '', 300, 'description');

            $ui = $m['ui'] ?? [];
            if (!is_array($ui)) {
                throw new UnexpectedValueException('ui должен быть объектом');
            }
            foreach (self::asList($ui['scripts'] ?? [], 'ui.scripts') as $f) {
                if (!is_string($f) || !preg_match(self::FILE_RE, $f)) {
                    throw new UnexpectedValueException('недопустимое имя файла в ui.scripts');
                }
                if (!is_file($path . '/assets/' . $f)) {
                    throw new UnexpectedValueException('нет файла assets/' . $f);
                }
                $info['ui']['scripts'][] = $f;
            }
            $paths = [];
            foreach (self::asList($ui['routes'] ?? [], 'ui.routes') as $r) {
                if (!is_array($r) || !is_string($r['path'] ?? null) || !preg_match(self::PATH_RE, $r['path'])
                    || !is_string($r['view'] ?? null) || !preg_match(self::VIEW_RE, $r['view'])) {
                    throw new UnexpectedValueException('ошибка в описании ui.routes (path/view)');
                }
                $need = [];
                foreach (self::asList($r['need'] ?? [], 'ui.routes.need') as $p) {
                    if (!is_string($p) || !preg_match(self::PERM_RE, $p)) {
                        throw new UnexpectedValueException('недопустимое право в ui.routes.need');
                    }
                    $need[] = $p;
                }
                $reach = [];
                foreach (self::asList($r['reachable'] ?? [], 'ui.routes.reachable') as $role) {
                    if (!in_array($role, self::ROLES, true)) {
                        throw new UnexpectedValueException('неизвестная роль в ui.routes.reachable');
                    }
                    $reach[] = $role;
                }
                $paths[] = $r['path'];
                $info['ui']['routes'][] = [
                    'path' => $r['path'], 'view' => $r['view'], 'need' => $need, 'reachable' => $reach,
                    'title' => self::text($r['title'] ?? $r['path'], 80, 'ui.routes.title'),
                ];
            }
            foreach (self::asList($ui['menu'] ?? [], 'ui.menu') as $it) {
                if (!is_array($it) || !in_array($it['role'] ?? null, self::ROLES, true)
                    || !is_string($it['path'] ?? null) || !in_array($it['path'], $paths, true)) {
                    throw new UnexpectedValueException('ошибка в описании ui.menu (role/path)');
                }
                $after = $it['after'] ?? null;
                if ($after !== null && (!is_string($after) || !preg_match(self::PATH_RE, $after))) {
                    throw new UnexpectedValueException('ошибка в ui.menu.after');
                }
                $info['ui']['menu'][] = ['role' => $it['role'], 'path' => $it['path'], 'after' => $after];
            }
            // titles: другое название пункта меню для роли; bottom_nav: пункт нижней панели смартфона (у ролей, где она есть)
            foreach (self::asList($ui['titles'] ?? [], 'ui.titles') as $t) {
                if (!is_array($t) || !in_array($t['role'] ?? null, self::ROLES, true) || !is_string($t['path'] ?? null)
                    || !in_array($t['path'], $paths, true)) {
                    throw new UnexpectedValueException('ошибка в описании ui.titles (role/path)');
                }
                $info['ui']['titles'][] = ['role' => $t['role'], 'path' => $t['path'], 'title' => self::text($t['title'] ?? '', 80, 'ui.titles.title')];
            }
            foreach (self::asList($ui['bottom_nav'] ?? [], 'ui.bottom_nav') as $b) {
                if (!is_array($b) || !in_array($b['role'] ?? null, self::ROLES, true) || !is_string($b['path'] ?? null)
                    || !in_array($b['path'], $paths, true)) {
                    throw new UnexpectedValueException('ошибка в описании ui.bottom_nav (role/path)');
                }
                $after = $b['after'] ?? null;
                if ($after !== null && (!is_string($after) || !preg_match(self::PATH_RE, $after))) {
                    throw new UnexpectedValueException('ошибка в ui.bottom_nav.after');
                }
                $info['ui']['bottom_nav'][] = [
                    'role' => $b['role'], 'path' => $b['path'], 'after' => $after,
                    'label' => self::text($b['label'] ?? '', 40, 'ui.bottom_nav.label'),
                ];
            }

            $perms = $m['permissions'] ?? [];
            if (!is_array($perms)) {
                throw new UnexpectedValueException('permissions должен быть объектом');
            }
            foreach ($perms as $role => $list) {
                if (!in_array($role, self::ROLES, true)) {
                    throw new UnexpectedValueException('неизвестная роль в permissions');
                }
                foreach (self::asList($list, 'permissions') as $p) {
                    if (!is_string($p) || !preg_match(self::PERM_RE, $p) || strncmp($p, $name . '.', strlen($name) + 1) !== 0) {
                        throw new UnexpectedValueException("право должно начинаться с '{$name}.'");
                    }
                    $info['permissions'][$role][] = $p;
                }
            }

            $prefixes = [$name];
            foreach (self::asList($m['api_prefixes'] ?? [], 'api_prefixes') as $px) {
                if (!is_string($px) || !preg_match(self::PATH_RE, $px) || in_array($px, self::RESERVED, true) || in_array($px, $prefixes, true)) {
                    throw new UnexpectedValueException('недопустимый или зарезервированный адрес в api_prefixes');
                }
                $prefixes[] = $px;
            }
            $info['prefixes'] = $prefixes;

            $events = $m['events'] ?? [];
            if (!is_array($events)) {
                throw new UnexpectedValueException('events должен быть объектом');
            }
            $ns = 'Modules\\' . self::studly($name) . '\\';
            foreach ($events as $event => $handlers) {
                if (!in_array($event, self::EVENTS, true)) {
                    throw new UnexpectedValueException('неизвестное событие: ' . $event);
                }
                foreach (self::asList($handlers, 'events') as $handler) {
                    if (!is_string($handler) || !preg_match('/^[A-Za-z0-9_\\\\]+::[A-Za-z_][A-Za-z0-9_]*$/', $handler)
                        || strncmp($handler, $ns, strlen($ns)) !== 0) {
                        throw new UnexpectedValueException("обработчик события должен иметь вид {$ns}Класс::метод");
                    }
                    $info['events'][$event][] = $handler;
                }
            }
        } catch (Throwable $e) {
            $info['error'] = mb_substr($e->getMessage(), 0, 300);
            $info['ui'] = ['scripts' => [], 'routes' => [], 'menu' => [], 'titles' => [], 'bottom_nav' => []];
            $info['permissions'] = [];
            $info['prefixes'] = [$name];
            $info['events'] = [];
        }
        return $info;
    }

    /** @param mixed $v @return array<int,mixed> */
    private static function asList($v, string $what): array
    {
        if (!is_array($v) || ($v !== [] && array_keys($v) !== range(0, count($v) - 1))) {
            throw new UnexpectedValueException($what . ' должен быть списком');
        }
        return $v;
    }

    /** @param mixed $v */
    private static function text($v, int $max, string $what): string
    {
        if (!is_string($v) || trim($v) === '' && (str_ends_with($what, 'title') || str_ends_with($what, 'label')) || mb_strlen($v) > $max) {
            throw new UnexpectedValueException($what . ': ожидается строка до ' . $max . ' символов');
        }
        return trim($v);
    }

    // ---------------------------------------------------------------- состояние

    /** Включён ли модуль (без учёта ошибок). */
    private function enabledFlag(array $info): bool
    {
        if (isset($this->state[$info['name']])) {
            return $this->state[$info['name']]['is_enabled'];
        }
        return $info['source'] === 'builtin';
    }

    private function statusOf(array $info): string
    {
        if ($info['error'] !== null) {
            return 'error';
        }
        if ($this->enabledFlag($info)) {
            return 'enabled';
        }
        return isset($this->state[$info['name']]) ? 'disabled' : 'new';
    }

    /** @return array<string,array<string,mixed>> включённые и исправные модули (имя => описание) */
    public function active(): array
    {
        return array_filter($this->modules, function (array $m): bool {
            return $m['error'] === null && $this->enabledFlag($m);
        });
    }

    /** Описание модуля вместе с путём (только для внутреннего использования); null — такой папки нет. */
    public function find(string $name): ?array
    {
        return $this->modules[$name] ?? null;
    }

    /** Известен ли модуль: есть папка или запись в БД. */
    public function knows(string $name): bool
    {
        return isset($this->modules[$name]) || isset($this->state[$name]);
    }

    /** Список для страницы администратора (без путей на диске). Модули с записью в БД, но без папки, имеют статус missing. */
    public function all(): array
    {
        $out = [];
        foreach ($this->modules as $m) {
            $out[] = [
                'name' => $m['name'], 'title' => $m['title'], 'version' => $m['version'], 'description' => $m['description'],
                'source' => $m['source'], 'status' => $this->statusOf($m), 'error' => $m['error'],
            ];
        }
        foreach ($this->state as $name => $row) {
            if (!isset($this->modules[$name])) {
                $out[] = [
                    'name' => $name, 'title' => $name, 'version' => (string) ($row['version'] ?? ''), 'description' => '',
                    'source' => 'unknown', 'status' => 'missing', 'error' => null,
                ];
            }
        }
        return $out;
    }

    public function markFailed(string $name, string $message): void
    {
        if (isset($this->modules[$name])) {
            $this->modules[$name]['error'] = mb_substr($message, 0, 300);
        }
    }

    // ---------------------------------------------------------------- подключение кода

    public function registerAutoload(): void
    {
        if ($this->autoloadRegistered) {
            return;
        }
        $this->autoloadRegistered = true;
        spl_autoload_register(function (string $class): void {
            if (strncmp($class, 'Modules\\', 8) !== 0) {
                return;
            }
            $parts = explode('\\', $class);
            if (count($parts) < 3) {
                return;
            }
            foreach ($this->active() as $name => $m) {
                if (self::studly($name) !== $parts[1]) {
                    continue;
                }
                $rel = implode('/', array_slice($parts, 2));
                if (!preg_match('#^[A-Za-z0-9_/]+$#', $rel)) {
                    return;
                }
                $file = $m['path'] . '/src/' . $rel . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
                return;
            }
        });
    }

    /**
     * Регистрирует маршруты включённых модулей. Маршруты модуля сначала собираются во временном роутере и проверяются;
     * если что-то не так, не регистрируется ни один маршрут этого модуля, остальные модули не затрагиваются.
     */
    public function registerRoutes(Router $router): void
    {
        $claimed = [];                                                     // адрес => модуль, уже занявший его
        foreach ($this->active() as $name => $m) {
            try {
                $file = $m['path'] . '/routes.php';
                if (!is_file($file)) {
                    continue;                                              // модуль без собственного API
                }
                $factory = require $file;
                if (!is_callable($factory)) {
                    throw new UnexpectedValueException('routes.php должен возвращать функцию function (Router $router): void');
                }
                $tmp = new Router();
                $factory($tmp);
                foreach ($m['prefixes'] as $px) {
                    if (isset($claimed[$px])) {
                        throw new UnexpectedValueException("адрес /api/v1/{$px} уже занят модулем '{$claimed[$px]}'");
                    }
                }
                foreach ($tmp->routes() as [, $pattern]) {
                    $inside = false;
                    foreach ($m['prefixes'] as $px) {
                        $prefix = '/api/v1/' . $px;
                        if ($pattern === $prefix || strncmp($pattern, $prefix . '/', strlen($prefix) + 1) === 0) {
                            $inside = true;
                            break;
                        }
                    }
                    if (!$inside) {
                        throw new UnexpectedValueException("маршрут {$pattern} вне адресов модуля");
                    }
                }
                foreach ($tmp->routes() as [$method, $pattern, $handler]) {
                    $router->add($method, $pattern, self::guarded($name, $handler));
                }
                foreach ($m['prefixes'] as $px) {
                    $claimed[$px] = $name;
                }
            } catch (Throwable $e) {
                $this->markFailed($name, $e->getMessage());
                Logger::error("Модуль '{$name}' отключён в этом запросе: " . get_class($e) . ': ' . $e->getMessage(),
                    ['file' => $e->getFile(), 'line' => $e->getLine()]);
            }
        }
    }

    /** Подписывает включённые исправные модули на события ядра (раздел events в module.json). Вызывать после registerRoutes. */
    public function registerEvents(): void
    {
        foreach ($this->active() as $name => $m) {
            foreach ($m['events'] as $event => $handlers) {
                foreach ($handlers as $handler) {
                    [$class, $method] = explode('::', $handler, 2);
                    Events::listen($event, $name, static function (...$args) use ($class, $method): void {
                        $class::$method(...$args);
                    });
                }
            }
        }
    }

    /** Обработчик модуля: любая неожиданная ошибка превращается в 503 только для этого раздела. */
    private static function guarded(string $module, callable $handler): callable
    {
        return static function (Request $request) use ($module, $handler): Response {
            try {
                return $handler($request);
            } catch (ApiException $e) {
                throw $e;
            } catch (Throwable $e) {
                Logger::error("Модуль '{$module}': " . get_class($e) . ': ' . $e->getMessage(),
                    ['file' => $e->getFile(), 'line' => $e->getLine()]);
                throw new ApiException('MODULE_UNAVAILABLE', 'Раздел временно недоступен', 503);
            }
        };
    }

    // ---------------------------------------------------------------- данные для интерфейса и прав

    /** @return string[] */
    public function permissionGrants(string $role): array
    {
        $out = [];
        foreach ($this->active() as $m) {
            foreach ($m['permissions'][$role] ?? [] as $p) {
                $out[] = $p;
            }
        }
        return array_values(array_unique($out));
    }

    /** Описание включённых модулей для фронтенда: скрипты, экраны и пункты меню. */
    public function activeForClient(): array
    {
        $out = [];
        foreach ($this->active() as $name => $m) {
            $scripts = [];
            foreach ($m['ui']['scripts'] as $f) {
                $v = $m['version'] . '-' . (int) @filemtime($m['path'] . '/assets/' . $f);
                $scripts[] = '/api/v1/modules/' . $name . '/assets/' . $f . '?v=' . $v;
            }
            $out[] = [
                'name' => $name, 'title' => $m['title'], 'version' => $m['version'],
                'scripts' => $scripts, 'routes' => $m['ui']['routes'], 'menu' => $m['ui']['menu'],
                'titles' => $m['ui']['titles'], 'bottom_nav' => $m['ui']['bottom_nav'],
            ];
        }
        return $out;
    }

    /** Полный путь к файлу из assets/ включённого модуля или null. Выход за пределы assets/ исключён. */
    public function assetPath(string $name, string $file): ?string
    {
        $m = $this->active()[$name] ?? null;
        if ($m === null || !preg_match(self::FILE_RE, $file)) {
            return null;
        }
        $dir = realpath($m['path'] . '/assets');
        $full = realpath($m['path'] . '/assets/' . $file);
        if ($dir === false || $full === false || strncmp($full, $dir . DIRECTORY_SEPARATOR, strlen($dir) + 1) !== 0 || !is_file($full)) {
            return null;
        }
        return $full;
    }
}
