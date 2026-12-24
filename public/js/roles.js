'use strict';
/* Профили интерфейса по ролям (ТЗ раздел 9, 13.1). Модуль без DOM — проверяется автотестом tests/js/roles.test.js.
   ВАЖНО: это только отображение. Права проверяет сервер (Guard) при каждом запросе; здесь два фильтра:
   1) пункт должен входить в профиль роли; 2) у пользователя должно быть соответствующее право из сессии. */
(function (root) {
  // path -> экран и необходимые права (достаточно любого из списка; пусто = доступно всем вошедшим)
  const ROUTES = {
    home:        { view: 'home',      need: [], title: 'Главная' },
    register:    { view: 'register',  need: ['work.register'], title: 'Регистрация работы' },
    doors:       { view: 'doors',     need: ['doors.view', 'doors.lookup'], title: 'Двери' },
    executors:   { view: 'executors', need: ['stats.view'], title: 'Исполнители' },
    review:      { view: 'review',    need: ['work.review', 'work.review_assigned'], title: 'Приёмка работ' },
    works:       { view: 'works',     need: ['work.view_all', 'work.view_own'], title: 'Выполненные работы' },
    finance:     { view: 'finance',   need: ['finance.view_all', 'finance.view_own'], title: 'Начисления и выплаты',
                   // чужие финансы (#/finance/user/ID) — только при финансовом просмотре всех
                   guard: (perms, param) => perms.includes('finance.view_all') || !param || ['runs', 'payments', 'adjustments'].includes(param) },
    reports:     { view: 'reports',   need: ['reports.export'], title: 'Отчёты' },
    'work-types': { view: 'workTypes', need: ['work_types.manage', 'work_types.view_all'], title: 'Виды работ' },
    rates:       { view: 'rates',     need: ['rates.view', 'rates.manage'], title: 'Расценки' },
    audit:       { view: 'audit',     need: ['audit.view'], title: 'Журнал действий' },
    users:       { view: 'users',     need: ['users.manage'], title: 'Пользователи' },
    modules:     { view: 'modules',   need: ['modules.manage'], title: 'Модули' },
    settings:    { view: 'settings', need: [], title: 'Настройки' },             // для всех вошедших: вход, уведомления, приложение
  };

  /* groups — то, что показано в меню (в заданном порядке); reachable — экраны, доступные по ссылкам из других экранов
     (например, номер двери в карточке работы), но не вынесенные в меню. Права при этом проверяются так же. */
  const PROFILES = {
    master: {
      label: 'Мастер', theme: 'master',
      groups: [{ title: '', items: ['home', 'register', 'works', 'finance', 'settings'] }],
      reachable: ['doors'],
      titles: {},
      bottomNav: { home: 'Главная', register: 'Работа', works: 'Работы', finance: 'Начисления', settings: 'Настройки' },
    },
    director: {
      label: 'Директор', theme: 'director',
      groups: [{ title: '', items: ['home', 'review', 'works', 'finance', 'reports', 'rates', 'work-types', 'settings'] }],
      reachable: ['doors', 'executors'],
      titles: {}, bottomNav: null,
    },
    owner: {
      label: 'Администратор', theme: 'owner',
      groups: [{ title: '', items: ['home', 'works', 'finance', 'reports', 'work-types', 'rates', 'audit', 'users', 'modules', 'settings'] }],
      reachable: ['doors', 'executors'],
      titles: {}, bottomNav: null,
    },
    // Менеджер (ТЗ 2.2, 23.5; 2.3): склад, продажи и приёмка назначенных дверей. Экраны «Малый склад» и «Мои продажи» добавляются на этапе 4;
    // их добавляет модуль склада. Карточки дверей, общий список работ и финансы менеджеру недоступны.
    manager: {
      label: 'Менеджер', theme: 'manager',
      groups: [{ title: '', items: ['home', 'review', 'settings'] }],
      reachable: [],
      titles: {},
      bottomNav: { home: 'Главная', review: 'Приёмка', settings: 'Настройки' },
    },
  };

  const profile = role => PROFILES[role] || { label: String(role || ''), theme: 'none', groups: [{ title: '', items: ['home'] }], reachable: [], titles: {}, bottomNav: null };
  const listed = (role, path) => path === 'home' || profile(role).groups.some(g => g.items.includes(path)) || (profile(role).reachable || []).includes(path);

  /** Можно ли показать экран: он есть в профиле роли, право у пользователя есть, подмаршрут разрешён. */
  function canOpen(role, perms, path, param) {
    const r = ROUTES[path];
    if (!r || !listed(role, path)) return false;
    if (r.need.length && !r.need.some(p => perms.includes(p))) return false;
    return !r.guard || !!r.guard(perms, param || '');
  }
  const titleFor = (role, path) => (profile(role).titles[path]) || (ROUTES[path] && ROUTES[path].title) || '';

  /** Группы меню роли: только доступные пункты, пустые группы убираются. */
  function menuFor(role, perms) {
    return profile(role).groups
      .map(g => ({ title: g.title, items: g.items.filter(p => canOpen(role, perms, p)).map(p => ({ path: p, title: titleFor(role, p) })) }))
      .filter(g => g.items.length);
  }
  /** Нижняя панель (смартфон) — только если профиль её предусматривает. */
  function bottomNav(role, perms) {
    const bn = profile(role).bottomNav;
    if (!bn) return [];
    return Object.keys(bn).filter(p => canOpen(role, perms, p)).map(p => ({ path: p, title: bn[p] }));
  }
  /** Куда перенаправить при запрещённом адресе: тот же раздел без подпути, если он разрешён, иначе главная. */
  function fallback(role, perms, path) { return canOpen(role, perms, path, '') ? path : 'home'; }

  /* ---- Модули (папки modules/ и modules-ext/ на сервере) ----
     Включённый модуль добавляет свои экраны и пункты меню. Права по-прежнему проверяет сервер; здесь модуль может
     только ДОБАВИТЬ новые адреса: экран ядра заменить нельзя. Отключённый модуль в меню и маршрутах не появляется. */
  const PATH_RE = /^[a-z][a-z0-9-]{1,40}$/;
  const VIEW_RE = /^[A-Za-z][A-Za-z0-9_]{0,40}$/;
  const moduleOf = {};      // path -> имя модуля, добавившего экран

  /** @param m {name, routes:[{path,view,need,title}], menu:[{role,path,after}]} — описание из /modules/active */
  function extend(m) {
    if (!m || typeof m.name !== 'string') return [];
    const added = [];
    (Array.isArray(m.routes) ? m.routes : []).forEach(r => {
      if (!r || !PATH_RE.test(r.path || '') || !VIEW_RE.test(r.view || '')) return;
      if (ROUTES[r.path] && moduleOf[r.path] !== m.name) return;          // экраны ядра и других модулей не перекрываем
      ROUTES[r.path] = { view: r.view, need: Array.isArray(r.need) ? r.need.filter(x => typeof x === 'string') : [], title: String(r.title || r.path) };
      moduleOf[r.path] = m.name;
      added.push(r.path);
      // reachable: роли, которым экран открывается по ссылке (не из меню), например колокольчик «Уведомления»
      (Array.isArray(r.reachable) ? r.reachable : []).forEach(role => {
        const pr = PROFILES[role];
        if (pr && !pr.reachable.includes(r.path)) pr.reachable.push(r.path);
      });
    });
    (Array.isArray(m.menu) ? m.menu : []).forEach(it => {
      if (!it || !PROFILES[it.role] || moduleOf[it.path] !== m.name) return;
      const group = PROFILES[it.role].groups[0];
      if (!group || group.items.includes(it.path)) return;
      const i = it.after ? group.items.indexOf(it.after) : -1;
      if (i >= 0) group.items.splice(i + 1, 0, it.path);
      else { const j = group.items.indexOf('settings'); if (j >= 0) group.items.splice(j, 0, it.path); else group.items.push(it.path); }
    });
    // titles: другое название пункта для роли (у менеджера «Склад» называется «Малый склад»)
    (Array.isArray(m.titles) ? m.titles : []).forEach(t => {
      if (t && PROFILES[t.role] && moduleOf[t.path] === m.name && typeof t.title === 'string') PROFILES[t.role].titles[t.path] = t.title;
    });
    // bottom_nav: пункт нижней панели смартфона (только у ролей, у которых она есть)
    (Array.isArray(m.bottom_nav) ? m.bottom_nav : []).forEach(b => {
      const pr = b && PROFILES[b.role];
      if (!pr || !pr.bottomNav || moduleOf[b.path] !== m.name || typeof b.label !== 'string' || pr.bottomNav[b.path] !== undefined) return;
      const out = {}; let placed = false;
      Object.keys(pr.bottomNav).forEach(k => {
        if (!placed && !b.after && k === 'settings') { out[b.path] = b.label; placed = true; }
        out[k] = pr.bottomNav[k];
        if (!placed && b.after && k === b.after) { out[b.path] = b.label; placed = true; }
      });
      if (!placed) out[b.path] = b.label;
      pr.bottomNav = out;
    });
    return added;
  }
  /** Убирает экраны и пункты меню модуля (модуль не загрузился). */
  function remove(name) {
    Object.keys(moduleOf).filter(p => moduleOf[p] === name).forEach(p => {
      delete ROUTES[p]; delete moduleOf[p];
      Object.keys(PROFILES).forEach(role => PROFILES[role].groups.forEach(g => { g.items = g.items.filter(x => x !== p); }));
      Object.keys(PROFILES).forEach(role => {
        PROFILES[role].reachable = PROFILES[role].reachable.filter(x => x !== p);
        delete PROFILES[role].titles[p];
        if (PROFILES[role].bottomNav) delete PROFILES[role].bottomNav[p];
      });
    });
  }

  const api = { ROUTES, PROFILES, profile, canOpen, titleFor, menuFor, bottomNav, fallback, extend, remove };
  if (typeof module !== 'undefined' && module.exports) module.exports = api; else root.Roles = api;
})(typeof window !== 'undefined' ? window : globalThis);
