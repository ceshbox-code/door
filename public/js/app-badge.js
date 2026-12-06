'use strict';
/* Число на иконке установленного приложения (Badging API, ТЗ: уведомления директору).
   Показывает на иконке число непрочитанных уведомлений (notifications.js). Если уведомления на сервере ещё не включены
   (миграция 022 не применена), показывает прежнюю сумму: работы на приёмке (review-badge.js) плюс цены на утверждении
   (stock.js). Число передаётся через navigator.setAppBadge. Пока значение не меняется, ничего не вызывает; при нуле или выходе из системы
   значок снимается. Когда окно приложения свёрнуто (вкладка скрыта), сами счётчики опрос приостанавливают, поэтому
   здесь раз в минуту обновляются те источники, которые уже подтвердили доступ (запросы с X-Door-Poll не продлевают сессию).
   Ограничения платформ: число на иконке показывают установленное приложение (PWA) в Chrome/Edge/Яндекс на компьютере и
   Safari на iOS 16.4+ (нужно разрешить уведомления); на Android обычно виден только значок-точка. Когда приложение
   закрыто полностью, число не обновляется до следующего запуска: для этого нужны push-уведомления с сервера.
   Публичный API: window.DoorAppBadge. Чистые функции _total / _format проверяются тестом. */
(function (global) {
  var doc = global.document, nav = global.navigator;
  if (!doc || global.DoorAppBadge) { return; }

  var URLS = { review: '/api/v1/work-records/pending-count', prices: '/api/v1/prices/pending-count', notifications: '/api/v1/notifications/unread-count' };
  var HIDDEN_MS = 60000;
  var sources = { review: { count: 0, active: false }, prices: { count: 0, active: false }, notifications: { count: 0, active: false } };
  var shown = null;
  var timer = null;
  var busy = false;

  /* ---------- чистые функции ---------- */

  function clamp(v) {
    var n = Math.floor(Number(v));
    return isFinite(n) && n > 0 ? n : 0;
  }

  /** Число на иконке: непрочитанные уведомления, если источник активен; иначе сумма остальных подтверждённых источников. */
  function total(src) {
    if (src.notifications && src.notifications.active) { return clamp(src.notifications.count); }
    var sum = 0;
    for (var k in src) {
      if (k !== 'notifications' && Object.prototype.hasOwnProperty.call(src, k) && src[k] && src[k].active) { sum += clamp(src[k].count); }
    }
    return sum;
  }

  function format(n) { return n > 99 ? '99+' : String(n); }       // для подписи; на иконку передаётся само число

  /* ---------- значок ---------- */

  function supported() { return !!nav && typeof nav.setAppBadge === 'function'; }

  function apply() {
    var n = total(sources);
    updateTitle(n);
    if (!supported() || n === shown) { return; }
    shown = n;
    try {
      var p = n > 0 ? nav.setAppBadge(n) : (typeof nav.clearAppBadge === 'function' ? nav.clearAppBadge() : nav.setAppBadge(0));
      if (p && typeof p.catch === 'function') { p.catch(function () { /* нет разрешения или не установлено как приложение */ }); }
    } catch (e) { /* ignore */ }
  }

  /** Число в заголовке вкладки — для браузера без Badging API (например, «(3) Дверь»). */
  var baseTitle = null;
  function updateTitle(n) {
    if (baseTitle === null) { baseTitle = String(doc.title || '').replace(/^\(\d+\+?\)\s*/, ''); }
    var want = n > 0 ? '(' + format(n) + ') ' + baseTitle : baseTitle;
    if (doc.title !== want) { doc.title = want; }
  }

  /* ---------- источники ---------- */

  global.addEventListener('door-badge-count', function (e) {
    var d = e && e.detail;
    if (!d || !sources[d.key]) { return; }
    sources[d.key].count = Number(d.count) || 0;
    sources[d.key].active = !!d.active;
    apply();
    schedule();
  });

  function anyActive() { return sources.review.active || sources.prices.active || sources.notifications.active; }

  function pollSource(key) {
    return global.fetch(URLS[key], { method: 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json', 'X-Door-Poll': '1' } })
      .then(function (res) {
        if (res.status === 401 || res.status === 403) { sources[key].count = 0; sources[key].active = false; return null; }
        if (!res.ok) { return null; }
        return res.json();
      })
      .then(function (json) {
        if (json && json.success && json.data && typeof json.data.count === 'number') { sources[key].count = json.data.count; }
      })
      .catch(function () { /* нет связи: остаётся последнее число */ });
  }

  /** Опрос в фоне: только когда окно скрыто (видимое окно обновляют review-badge.js и stock.js). */
  function pollHidden() {
    if (busy || !anyActive() || doc.visibilityState !== 'hidden' || (nav && nav.onLine === false)) { return Promise.resolve(); }
    busy = true;
    var jobs = [];
    Object.keys(sources).forEach(function (k) { if (sources[k].active) { jobs.push(pollSource(k)); } });
    return Promise.all(jobs).then(function () { busy = false; apply(); }, function () { busy = false; });
  }

  function schedule() {
    if (timer || !anyActive()) { return; }
    timer = global.setInterval(function () {
      if (!anyActive()) { global.clearInterval(timer); timer = null; return; }
      pollHidden();
    }, HIDDEN_MS);
  }

  global.DoorAppBadge = { refresh: apply, _total: total, _format: format, _pollHidden: pollHidden };
})(typeof window !== 'undefined' ? window : this);
