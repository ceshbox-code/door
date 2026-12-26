<?php
declare(strict_types=1);

namespace Modules\Doormodels;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tx;
use App\Models\Door;
use App\Services\AuditService;

final class Controller
{
    /** Привязывает код к двери. Чужой или уже заданный другой код не перезаписывается. */
    public function scan(Request $r): Response
    {
        $in = $r->json();
        $code = self::code($in['barcode'] ?? null);
        $number = Door::normalizeNumber((string) ($in['door_number'] ?? ''));
        $uid = (int) $r->user['id'];
        $door = $this->row('SELECT id FROM doors WHERE number = ?', [$number]);
        if (!$door) {
            throw new ApiException('DOOR_NOT_FOUND', 'Дверь не найдена', 404);
        }
        if ($r->user['role'] === 'master' && !$this->row('SELECT id FROM work_records WHERE door_id = ? AND user_id = ? AND voided_at IS NULL LIMIT 1', [$door['id'], $uid])) {
            throw new ApiException('FORBIDDEN', 'Нет вашей работы по этой двери', 403);
        }
        // INSERT IGNORE по первичному ключу door_id: при одновременной отправке остаётся первый код
        $added = $this->run('INSERT IGNORE INTO door_barcodes (door_id, barcode, scanned_by, scanned_at) VALUES (?, ?, ?, UTC_TIMESTAMP())', [$door['id'], $code, $uid])->rowCount();
        $stored = $this->row('SELECT barcode FROM door_barcodes WHERE door_id = ?', [$door['id']]);
        if ($stored['barcode'] !== $code) {
            throw new ApiException('BARCODE_CONFLICT', 'У этой двери уже записан другой штрихкод: ' . $stored['barcode'], 409);
        }
        if ($added) {
            (new AuditService())->log($uid, 'door.barcode', 'door', (int) $door['id'], null, ['barcode' => $code], null, $r->ip);
        }
        $m = $this->row('SELECT m.name FROM door_model_codes c JOIN door_models m ON m.id = c.model_id WHERE c.barcode = ?', [$code]);
        return Response::ok(['model' => $m['name'] ?? null]);
    }

    /** Модели сразу для нескольких дверей: ?numbers=D-000001,D-000002 (не больше 200). */
    public function doors(Request $r): Response
    {
        $n = array_slice(array_values(array_filter(array_map([Door::class, 'normalizeNumber'], explode(',', (string) ($_GET['numbers'] ?? ''))))), 0, 200);
        if (!$n) {
            return Response::ok(['items' => []]);
        }
        $in = implode(',', array_fill(0, count($n), '?'));
        return Response::ok(['items' => $this->run("SELECT d.number, b.barcode, m.name AS model FROM doors d JOIN door_barcodes b ON b.door_id = d.id
            LEFT JOIN door_model_codes c ON c.barcode = b.barcode LEFT JOIN door_models m ON m.id = c.model_id WHERE d.number IN ($in)", $n)->fetchAll(\PDO::FETCH_ASSOC)]);
    }

    /** Исправление ошибочно отсканированного кода (директор), с записью старого значения в аудит. */
    public function fix(Request $r): Response
    {
        $in = $r->json();
        $code = self::code($in['barcode'] ?? null);
        $old = $this->row('SELECT b.door_id, b.barcode FROM door_barcodes b JOIN doors d ON d.id = b.door_id WHERE d.number = ?',
            [Door::normalizeNumber((string) ($in['door_number'] ?? ''))]);
        if (!$old) {
            throw new ApiException('NOT_FOUND', 'У двери нет штрихкода', 404);
        }
        $this->run('UPDATE door_barcodes SET barcode = ? WHERE door_id = ?', [$code, $old['door_id']]);
        (new AuditService())->log((int) $r->user['id'], 'door.barcode_fix', 'door', (int) $old['door_id'],
            ['barcode' => $old['barcode']], ['barcode' => $code], null, $r->ip);
        return Response::ok(['barcode' => $code]);
    }

    public function index(Request $r): Response
    {
        return Response::ok(['items' => $this->run('SELECT b.barcode, m.name AS model, COUNT(*) AS doors FROM door_barcodes b
            LEFT JOIN door_model_codes c ON c.barcode = b.barcode LEFT JOIN door_models m ON m.id = c.model_id
            GROUP BY b.barcode, m.name ORDER BY m.name IS NOT NULL, b.barcode')->fetchAll(\PDO::FETCH_ASSOC),
            'models' => $this->run('SELECT m.id, m.name, COUNT(c.barcode) AS codes FROM door_models m
            LEFT JOIN door_model_codes c ON c.model_id = m.id GROUP BY m.id, m.name ORDER BY m.name')->fetchAll(\PDO::FETCH_ASSOC)]);
    }

    public function assign(Request $r): Response
    {
        $in = $r->json();
        $code = self::code($in['barcode'] ?? null);
        $name = trim((string) ($in['model'] ?? ''));
        if ($name === '' || mb_strlen($name) > 190) {
            throw new ApiException('VALIDATION_ERROR', 'Укажите название модели (до 190 знаков)', 422);
        }
        $old = $this->row('SELECT m.name FROM door_model_codes c JOIN door_models m ON m.id = c.model_id WHERE c.barcode = ?', [$code]);
        $this->run('INSERT INTO door_models (name) VALUES (?) ON DUPLICATE KEY UPDATE name = name', [$name]);
        $id = $this->row('SELECT id FROM door_models WHERE name = ?', [$name])['id'];
        $this->run('INSERT INTO door_model_codes (barcode, model_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE model_id = ?', [$code, $id, $id]);
        (new AuditService())->log((int) $r->user['id'], 'door_model.assign', 'door_model', (int) $id,
            $old ? ['model' => $old['name']] : null, ['barcode' => $code, 'model' => $name], null, $r->ip);
        return Response::ok(['model' => $name]);
    }

    /** Одна кнопка «Сохранить»: переименования моделей и привязки кодов, всё или ничего. */
    public function save(Request $r): Response
    {
        $in = $r->json();
        $uid = (int) $r->user['id'];
        $rename = is_array($in['rename'] ?? null) ? $in['rename'] : [];
        $codes = is_array($in['codes'] ?? null) ? $in['codes'] : [];
        Tx::run(function () use ($rename, $codes, $uid, $r) {
            foreach ($rename as $x) {
                $id = (int) ($x['id'] ?? 0);
                $name = self::name($x['name'] ?? null);
                $old = $this->row('SELECT name FROM door_models WHERE id = ? FOR UPDATE', [$id]);
                if (!$old) {
                    throw new ApiException('NOT_FOUND', 'Модель не найдена, обновите страницу', 404);
                }
                if ($this->row('SELECT id FROM door_models WHERE name = ? AND id <> ?', [$name, $id])) {
                    throw new ApiException('MODEL_EXISTS', 'Модель «' . $name . '» уже есть', 409);
                }
                $this->run('UPDATE door_models SET name = ? WHERE id = ?', [$name, $id]);
                (new AuditService())->log($uid, 'door_model.rename', 'door_model', $id, ['model' => $old['name']], ['model' => $name], null, $r->ip);
            }
            foreach ($codes as $x) {
                $code = self::code($x['barcode'] ?? null);
                $raw = trim((string) ($x['model'] ?? ''));
                $old = $this->row('SELECT m.id, m.name FROM door_model_codes c JOIN door_models m ON m.id = c.model_id WHERE c.barcode = ?', [$code]);
                if ($raw === '') {                                   // пустое поле — отвязать код от модели
                    if ($old) {
                        $this->run('DELETE FROM door_model_codes WHERE barcode = ?', [$code]);
                        (new AuditService())->log($uid, 'door_model.unassign', 'door_model', (int) $old['id'], ['barcode' => $code, 'model' => $old['name']], null, null, $r->ip);
                    }
                    continue;
                }
                $name = self::name($raw);
                $this->run('INSERT INTO door_models (name) VALUES (?) ON DUPLICATE KEY UPDATE name = name', [$name]);
                $id = (int) $this->row('SELECT id FROM door_models WHERE name = ?', [$name])['id'];
                $this->run('INSERT INTO door_model_codes (barcode, model_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE model_id = ?', [$code, $id, $id]);
                (new AuditService())->log($uid, 'door_model.assign', 'door_model', $id,
                    $old ? ['model' => $old['name']] : null, ['barcode' => $code, 'model' => $name], null, $r->ip);
            }
        });
        return Response::ok([]);
    }

    public function create(Request $r): Response
    {
        $name = self::name($r->json()['name'] ?? null);
        $added = $this->run('INSERT IGNORE INTO door_models (name) VALUES (?)', [$name])->rowCount();
        if (!$added) {
            throw new ApiException('MODEL_EXISTS', 'Модель «' . $name . '» уже есть', 409);
        }
        $id = (int) $this->row('SELECT id FROM door_models WHERE name = ?', [$name])['id'];
        (new AuditService())->log((int) $r->user['id'], 'door_model.create', 'door_model', $id, null, ['model' => $name], null, $r->ip);
        return Response::ok(['id' => $id, 'name' => $name]);
    }

    /** Карточка модели: штрихкоды и двери (не больше 200 последних). */
    public function show(Request $r): Response
    {
        $id = (int) ($r->params['id'] ?? 0);
        $model = $this->row('SELECT id, name FROM door_models WHERE id = ?', [$id]);
        if (!$model) {
            throw new ApiException('NOT_FOUND', 'Модель не найдена, обновите страницу', 404);
        }
        $codes = array_column($this->run('SELECT barcode FROM door_model_codes WHERE model_id = ? ORDER BY barcode', [$id])->fetchAll(\PDO::FETCH_ASSOC), 'barcode');
        $from = 'FROM door_model_codes c JOIN door_barcodes b ON b.barcode = c.barcode JOIN doors d ON d.id = b.door_id WHERE c.model_id = ?';
        return Response::ok([
            'id' => $id, 'name' => $model['name'], 'codes' => $codes,
            'doors_total' => (int) $this->row('SELECT COUNT(*) AS n ' . $from, [$id])['n'],
            'doors' => array_column($this->run('SELECT d.number ' . $from . ' ORDER BY d.id DESC LIMIT 200', [$id])->fetchAll(\PDO::FETCH_ASSOC), 'number'),
        ]);
    }

    /** Удаляет модель и её привязки. Штрихкоды дверей остаются, их модель становится «не определена». */
    public function delete(Request $r): Response
    {
        $id = (int) ($r->params['id'] ?? 0);
        $uid = (int) $r->user['id'];
        Tx::run(function () use ($id, $uid, $r) {
            $old = $this->row('SELECT name FROM door_models WHERE id = ? FOR UPDATE', [$id]);
            if (!$old) {
                throw new ApiException('NOT_FOUND', 'Модель не найдена, обновите страницу', 404);
            }
            $codes = array_column($this->run('SELECT barcode FROM door_model_codes WHERE model_id = ?', [$id])->fetchAll(\PDO::FETCH_ASSOC), 'barcode');
            $this->run('DELETE FROM door_model_codes WHERE model_id = ?', [$id]);
            $this->run('DELETE FROM door_models WHERE id = ?', [$id]);
            (new AuditService())->log($uid, 'door_model.delete', 'door_model', $id, ['model' => $old['name'], 'barcodes' => $codes], null, null, $r->ip);
        });
        return Response::ok([]);
    }

    private static function name($v): string
    {
        $v = is_string($v) ? trim($v) : '';
        if ($v === '' || mb_strlen($v) > 190) {
            throw new ApiException('VALIDATION_ERROR', 'Укажите название модели (до 190 знаков)', 422);
        }
        return $v;
    }

    private static function code($v): string
    {
        $v = is_string($v) ? trim($v) : '';
        if (!preg_match('/^[A-Za-z0-9._\-]{4,64}$/', $v)) {
            throw new ApiException('VALIDATION_ERROR', 'Некорректный штрихкод', 422);
        }
        return $v;
    }

    private function run(string $sql, array $args = []): \PDOStatement
    {
        $s = Database::pdo()->prepare($sql);
        $s->execute($args);
        return $s;
    }

    private function row(string $sql, array $args): ?array
    {
        return $this->run($sql, $args)->fetch(\PDO::FETCH_ASSOC) ?: null;
    }
}
