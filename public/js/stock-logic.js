'use strict';
/* Чистая логика склада, цен и продаж (ТЗ 2.2, раздел 23) — без DOM, проверяется tests/js/stock.test.js.
   Деньги — только строки (DECIMAL), без перевода в число с плавающей точкой. Права проверяет сервер; здесь они лишь
   определяют, какие кнопки показать. */
(function (root) {
  const GRADES = { commercial: 'Товарная', restored: 'Восстановленная', substandard: 'Некондиционная' };
  const LOCATIONS = { production: 'Производство', main_warehouse: 'Главный склад', small_warehouse: 'Малый склад', sold: 'Продана' };
  const SOURCES = { work_accept: 'Приёмка работы', manual_correction: 'Ручная корректировка', sale: 'Продажа', sale_void: 'Отмена продажи' };
  const PAY_METHODS = ['Наличные', 'Банковская карта', 'Перевод', 'Другое'];
  const STATE_CLASS = { none: '', pending: 'wait', approved: 'ok', rejected: 'bad' };

  const gradeName = g => GRADES[g] || (g ? String(g) : 'Без оценки');
  const locationName = l => LOCATIONS[l] || String(l || '');
  const sourceName = s => SOURCES[s] || String(s || '');

  /** Цена из поля ввода -> строка 'NNNN.NN' или null. Запятая допустима, до 7 цифр целой части и 2 знаков, строго больше нуля. */
  function parsePrice(v) {
    const s = String(v === null || v === undefined ? '' : v).replace(/[\s\u00a0]/g, '').replace(',', '.');
    const m = /^(\d{1,7})(?:\.(\d{1,2}))?$/.exec(s);
    if (!m) return null;
    const out = m[1].replace(/^0+(?=\d)/, '') + '.' + ((m[2] || '') + '00').slice(0, 2);
    return /[1-9]/.test(out) ? out : null;
  }

  /** Тело запроса продажи. Цены в нём нет и быть не может: цену берёт сервер из утверждённой (ТЗ 23.7). */
  function saleBody(doorId, f) {
    const b = { door_id: doorId, payment_method: String(f.payment_method || '').trim() };
    const buyer = String(f.buyer || '').trim();
    const comment = String(f.comment || '').trim();
    if (buyer) b.buyer = buyer;
    if (comment) b.comment = comment;
    return b;
  }

  /** Повтор после ответа сервера (любой HTTP-статус) — новый запрос, нужен новый ключ; после обрыва связи ключ сохраняется,
      чтобы повторная отправка не создала вторую продажу. */
  const shouldRotateKey = err => !!(err && typeof err.status === 'number' && err.status > 0);

  const hasPerm = (perms, p) => Array.isArray(perms) && perms.includes(p);
  const canPropose = (d, perms) => hasPerm(perms, 'prices.propose') && d.location === 'small_warehouse' && d.pending_price_id === null;
  const canSell = (d, perms) => hasPerm(perms, 'sales.create') && d.location === 'small_warehouse' && !!d.can_sell;
  const canDecide = (d, perms) => hasPerm(perms, 'prices.approve') && d.pending_price_id !== null && d.location === 'small_warehouse';
  const canChangeGrade = (d, perms) => hasPerm(perms, 'doors.grade') && d.location !== 'sold';

  /** counts: [{location, grade, count}] -> {location: {total, grades: {grade|'none': n}}} */
  function groupCounts(counts) {
    const out = {};
    for (const c of counts || []) {
      const o = out[c.location] || (out[c.location] = { total: 0, grades: {} });
      o.total += c.count;
      const k = c.grade || 'none';
      o.grades[k] = (o.grades[k] || 0) + c.count;
    }
    return out;
  }

  /** Число в значке меню: пусто при 0, «99+» для больших. */
  function badgeText(n) {
    if (typeof n !== 'number' || !isFinite(n) || n <= 0) return '';
    n = Math.floor(n);
    return n > 99 ? '99+' : String(n);
  }

  const api = { GRADES, LOCATIONS, SOURCES, PAY_METHODS, STATE_CLASS, gradeName, locationName, sourceName, parsePrice, saleBody, shouldRotateKey,
    canPropose, canSell, canDecide, canChangeGrade, groupCounts, badgeText };
  if (typeof module !== 'undefined' && module.exports) module.exports = api; else root.StockLogic = api;
})(typeof window !== 'undefined' ? window : globalThis);
