'use strict';
/* Запуск: node tests/js/stock.test.js (без зависимостей). Проверяет чистую логику склада/продаж и профили ролей.
   Файлы берутся из каталога public (PUBLIC_DIR или ../../public). */
const assert = require('assert'), path = require('path');
const dir = path.resolve(process.env.PUBLIC_DIR || path.join(__dirname, '../../public'), 'js');
const S = require(path.join(dir, 'stock-logic.js'));
const R = require(path.join(dir, 'roles.js'));
let n = 0;
const t = (name, fn) => { fn(); n++; console.log('  ok  ' + name); };

t('parsePrice: нормализация и отказ для нуля, мусора и слишком больших значений', () => {
  assert.strictEqual(S.parsePrice('4500'), '4500.00');
  assert.strictEqual(S.parsePrice(' 4 500,5 '), '4500.50');
  assert.strictEqual(S.parsePrice('4\u00a0500.25'), '4500.25');
  assert.strictEqual(S.parsePrice('007.1'), '7.10');
  for (const bad of ['0', '0.00', '', null, undefined, 'abc', '-5', '12.345', '12345678', '1e3', '1,2,3']) assert.strictEqual(S.parsePrice(bad), null, String(bad));
});
t('saleBody: цены в запросе нет, пустые необязательные поля не отправляются', () => {
  const b = S.saleBody(5, { payment_method: ' Наличные ', buyer: '  ', comment: '' });
  assert.deepStrictEqual(b, { door_id: 5, payment_method: 'Наличные' });
  assert.deepStrictEqual(S.saleBody(5, { payment_method: 'Карта', buyer: 'Иванов', comment: 'x', price: '1' }), { door_id: 5, payment_method: 'Карта', buyer: 'Иванов', comment: 'x' });
});
t('shouldRotateKey: после обрыва связи ключ сохраняется, после ответа сервера меняется', () => {
  assert.strictEqual(S.shouldRotateKey({ code: 'NETWORK', status: 0 }), false);
  assert.strictEqual(S.shouldRotateKey({ status: 409 }), true);
  assert.strictEqual(S.shouldRotateKey({ status: 422 }), true);
  assert.strictEqual(S.shouldRotateKey(null), false);
});
t('права на кнопки: менеджер, директор, администратор', () => {
  const door = { location: 'small_warehouse', pending_price_id: null, can_sell: true };
  const mgr = ['stock.view', 'prices.propose', 'sales.create', 'sales.void'];
  const dir = ['stock.view', 'prices.approve', 'doors.grade', 'sales.view_all'];
  const own = ['stock.view', 'sales.view_all'];
  assert.ok(S.canSell(door, mgr) && S.canPropose(door, mgr));
  assert.ok(!S.canSell(door, dir) && !S.canPropose(door, dir) && !S.canSell(door, own) && !S.canPropose(door, own));
  assert.ok(!S.canSell({ ...door, can_sell: false }, mgr));
  assert.ok(!S.canSell({ ...door, location: 'sold' }, mgr));
  assert.ok(!S.canPropose({ ...door, pending_price_id: 4 }, mgr), 'вторая цена на утверждении не предлагается');
  assert.ok(S.canDecide({ ...door, pending_price_id: 4 }, dir) && !S.canDecide(door, dir) && !S.canDecide({ ...door, pending_price_id: 4 }, mgr));
  assert.ok(S.canChangeGrade(door, dir) && !S.canChangeGrade({ ...door, location: 'sold' }, dir) && !S.canChangeGrade(door, mgr) && !S.canChangeGrade(door, own));
});
t('groupCounts и badgeText', () => {
  const g = S.groupCounts([{ location: 'small_warehouse', grade: 'restored', count: 2 }, { location: 'small_warehouse', grade: null, count: 1 }, { location: 'sold', grade: 'restored', count: 5 }]);
  assert.deepStrictEqual(g.small_warehouse, { total: 3, grades: { restored: 2, none: 1 } });
  assert.strictEqual(g.sold.total, 5);
  assert.deepStrictEqual([S.badgeText(0), S.badgeText(7), S.badgeText(100), S.badgeText(null), S.badgeText(NaN)], ['', '7', '99+', '', '']);
});
t('названия качества, складов и источников перемещений', () => {
  assert.strictEqual(S.gradeName('restored'), 'Восстановленная');
  assert.strictEqual(S.gradeName(null), 'Без оценки');
  assert.strictEqual(S.locationName('small_warehouse'), 'Малый склад');
  assert.strictEqual(S.sourceName('sale_void'), 'Отмена продажи');
});

const P = {
  manager: ['stock.view', 'prices.propose', 'sales.create', 'sales.void'],
  director: ['work.view_all', 'work.review', 'doors.view', 'doors.lookup', 'finance.view_all', 'stats.view', 'reports.export', 'rates.view', 'rates.manage', 'work_types.view_all', 'work_types.manage', 'stock.view', 'prices.approve', 'sales.view_all', 'doors.grade'],
  owner: ['stock.view', 'sales.view_all', 'work.view_all', 'finance.view_all', 'reports.export', 'work_types.view_all', 'rates.view', 'audit.view', 'users.manage', 'doors.view', 'doors.lookup', 'stats.view'],
  master: ['work.register', 'work.view_own', 'doors.lookup', 'finance.view_own'],
};
const menu = role => R.menuFor(role, P[role]).flatMap(g => g.items.map(i => i.path));
t('профили ролей: менеджер видит только главную, склад, продажи и настройки', () => {
  assert.deepStrictEqual(menu('manager'), ['home', 'stock', 'sales', 'settings']);
  for (const path of ['doors', 'works', 'finance', 'reports', 'rates', 'work-types', 'audit', 'users', 'review', 'prices', 'register', 'executors']) assert.ok(!R.canOpen('manager', P.manager, path), path);
  assert.strictEqual(R.titleFor('manager', 'stock'), 'Малый склад');
  assert.strictEqual(R.titleFor('manager', 'sales'), 'Мои продажи');
  assert.deepStrictEqual(R.bottomNav('manager', P.manager).map(i => i.path), ['home', 'stock', 'sales', 'settings']);
});
t('профили ролей: директор утверждает цены, администратор только смотрит, мастер склада не видит', () => {
  assert.ok(menu('director').includes('prices') && menu('director').includes('stock') && menu('director').includes('sales'));
  assert.deepStrictEqual(menu('owner').filter(p => ['stock', 'sales', 'prices'].includes(p)), ['stock', 'sales']);
  assert.ok(!R.canOpen('owner', P.owner, 'prices'));
  for (const path of ['stock', 'sales', 'prices']) assert.ok(!R.canOpen('master', P.master, path), path);
  assert.strictEqual(R.titleFor('director', 'sales'), 'Продажи');
  assert.strictEqual(R.fallback('manager', P.manager, 'finance'), 'home');
});
t('права из сессии важнее профиля: без sales.* экран продаж закрыт', () => {
  assert.ok(!R.canOpen('manager', ['stock.view'], 'sales'));
  assert.ok(!R.canOpen('director', ['stock.view', 'sales.view_all'], 'prices'));
});
t('настройки доступны всем ролям; без права просмотра — нет, неизвестной роли — нет', () => {
  for (const role of ['master', 'director', 'owner', 'manager']) {
    assert.ok(R.canOpen(role, P[role], 'settings'), role);
    assert.ok(menu(role).includes('settings'), role + ': пункт меню');
    assert.strictEqual(R.titleFor(role, 'settings'), 'Настройки');
  }
  assert.deepStrictEqual(R.bottomNav('master', P.master).map(i => i.path).slice(-1), ['settings'], 'у мастера «Настройки» — последняя кнопка нижней панели');
  assert.strictEqual(R.fallback('master', P.master, 'settings'), 'settings');
});
console.log('\n' + n + ' проверок пройдено');
