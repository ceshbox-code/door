'use strict';
/* Роль «менеджер» (ТЗ 2.2, 23.5): запуск — node tests/js/roles-manager.test.js */
const assert = require('assert');
const Roles = require('../../public/js/roles.js');

const mgr = ['stock.view', 'prices.propose', 'sales.create', 'sales.void'];
const master = ['work.register', 'work.view_own', 'work_types.view', 'doors.lookup', 'finance.view_own'];

// Профиль менеджера
assert.strictEqual(Roles.profile('manager').label, 'Менеджер');
assert.deepStrictEqual(Roles.menuFor('manager', mgr).map(g => g.items.map(i => i.path)), [['home']]);
assert.deepStrictEqual(Roles.bottomNav('manager', mgr), []);

// Все прочие экраны менеджеру недоступны, даже если права подставлены вручную (двери, работы, финансы, отчёты, пользователи…)
const everything = ['work.register', 'work.view_own', 'work.view_all', 'work.review', 'doors.view', 'doors.lookup', 'stats.view',
  'finance.view_all', 'finance.view_own', 'reports.export', 'work_types.manage', 'work_types.view_all', 'rates.view', 'rates.manage', 'audit.view', 'users.manage'];
for (const path of Object.keys(Roles.ROUTES)) {
  if (path === 'home') continue;
  assert.strictEqual(Roles.canOpen('manager', mgr, path), false, 'manager/' + path);
  assert.strictEqual(Roles.canOpen('manager', everything, path), false, 'manager(all perms)/' + path);
}
assert.strictEqual(Roles.fallback('manager', mgr, 'finance'), 'home');

// Прочие роли не изменились
assert.deepStrictEqual(Roles.menuFor('master', master).map(g => g.items.map(i => i.path)), [['home', 'register', 'works', 'finance']]);
assert.deepStrictEqual(Roles.PROFILES.director.groups[0].items, ['home', 'review', 'works', 'finance', 'reports', 'rates', 'work-types']);
assert.deepStrictEqual(Roles.PROFILES.owner.groups[0].items, ['home', 'works', 'finance', 'reports', 'work-types', 'rates', 'audit', 'users']);

console.log('roles-manager: ok');
