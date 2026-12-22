'use strict';
// Запуск: node --test tests/js/roles-modules.test.js
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');

const load = () => {
  delete require.cache[require.resolve(path.join(__dirname, '../../public/js/roles.js'))];
  return require(path.join(__dirname, '../../public/js/roles.js'));
};
const mod = (extra) => Object.assign({
  name: 'backups',
  routes: [{ path: 'backups', view: 'backups', need: ['backups.manage'], title: 'Резервные копии' }],
  menu: [{ role: 'owner', path: 'backups', after: 'audit' }],
}, extra || {});
const owner = ['modules.manage', 'backups.manage', 'audit.view', 'users.manage'];

test('без модуля раздела «Резервные копии» нет ни в маршрутах, ни в меню', () => {
  const R = load();
  assert.equal(R.canOpen('owner', owner, 'backups'), false);
  assert.ok(!R.menuFor('owner', owner).flatMap(g => g.items).some(i => i.path === 'backups'));
});

test('включённый модуль добавляет экран и пункт меню после указанного', () => {
  const R = load();
  assert.deepEqual(R.extend(mod()), ['backups']);
  assert.equal(R.canOpen('owner', owner, 'backups'), true);
  const items = R.menuFor('owner', owner).flatMap(g => g.items).map(i => i.path);
  assert.equal(items[items.indexOf('audit') + 1], 'backups');
});

test('право по-прежнему нужно: без backups.manage экран недоступен', () => {
  const R = load();
  R.extend(mod());
  assert.equal(R.canOpen('owner', ['modules.manage'], 'backups'), false);
});

test('пункт меню модуля не добавляется чужим ролям без записи в menu', () => {
  const R = load();
  R.extend(mod());
  assert.equal(R.canOpen('master', ['backups.manage'], 'backups'), false);
});

test('модуль не может заменить экран ядра', () => {
  const R = load();
  const before = JSON.stringify(R.ROUTES.finance);
  R.extend(mod({ name: 'evil', routes: [{ path: 'finance', view: 'evil', need: [], title: 'X' }], menu: [] }));
  assert.equal(JSON.stringify(R.ROUTES.finance), before);
});

test('недопустимые адреса и имена экранов отбрасываются', () => {
  const R = load();
  const added = R.extend(mod({ routes: [
    { path: '../x', view: 'a', need: [], title: 't' },
    { path: 'ok-path', view: 'bad view', need: [], title: 't' },
  ], menu: [] }));
  assert.deepEqual(added, []);
});

test('повторное extend не дублирует пункт меню', () => {
  const R = load();
  R.extend(mod()); R.extend(mod());
  assert.equal(R.PROFILES.owner.groups[0].items.filter(x => x === 'backups').length, 1);
});

test('remove убирает экран и пункт меню модуля', () => {
  const R = load();
  R.extend(mod());
  R.remove('backups');
  assert.equal(R.canOpen('owner', owner, 'backups'), false);
  assert.ok(!R.PROFILES.owner.groups[0].items.includes('backups'));
});

test('экран «Модули» доступен только при праве modules.manage', () => {
  const R = load();
  assert.equal(R.canOpen('owner', ['modules.manage'], 'modules'), true);
  assert.equal(R.canOpen('owner', [], 'modules'), false);
  assert.equal(R.canOpen('director', ['modules.manage'], 'modules'), false);   // нет в профиле директора
});

const notif = () => ({
  name: 'notifications',
  routes: [{ path: 'notifications', view: 'notifications', need: [], title: 'Уведомления', reachable: ['owner', 'master', 'director', 'manager'] }],
  menu: [],
});

test('без модуля «Уведомления» экран недоступен никому (колокольчик скрывается)', () => {
  const R = load();
  ['owner', 'master', 'director', 'manager'].forEach(role => assert.equal(R.canOpen(role, [], 'notifications'), false));
});

test('модуль «Уведомления» открывает экран всем ролям без особых прав', () => {
  const R = load();
  R.extend(notif());
  ['owner', 'master', 'director', 'manager'].forEach(role => assert.equal(R.canOpen(role, [], 'notifications'), true));
});

test('remove убирает доступ к экрану уведомлений у всех ролей', () => {
  const R = load();
  R.extend(notif());
  R.remove('notifications');
  ['owner', 'master', 'director', 'manager'].forEach(role => {
    assert.equal(R.canOpen(role, [], 'notifications'), false);
    assert.ok(!R.PROFILES[role].reachable.includes('notifications'));
  });
});

test('повторное extend не дублирует reachable', () => {
  const R = load();
  R.extend(notif()); R.extend(notif());
  assert.equal(R.PROFILES.master.reachable.filter(x => x === 'notifications').length, 1);
});

// ---- модуль «Склад и продажи» (меню, названия и нижняя панель по ролям) ----
const fs = require('node:fs');
const warehouse = () => JSON.parse(fs.readFileSync(path.join(__dirname, '../../modules/warehouse/module.json'), 'utf8'));
const wh = () => { const m = warehouse(); return Object.assign({ name: m.name }, m.ui); };
const mgrPerms = ['stock.view', 'prices.propose', 'sales.create'];
const items = (R, role, perms) => R.menuFor(role, perms).flatMap(g => g.items).map(i => i.path);

test('без модуля склада у менеджера только главная и настройки, у директора нет складских пунктов', () => {
  const R = load();
  assert.deepEqual(items(R, 'manager', mgrPerms), ['home', 'settings']);
  assert.deepEqual(R.bottomNav('manager', mgrPerms).map(x => x.path), ['home', 'settings']);
  assert.ok(!items(R, 'director', ['prices.approve', 'stock.view', 'sales.view_all']).some(p => ['stock', 'sales', 'prices'].includes(p)));
});

test('модуль склада возвращает прежний порядок меню менеджера, названия и нижнюю панель', () => {
  const R = load();
  R.extend(wh());
  assert.deepEqual(items(R, 'manager', mgrPerms), ['home', 'stock', 'sales', 'settings']);
  assert.deepEqual(R.menuFor('manager', mgrPerms)[0].items.map(i => i.title), ['Главная', 'Малый склад', 'Мои продажи', 'Настройки']);
  assert.deepEqual(R.bottomNav('manager', mgrPerms).map(x => x.path), ['home', 'stock', 'sales', 'settings']);
  assert.deepEqual(R.bottomNav('manager', mgrPerms).map(x => x.title), ['Главная', 'Склад', 'Продажи', 'Настройки']);
});

test('модуль склада возвращает прежний порядок меню директора и администратора', () => {
  const R = load();
  R.extend(wh());
  const dir = items(R, 'director', ['prices.approve', 'stock.view', 'sales.view_all', 'review.view']);
  assert.ok(dir.indexOf('prices') < dir.indexOf('works') || !dir.includes('review'));   // prices идёт после review, если review доступен
  assert.deepEqual(R.PROFILES.director.groups[0].items.slice(0, 6), ['home', 'review', 'prices', 'works', 'stock', 'sales']);
  assert.deepEqual(R.PROFILES.owner.groups[0].items.slice(0, 4), ['home', 'works', 'stock', 'sales']);
});

test('remove склада убирает пункты, названия и нижнюю панель', () => {
  const R = load();
  R.extend(wh());
  R.remove('warehouse');
  assert.deepEqual(items(R, 'manager', mgrPerms), ['home', 'settings']);
  assert.deepEqual(R.PROFILES.manager.titles, {});
  assert.deepEqual(Object.keys(R.PROFILES.manager.bottomNav), ['home', 'settings']);
  assert.equal(R.canOpen('director', ['stock.view'], 'stock'), false);
});

test('права на экраны склада по-прежнему требуются', () => {
  const R = load();
  R.extend(wh());
  assert.equal(R.canOpen('manager', [], 'stock'), false);
  assert.equal(R.canOpen('manager', ['stock.view'], 'stock'), true);
  assert.equal(R.canOpen('manager', ['stock.view'], 'prices'), false);   // у менеджера утверждения цен нет в профиле
});
