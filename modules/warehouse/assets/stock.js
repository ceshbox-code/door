'use strict';
/* Склад, цены и продажи (ТЗ 2.2, раздел 23): экраны «Малый склад / Склад», «Продажи / Мои продажи», «Утверждение цен».
   Загружается после views.js и добавляет экраны в Views. Права проверяет сервер при каждом запросе; здесь они лишь
   определяют, какие кнопки показать. Менеджеру сервер не отдаёт исполнителей, расценки и суммы начислений. */
(function (w) {
  const { h, clear, money, dt, errBox, alert, modal, pager, uuid, periodPicker } = UI;
  const L = w.StockLogic;
  const can = (ctx, p) => ctx.permissions.includes(p);
  const tag = (text, cls) => h('span', { class: 'tag ' + (cls || '') }, text);
  const gradeTag = g => tag(L.gradeName(g), g ? 'g-' + g : '');
  const box = (label, value, cls) => h('div', { class: 'stat ' + (cls || '') }, h('div', { class: 'v' }, value), h('div', { class: 'l' }, label));
  const refreshAll = () => { refreshBadge(); };

  function stateTag(d) {
    const extra = d.price_state === 'pending' && d.pending_price ? ': ' + money(d.pending_price) : '';
    return tag(d.price_state_name + extra, L.STATE_CLASS[d.price_state]);
  }
  function priceCell(d) {
    return [d.approved_price ? h('div', { class: 'money' }, money(d.approved_price)) : null,
      h('div', {}, stateTag(d)),
      d.reject_reason ? h('div', { class: 'rejnote' }, 'Причина: ' + d.reject_reason) : null];
  }
  const cancelBtn = close => h('button', { class: 'btn secondary', type: 'button', onclick: close }, 'Отмена');

  // ------------------------------------------------------------------ диалоги

  /** Менеджер предлагает цену; директор её утверждает (ТЗ 23.6). */
  function priceDialog(d, done) {
    modal(close => {
      const price = h('input', { type: 'text', inputmode: 'decimal', placeholder: 'Например, 4500', autocomplete: 'off' });
      const msg = h('div');
      const ok = h('button', { class: 'btn', type: 'button' }, 'Отправить директору');
      ok.addEventListener('click', async () => {
        clear(msg);
        const p = L.parsePrice(price.value);
        if (!p) { msg.appendChild(alert('err', 'Введите цену: число больше нуля, не более двух знаков после запятой')); return; }
        ok.disabled = true;
        try { await Api.post('/prices', { door_id: d.id, price: p }); close(); done(); refreshAll(); }
        catch (e) { clear(msg).appendChild(errBox(e)); ok.disabled = false; }
      });
      return [h('h1', {}, 'Цена для двери ' + d.number),
        h('p', { class: 'muted' }, d.approved_price
          ? 'Сейчас действует утверждённая цена ' + money(d.approved_price) + '. Новая цена начнёт действовать только после утверждения директором.'
          : 'Продать дверь можно только по цене, утверждённой директором. Скидок нет.'),
        h('label', {}, 'Цена, ₽'), price, msg,
        h('div', { class: 'row', style: 'margin-top:1rem' }, ok, cancelBtn(close))];
    });
  }

  /** Продажа: цену клиент не вводит, её берёт сервер из утверждённой. Ключ идемпотентности защищает от двойного нажатия и обрыва связи. */
  function saleDialog(d, done) {
    modal(close => {
      const wrap = h('div');
      let key = uuid(), busy = false;
      const method = h('select', { id: 'sm' }, L.PAY_METHODS.map(m => h('option', { value: m }, m)));
      const buyer = h('input', { type: 'text', id: 'sb', maxlength: '190', placeholder: 'Необязательно', autocomplete: 'off' });
      const comment = h('textarea', { maxlength: '1000', placeholder: 'Комментарий (необязательно)' });
      const msg = h('div');
      const ok = h('button', { class: 'btn big', type: 'button' }, 'Оформить продажу за ' + money(d.approved_price));
      ok.addEventListener('click', async () => {
        if (busy) return;
        busy = true; ok.disabled = true; clear(msg);
        try {
          const s = await Api.post('/sales', L.saleBody(d.id, { payment_method: method.value, buyer: buyer.value, comment: comment.value }), { 'Idempotency-Key': key });
          clear(wrap).append(alert('ok', 'Продажа оформлена. Дверь выведена с малого склада.'),
            h('dl', { class: 'kv' }, h('dt', {}, 'Дверь'), h('dd', {}, s.door_number), h('dt', {}, 'Цена'), h('dd', { class: 'money' }, money(s.sale_price)),
              h('dt', {}, 'Оплата'), h('dd', {}, s.payment_method), s.buyer ? [h('dt', {}, 'Покупатель'), h('dd', {}, s.buyer)] : null),
            h('div', { class: 'row', style: 'margin-top:1rem' }, h('button', { class: 'btn', type: 'button', onclick: () => { close(); done(); } }, 'Закрыть')));
          refreshAll();
        } catch (e) {
          if (L.shouldRotateKey(e)) key = uuid();       // сервер ответил ошибкой — следующая попытка новый запрос; после обрыва связи ключ тот же
          clear(msg).appendChild(e && e.code === 'NETWORK'
            ? alert('err', 'Нет связи: неизвестно, дошла ли продажа до сервера. Нажмите кнопку ещё раз — дубля не будет, или проверьте раздел «Мои продажи».')
            : errBox(e));
          busy = false; ok.disabled = false;
        }
      });
      wrap.append(h('h1', {}, 'Продажа двери ' + d.number),
        h('div', { class: 'card' }, h('div', { class: 'muted' }, 'Цена, утверждённая директором'), h('div', { class: 'money', style: 'font-size:1.5rem;font-weight:700' }, money(d.approved_price)),
          h('div', { class: 'muted' }, 'Изменить цену при продаже нельзя.')),
        h('label', { for: 'sm' }, 'Способ оплаты'), method, h('label', { for: 'sb' }, 'Покупатель'), buyer, h('label', {}, 'Комментарий'), comment,
        msg, h('div', { class: 'row', style: 'margin-top:1rem' }, ok, cancelBtn(close)));
      return [wrap];
    });
  }

  function voidSaleDialog(sale, done) {
    modal(close => {
      const reason = h('textarea', { placeholder: 'Причина отмены (обязательно)' });
      const msg = h('div');
      const ok = h('button', { class: 'btn danger', type: 'button' }, 'Отменить продажу');
      ok.addEventListener('click', async () => {
        if (reason.value.trim().length < 3) { clear(msg).appendChild(alert('err', 'Укажите причину')); return; }
        ok.disabled = true;
        try { await Api.post('/sales/' + sale.id + '/void', { reason: reason.value.trim() }); close(); done(); }
        catch (e) { clear(msg).appendChild(errBox(e)); ok.disabled = false; }
      });
      return [h('h1', {}, 'Отмена продажи двери ' + sale.door_number),
        h('p', { class: 'muted' }, 'Запись о продаже сохранится. Дверь вернётся на малый склад, цена останется утверждённой.'),
        reason, msg, h('div', { class: 'row', style: 'margin-top:1rem' }, ok, cancelBtn(close))];
    });
  }

  function rejectPriceDialog(p, done) {
    modal(close => {
      const reason = h('textarea', { placeholder: 'Причина (обязательно) — её увидит менеджер' });
      const msg = h('div');
      const ok = h('button', { class: 'btn danger', type: 'button' }, 'Отклонить цену');
      ok.addEventListener('click', async () => {
        if (reason.value.trim().length < 3) { clear(msg).appendChild(alert('err', 'Укажите причину')); return; }
        ok.disabled = true;
        try { await Api.post('/prices/' + p.id + '/reject', { reason: reason.value.trim() }); close(); done(); refreshAll(); }
        catch (e) { clear(msg).appendChild(errBox(e)); ok.disabled = false; }
      });
      return [h('h1', {}, 'Отклонить цену ' + money(p.price) + ' (дверь ' + (p.door_number || '') + ')'), reason, msg,
        h('div', { class: 'row', style: 'margin-top:1rem' }, ok, cancelBtn(close))];
    });
  }

  async function approvePrice(p, btn, msgBox, done) {
    btn.disabled = true;
    try { await Api.post('/prices/' + p.id + '/approve'); done(); refreshAll(); }
    catch (e) { btn.disabled = false; clear(msgBox).appendChild(errBox(e)); }
  }

  /** Ручная корректировка качества директором (ТЗ 23.4 п.8): причина обязательна, действие пишется в журнал. */
  function gradeDialog(d, done) {
    modal(close => {
      const sel = h('select', {}, Object.entries(L.GRADES).map(([v, l]) => h('option', { value: v, selected: v === d.grade }, l)));
      const reason = h('textarea', { placeholder: 'Причина изменения (обязательно)' });
      const msg = h('div');
      const ok = h('button', { class: 'btn', type: 'button' }, 'Изменить качество');
      ok.addEventListener('click', async () => {
        if (reason.value.trim().length < 3) { clear(msg).appendChild(alert('err', 'Укажите причину')); return; }
        ok.disabled = true;
        try { await Api.post('/doors/' + d.id + '/grade', { grade: sel.value, reason: reason.value.trim() }); close(); done(); refreshAll(); }
        catch (e) { clear(msg).appendChild(errBox(e)); ok.disabled = false; }
      });
      return [h('h1', {}, 'Качество двери ' + d.number),
        h('p', { class: 'muted' }, 'Текущее качество: ' + L.gradeName(d.grade) + '. Дверь переместится на склад по новому качеству: товарная — на главный, восстановленная и некондиционная — на малый. Если качество или склад изменятся, цены двери будут отменены, понадобится новая цена. Проданную дверь изменить нельзя.'),
        h('label', {}, 'Новое качество'), sel, h('label', {}, 'Причина'), reason, msg,
        h('div', { class: 'row', style: 'margin-top:1rem' }, ok, cancelBtn(close))];
    });
  }

  // ------------------------------------------------------------------ карточка двери склада

  function doorModal(ctx, id, onChanged) {
    modal(close => {
      const body = h('div', {}, h('p', { class: 'muted' }, 'Загрузка…'));
      const reload = () => { close(); onChanged && onChanged(); };
      (async () => {
        let d;
        try { d = await Api.get('/stock/doors/' + id); } catch (e) { clear(body).appendChild(errBox(e)); return; }
        const msg = h('div');
        const actions = h('div', { class: 'row', style: 'margin-top:1rem' });
        if (L.canSell(d, ctx.permissions)) actions.appendChild(h('button', { class: 'btn', type: 'button', onclick: () => saleDialog(d, reload) }, 'Продать'));
        if (L.canPropose(d, ctx.permissions)) actions.appendChild(h('button', { class: 'btn secondary', type: 'button', onclick: () => priceDialog(d, reload) }, d.approved_price ? 'Предложить новую цену' : 'Назначить цену'));
        if (L.canDecide(d, ctx.permissions)) {
          const pending = d.prices.find(p => p.status === 'pending');
          if (pending) {
            const okb = h('button', { class: 'btn', type: 'button' }, 'Утвердить цену ' + money(pending.price));
            okb.addEventListener('click', () => approvePrice(pending, okb, msg, reload));
            actions.append(okb, h('button', { class: 'btn danger', type: 'button', onclick: () => rejectPriceDialog({ ...pending, door_number: d.number }, reload) }, 'Отклонить'));
          }
        }
        if (L.canChangeGrade(d, ctx.permissions)) actions.appendChild(h('button', { class: 'btn secondary', type: 'button', onclick: () => gradeDialog(d, reload) }, 'Изменить качество'));
        actions.appendChild(h('button', { class: 'btn secondary', type: 'button', onclick: close }, 'Закрыть'));

        const showNames = ctx.role !== 'manager';
        const shots = d.photos.map(p => ({ src: p.url, fallback: p.original_url, alt: p.work_type_name }));
        clear(body).append(
          h('h1', {}, 'Дверь ' + d.number, ' ', gradeTag(d.grade)),
          h('dl', { class: 'kv' },
            h('dt', {}, 'Где находится'), h('dd', {}, L.locationName(d.location)),
            h('dt', {}, 'Качество'), h('dd', {}, L.gradeName(d.grade) + (d.grade_set_at ? ' · с ' + dt(d.grade_set_at) : '')),
            h('dt', {}, 'Цена'), h('dd', {}, d.approved_price ? h('span', { class: 'money' }, money(d.approved_price)) : '—', ' ', stateTag(d)),
            d.reject_reason ? [h('dt', {}, 'Отклонена'), h('dd', {}, d.reject_reason)] : null,
            d.sale ? [h('dt', {}, 'Продажа'), h('dd', {}, money(d.sale.sale_price) + ' · ' + d.sale.payment_method + (d.sale.buyer ? ' · ' + d.sale.buyer : '') + ' · ' + dt(d.sale.created_at) + (d.sale.sold_by_name ? ' · ' + d.sale.sold_by_name : ''))] : null),
          msg, actions,
          h('h2', {}, 'Фотографии'),
          shots.length ? h('div', { class: 'gallery' }, shots.map((s, i) => h('button', { type: 'button', class: 'photo-open', 'aria-label': 'Открыть фото ' + (i + 1) + ' из ' + shots.length, onclick: () => UI.photoViewer(shots, i) },
            h('img', { src: s.src, alt: s.alt || 'Фото', loading: 'lazy' })))) : h('p', { class: 'muted' }, 'Фотографий нет'),
          h('h2', {}, 'История цен'),
          d.prices.length ? h('table', { class: 'resp' }, h('thead', {}, h('tr', {}, ['Цена', 'Статус', 'Предложена', showNames ? 'Кто' : null, 'Решение'].filter(Boolean).map(t => h('th', {}, t)))),
            h('tbody', {}, d.prices.map(p => h('tr', {},
              h('td', { 'data-l': 'Цена', class: 'money' }, money(p.price)), h('td', { 'data-l': 'Статус' }, tag(p.status_name, p.status === 'approved' ? 'ok' : p.status === 'rejected' ? 'bad' : p.status === 'pending' ? 'wait' : 'void')),
              h('td', { 'data-l': 'Предложена' }, dt(p.proposed_at)),
              showNames ? h('td', { 'data-l': 'Кто' }, (p.proposed_by_name || '—') + (p.reviewed_by_name ? ' → ' + p.reviewed_by_name : '')) : null,
              h('td', { 'data-l': 'Решение' }, p.reviewed_at ? dt(p.reviewed_at) + (p.reject_reason ? ' · ' + p.reject_reason : '') : '—'))))) : h('p', { class: 'muted' }, 'Цены ещё не назначались.'),
          h('h2', {}, 'Перемещения'),
          d.movements.length ? h('ul', { class: 'plain' }, d.movements.map(m => h('li', {},
            dt(m.created_at) + ' · ' + L.sourceName(m.source) + ': ' + L.locationName(m.from_location) + (m.from_grade ? ' (' + L.gradeName(m.from_grade) + ')' : '')
            + ' → ' + L.locationName(m.to_location) + (m.to_grade ? ' (' + L.gradeName(m.to_grade) + ')' : '')
            + (m.created_by_name ? ' · ' + m.created_by_name : '') + (m.reason ? ' — ' + m.reason : '')))) : h('p', { class: 'muted' }, 'Перемещений нет.'));
      })();
      return [body];
    });
  }

  // ------------------------------------------------------------------ экран «Малый склад» / «Склад»

  async function stock(ctx, root) {
    const manager = ctx.role === 'manager';
    root.appendChild(h('h1', {}, manager ? 'Малый склад' : 'Склад'));
    const q = h('input', { type: 'search', placeholder: 'Номер двери', autocomplete: 'off', 'aria-label': 'Номер двери' });
    const grade = h('select', { 'aria-label': 'Качество' }, h('option', { value: '' }, 'Любое качество'), Object.entries(L.GRADES).map(([v, l]) => h('option', { value: v }, l)));
    const state = h('select', { 'aria-label': 'Состояние цены' }, h('option', { value: '' }, 'Любое состояние цены'),
      [['none', 'Нет цены'], ['pending', 'На утверждении'], ['approved', 'Утверждена'], ['rejected', 'Отклонена']].map(([v, l]) => h('option', { value: v }, l)));
    const loc = manager ? null : h('select', { 'aria-label': 'Склад' }, Object.entries(L.LOCATIONS).filter(([v]) => v !== 'production').map(([v, l]) => h('option', { value: v, selected: v === 'small_warehouse' }, l)));
    const counts = h('div'), out = h('div');
    let page = 1;
    const reset = () => { page = 1; load(); };
    [grade, state, loc].forEach(el => el && el.addEventListener('change', reset));
    q.addEventListener('keydown', e => { if (e.key === 'Enter') reset(); });
    root.append(h('div', { class: 'card' }, h('div', { class: 'row' }, q, grade, state, loc, h('button', { class: 'btn', type: 'button', onclick: reset }, 'Найти'))), counts, out);

    function drawCounts(list) {
      const g = L.groupCounts(list);
      clear(counts);
      const small = g.small_warehouse || { total: 0, grades: {} };
      const items = manager
        ? [box('На малом складе', String(small.total)), box('Восстановленных', String(small.grades.restored || 0)), box('Некондиционных', String(small.grades.substandard || 0))]
        : [box('Главный склад', String((g.main_warehouse || { total: 0 }).total)), box('Малый склад', String(small.total)), box('Продано', String((g.sold || { total: 0 }).total))];
      counts.appendChild(h('div', { class: 'grid' }, items));
    }

    function actionCell(d) {
      const stop = fn => ev => { ev.stopPropagation(); fn(); };
      const btns = [];
      if (L.canSell(d, ctx.permissions)) btns.push(h('button', { class: 'btn', type: 'button', onclick: stop(() => saleDialog(d, load)) }, 'Продать'));
      else if (L.canPropose(d, ctx.permissions)) btns.push(h('button', { class: 'btn secondary', type: 'button', onclick: stop(() => priceDialog(d, load)) }, d.approved_price ? 'Новая цена' : 'Назначить цену'));
      return btns;
    }

    async function load() {
      clear(out).appendChild(h('p', { class: 'muted' }, 'Загрузка…'));
      try {
        const d = await Api.get('/stock', { location: loc ? loc.value : '', grade: grade.value, price_state: state.value, q: q.value.trim(), page, per_page: 30 });
        drawCounts(d.counts);
        clear(out);
        if (!d.items.length) { out.appendChild(h('p', { class: 'muted' }, 'Дверей по этим условиям нет.')); return; }
        out.appendChild(h('table', { class: 'resp' },
          h('thead', {}, h('tr', {}, ['Номер', 'Качество', manager ? null : 'Склад', 'Цена', ''].filter(t => t !== null).map(t => h('th', {}, t)))),
          h('tbody', {}, d.items.map(r => h('tr', { class: 'click', onclick: () => doorModal(ctx, r.id, load) },
            h('td', { 'data-l': 'Номер' }, r.number, (window.DoorInfo || []).map(f => f(ctx, r.number))), h('td', { 'data-l': 'Качество' }, gradeTag(r.grade)),
            manager ? null : h('td', { 'data-l': 'Склад' }, L.locationName(r.location)),
            h('td', { 'data-l': 'Цена' }, priceCell(r)), h('td', { 'data-l': '' }, actionCell(r)))))));
        out.appendChild(pager(d.page, d.per_page, d.total, p => { page = p; load(); window.scrollTo(0, 0); }));
      } catch (e) { clear(out).appendChild(errBox(e)); }
    }
    load();
  }

  // ------------------------------------------------------------------ экран «Продажи» / «Мои продажи»

  function saleModal(ctx, s, onChanged) {
    modal(close => [
      h('h1', {}, 'Продажа двери ' + s.door_number, ' ', s.is_active ? tag('действует', 'ok') : tag('отменена', 'void')),
      h('dl', { class: 'kv' },
        h('dt', {}, 'Цена'), h('dd', { class: 'money' }, money(s.sale_price)),
        h('dt', {}, 'Качество'), h('dd', {}, L.gradeName(s.door_grade)),
        h('dt', {}, 'Оплата'), h('dd', {}, s.payment_method),
        h('dt', {}, 'Покупатель'), h('dd', {}, s.buyer || '—'),
        s.comment ? [h('dt', {}, 'Комментарий'), h('dd', {}, s.comment)] : null,
        h('dt', {}, 'Дата'), h('dd', {}, dt(s.created_at) + (s.sold_by_name ? ' · ' + s.sold_by_name : '')),
        !s.is_active ? [h('dt', {}, 'Отменена'), h('dd', {}, dt(s.voided_at) + (s.voided_by_name ? ' · ' + s.voided_by_name : '') + ' — ' + (s.void_reason || ''))] : null),
      h('div', { class: 'row', style: 'margin-top:1rem' },
        can(ctx, 'sales.void') && s.is_active ? h('button', { class: 'btn danger', type: 'button', onclick: () => voidSaleDialog(s, () => { close(); onChanged(); }) }, 'Отменить продажу') : null,
        ctx.role === 'manager' && s.is_active ? null      // проданная дверь менеджеру недоступна: сервер отвечает 404
          : h('button', { class: 'btn secondary', type: 'button', onclick: () => { close(); doorModal(ctx, s.door_id, onChanged); } }, 'Карточка двери'),
        h('button', { class: 'btn secondary', type: 'button', onclick: close }, 'Закрыть'))]);
  }

  async function sales(ctx, root) {
    const manager = ctx.role === 'manager';
    root.appendChild(h('h1', {}, manager ? 'Мои продажи' : 'Продажи'));
    const picker = periodPicker('this_month', () => reset());
    const status = h('select', { 'aria-label': 'Статус' }, [['all', 'Все продажи'], ['active', 'Действующие'], ['voided', 'Отменённые']].map(([v, l]) => h('option', { value: v }, l)));
    const grade = h('select', { 'aria-label': 'Качество' }, h('option', { value: '' }, 'Любое качество'), Object.entries(L.GRADES).map(([v, l]) => h('option', { value: v }, l)));
    const seller = manager ? null : h('select', { 'aria-label': 'Менеджер' }, h('option', { value: '' }, 'Все менеджеры'));
    if (seller) Api.get('/sales/managers').then(d => d.items.forEach(m => seller.appendChild(h('option', { value: m.id }, m.full_name)))).catch(() => { /* список необязателен */ });
    const q = h('input', { type: 'search', placeholder: 'Номер двери', autocomplete: 'off', 'aria-label': 'Номер двери' });
    const sum = h('div'), out = h('div');
    let page = 1;
    function reset() { page = 1; load(); }
    [status, grade, seller].forEach(el => el && el.addEventListener('change', reset));
    q.addEventListener('keydown', e => { if (e.key === 'Enter') reset(); });
    root.append(h('div', { class: 'card' }, h('label', {}, 'Период'), picker.el, h('div', { class: 'row' }, status, grade, seller, q)), sum, out);

    async function load() {
      let p = picker.get();
      if (p.date_from === '' || p.date_to === '') return;                       // произвольный период ещё не заполнен
      if (p.period) p = Views.presetToDates(p.period);                           // /sales принимает только date_from / date_to
      clear(out).appendChild(h('p', { class: 'muted' }, 'Загрузка…'));
      try {
        const d = await Api.get('/sales', { ...p, status: status.value, grade: grade.value, seller_id: seller ? seller.value : '', q: q.value.trim(), page, per_page: 30 });
        clear(sum).appendChild(h('div', { class: 'grid' }, box('Продано дверей', String(d.summary.count)), box('Выручка', money(d.summary.revenue))));
        clear(out);
        if (!d.items.length) { out.appendChild(h('p', { class: 'muted' }, 'Продаж за этот период нет.')); return; }
        out.appendChild(h('table', { class: 'resp' },
          h('thead', {}, h('tr', {}, ['Дата', 'Дверь', 'Качество', 'Цена', 'Покупатель', 'Оплата', manager ? null : 'Менеджер', 'Статус'].filter(t => t !== null).map(t => h('th', {}, t)))),
          h('tbody', {}, d.items.map(s => h('tr', { class: 'click', onclick: () => saleModal(ctx, s, load) },
            h('td', { 'data-l': 'Дата' }, dt(s.created_at)), h('td', { 'data-l': 'Дверь' }, s.door_number, (window.DoorInfo || []).map(f => f(ctx, s.door_number))), h('td', { 'data-l': 'Качество' }, gradeTag(s.door_grade)),
            h('td', { 'data-l': 'Цена', class: 'money right' }, money(s.sale_price)), h('td', { 'data-l': 'Покупатель' }, s.buyer || '—'), h('td', { 'data-l': 'Оплата' }, s.payment_method),
            manager ? null : h('td', { 'data-l': 'Менеджер' }, s.sold_by_name || '—'),
            h('td', { 'data-l': 'Статус' }, s.is_active ? tag('действует', 'ok') : tag('отменена', 'void')))))));
        out.appendChild(pager(d.page, d.per_page, d.total, n => { page = n; load(); window.scrollTo(0, 0); }));
      } catch (e) { clear(out).appendChild(errBox(e)); }
    }
    load();
  }

  // ------------------------------------------------------------------ экран «Утверждение цен» (директор)

  async function prices(ctx, root) {
    root.appendChild(h('h1', {}, 'Утверждение цен'));
    root.appendChild(h('p', { class: 'muted' }, 'Менеджер предлагает цену для двери малого склада. Продать дверь можно только по утверждённой вами цене.'));
    const status = h('select', { 'aria-label': 'Статус' }, [['pending', 'На утверждении'], ['', 'Все цены'], ['approved', 'Утверждённые'], ['rejected', 'Отклонённые']].map(([v, l]) => h('option', { value: v }, l)));
    const q = h('input', { type: 'search', placeholder: 'Номер двери', autocomplete: 'off', 'aria-label': 'Номер двери' });
    const msg = h('div'), out = h('div');
    let page = 1;
    const reset = () => { page = 1; load(); };
    status.addEventListener('change', reset);
    q.addEventListener('keydown', e => { if (e.key === 'Enter') reset(); });
    root.append(h('div', { class: 'card' }, h('div', { class: 'row' }, status, q, h('button', { class: 'btn', type: 'button', onclick: reset }, 'Найти'))), msg, out);

    async function load() {
      clear(out).appendChild(h('p', { class: 'muted' }, 'Загрузка…'));
      try {
        const d = await Api.get('/prices', { status: status.value, q: q.value.trim(), page, per_page: 30 });
        clear(out);
        if (!d.items.length) { out.appendChild(h('div', { class: 'alert ok' }, status.value === 'pending' ? 'Нет цен, ожидающих утверждения.' : 'Цен по этим условиям нет.')); return; }
        out.appendChild(h('table', { class: 'resp' },
          h('thead', {}, h('tr', {}, ['Дверь', 'Качество', 'Цена', 'Предложил', 'Статус', ''].map(t => h('th', {}, t)))),
          h('tbody', {}, d.items.map(p => {
            const act = [];
            if (p.status === 'pending') {
              const okb = h('button', { class: 'btn', type: 'button' }, 'Утвердить');
              okb.addEventListener('click', ev => { ev.stopPropagation(); approvePrice(p, okb, msg, load); });
              act.push(okb, h('button', { class: 'btn danger', type: 'button', onclick: ev => { ev.stopPropagation(); rejectPriceDialog(p, load); } }, 'Отклонить'));
            }
            return h('tr', { class: 'click', onclick: () => doorModal(ctx, p.door_id, load) },
              h('td', { 'data-l': 'Дверь' }, p.door_number), h('td', { 'data-l': 'Качество' }, gradeTag(p.door_grade)),
              h('td', { 'data-l': 'Цена', class: 'money right' }, money(p.price)),
              h('td', { 'data-l': 'Предложил' }, (p.proposed_by_name || '—') + ' · ' + dt(p.proposed_at)),
              h('td', { 'data-l': 'Статус' }, tag(p.status_name, p.status === 'approved' ? 'ok' : p.status === 'rejected' ? 'bad' : p.status === 'pending' ? 'wait' : 'void'),
                p.reject_reason ? h('div', { class: 'rejnote' }, 'Причина: ' + p.reject_reason) : null),
              h('td', { 'data-l': '' }, act));
          }))));
        out.appendChild(pager(d.page, d.per_page, d.total, n => { page = n; load(); window.scrollTo(0, 0); }));
      } catch (e) { clear(out).appendChild(errBox(e)); }
    }
    load();
  }


  // ------------------------------------------------------------------ блок «Склад и продажи» на главной директора (ТЗ 2.2, 23.12)

  /** Двери по складам и качеству, выручка и продажи за период. q — параметры периода из periodPicker. Ошибка не ломает главную. */
  async function warehouseBlock(q) {
    const wrap = h('div');
    try {
      const d = await Api.get('/stock/stats', q);
      const gradesText = g => Object.entries(g).filter(([, n]) => n > 0).map(([k, n]) => (k === 'none' ? 'Без оценки' : L.gradeName(k)) + ': ' + n).join(' · ') || '—';
      wrap.append(h('h2', {}, 'Склад и продажи'),
        h('div', { class: 'grid' },
          d.stock.filter(s => s.location !== 'production').map(s => h('div', { class: 'stat' },
            h('div', { class: 'v' }, String(s.total)), h('div', { class: 'l' }, s.name), h('div', { class: 'muted', style: 'font-size:.8rem' }, gradesText(s.grades)))),
          box('Продано дверей', String(d.sales.count)), box('Выручка', money(d.sales.revenue)),
          d.pending_prices > 0 ? h('a', { class: 'stat', href: '#/prices', style: 'text-decoration:none;color:inherit' }, h('div', { class: 'v' }, String(d.pending_prices)), h('div', { class: 'l' }, 'Цен на утверждении')) : null),
        d.sales.by_manager.length ? h('table', { class: 'resp' },
          h('thead', {}, h('tr', {}, ['Менеджер', 'Продано', 'Выручка'].map(t => h('th', {}, t)))),
          h('tbody', {}, d.sales.by_manager.map(m => h('tr', {}, h('td', { 'data-l': 'Менеджер' }, m.name), h('td', { 'data-l': 'Продано' }, String(m.count)), h('td', { 'data-l': 'Выручка', class: 'money right' }, money(m.revenue)))))) : null,
        d.sales.voided ? h('p', { class: 'muted' }, 'Отменённых продаж за период: ' + d.sales.voided + ' (в выручку не входят).') : null);
    } catch (e) { wrap.append(h('h2', {}, 'Склад и продажи'), errBox(e)); }
    return wrap;
  }

  // ------------------------------------------------------------------ значок «цены на утверждении» у пункта меню директора

  let badgeBusy = false, lastCount = 0, badgeTimer = null, stopped = false;
  /** Число для значка на иконке приложения (app-badge.js суммирует его с числом работ на приёмке). */
  const emitCount = (count, active) => { try { w.dispatchEvent(new CustomEvent('door-badge-count', { detail: { key: 'prices', count, active } })); } catch (e) { /* ignore */ } };
  const badgeLink = () => document.querySelector('a[data-p="prices"]');
  function paintBadge() {
    const a = badgeLink();
    if (!a) return;
    const text = L.badgeText(lastCount);
    let b = a.querySelector('.count-badge');
    if (!text) { if (b) b.remove(); return; }
    if (!b) { b = h('span', { class: 'count-badge' }); a.appendChild(b); }
    if (b.textContent !== text) { b.textContent = text; b.setAttribute('aria-label', 'Цен на утверждении: ' + lastCount); }   // без лишних перерисовок, чтобы не зациклить наблюдатель
  }
  async function refreshBadge() {
    if (badgeBusy || stopped || document.hidden || !badgeLink()) return;
    badgeBusy = true;
    try {
      const res = await fetch('/api/v1/prices/pending-count', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'X-Door-Poll': '1' } });
      if (res.status === 403) { stopped = true; lastCount = 0; emitCount(0, false); return; }        // у пользователя нет права — опрос не нужен
      if (res.status === 401) { lastCount = 0; paintBadge(); emitCount(0, false); return; }
      if (res.ok) { const j = await res.json(); if (j && j.success && typeof j.data.count === 'number') { lastCount = j.data.count; paintBadge(); emitCount(lastCount, true); } }
    } catch (e) { /* связи нет: остаётся последнее число */ } finally { badgeBusy = false; }
  }
  let obsTimer = null;
  new MutationObserver(() => {
    if (obsTimer) return;
    obsTimer = setTimeout(() => {
      obsTimer = null;
      if (badgeLink()) { paintBadge(); if (!badgeTimer) { badgeTimer = setInterval(refreshBadge, 30000); refreshBadge(); } }
      else if (lastCount !== 0) { lastCount = 0; stopped = false; emitCount(0, false); }      // вышли из системы: пункт меню исчез, число на иконке сбрасывается
    }, 100);
  }).observe(document.body, { childList: true, subtree: true });
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshBadge(); });
  window.addEventListener('online', refreshBadge);
  window.addEventListener('hashchange', () => { stopped = false; paintBadge(); });

  // ------------------------------------------------------------------ отчёты менеджера: склад и продажи

  /** Добавляет вкладки «Список / Отчёт». */
  const withReport = (label, page, report) => (ctx, root, param) => {
    const tabs = h('div', { class: 'tabs', role: 'tablist' }), main = h('div'), rep = h('div');
    const show = key => {
      clear(tabs);
      [['main', label], ['report', 'Отчёт']].forEach(([k, text]) => tabs.appendChild(
        h('button', { type: 'button', role: 'tab', 'aria-selected': String(k === key), onclick: () => show(k) }, text)));
      main.classList.toggle('hidden', key !== 'main');
      rep.classList.toggle('hidden', key !== 'report');
      if (key === 'report') { clear(rep); report(ctx, rep); }           // каждый раз свежие данные
    };
    root.append(tabs, main, rep);
    show('main');
    return page(ctx, main, param);
  };

  async function fetchAll(url, query) {
    let items = [], total = 0;
    for (let page = 1; page <= 25; page++) {
      const d = await Api.get(url, { ...query, page, per_page: 200 });
      items = items.concat(d.items); total = d.total;
      if (items.length >= total || !d.items.length) break;
    }
    return { items, total };
  }

  const kopecks = v => Math.round(Number(v || 0) * 100);
  const rubles = k => money((k / 100).toFixed(2));

  function csvButton(name, rows) {
    return h('button', { class: 'btn secondary', type: 'button', onclick: () => {
      // Апостроф перед = + - @ не даёт Excel выполнить текст как формулу
      const cell = v => { let s = String(v == null ? '' : v); if (/^[=+\-@\t\r]/.test(s)) s = "'" + s; return '"' + s.replace(/"/g, '""') + '"'; };
      const text = '\ufeff' + rows.map(r => r.map(cell).join(';')).join('\r\n');
      const a = h('a', { href: URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8' })), download: name });
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(a.href), 10000);
    } }, 'Скачать CSV');
  }

  function table(head, rows) {
    return h('table', { class: 'resp' }, h('thead', {}, h('tr', {}, head.map(t => h('th', {}, t)))),
      h('tbody', {}, rows.map(r => h('tr', {}, r.map((v, i) => h('td', { 'data-l': head[i] }, String(v)))))));
  }

  const cut = (d) => d.total > d.items.length ? alert('err', 'В отчёт вошли ' + d.items.length + ' из ' + d.total + '.') : null;

  /** Кнопка «Скачать PDF»: файл формирует сервер. Менеджеру доступны только адреса со своими данными. */
  function pdfButton(ctx, own, dataset, query) {
    const msg = h('div');
    const b = h('button', { class: 'btn secondary', type: 'button', onclick: async () => {
      clear(msg); b.disabled = true;
      try {
        if (ctx.role === 'manager') await Api.download('/export/pdf/' + own, query);
        else await Api.download('/export/pdf/table', { ...query, dataset });
      } catch (e) { clear(msg).appendChild(errBox(e)); }
      b.disabled = false;
    } }, 'Скачать PDF');
    return h('span', {}, b, msg);
  }

  async function stockReport(ctx, root) {
    root.appendChild(h('h1', {}, 'Отчёт по складу'));
    const out = h('div', {}, h('p', { class: 'muted' }, 'Загрузка…'));
    root.appendChild(out);
    try {
      let d;
      if (ctx.role === 'manager') d = await fetchAll('/stock', {});
      else {                                                   // остальным — главный и малый склад
        const [a, b] = await Promise.all(['main_warehouse', 'small_warehouse'].map(location => fetchAll('/stock', { location })));
        d = { items: a.items.concat(b.items), total: a.total + b.total };
      }
      const groups = new Map();
      let priced = 0, value = 0;
      d.items.forEach(r => {
        const name = L.gradeName(r.grade);
        let g = groups.get(name);
        if (!g) groups.set(name, g = { total: 0, none: 0, pending: 0, approved: 0, rejected: 0, sum: 0 });
        g.total++; g[r.price_state]++;
        if (r.approved_price) { g.sum += kopecks(r.approved_price); value += kopecks(r.approved_price); priced++; }
      });
      clear(out);
      out.append(...[cut(d),
        h('p', { class: 'muted' }, (ctx.role === 'manager' ? 'Малый склад' : 'Главный и малый склад') + ' на текущий момент.'),
        h('div', { class: 'grid' }, box('Дверей', String(d.items.length)), box('С утверждённой ценой', String(priced)), box('Сумма по утверждённым ценам', rubles(value))),
        d.items.length ? table(['Качество', 'Дверей', 'Без цены', 'На утверждении', 'Утверждена', 'Отклонена', 'Сумма'],
          [...groups].map(([name, g]) => [name, g.total, g.none, g.pending, g.approved, g.rejected, rubles(g.sum)]))
          : h('p', { class: 'muted' }, 'На складе нет дверей.'),
        pdfButton(ctx, 'my-stock', 'stock', { period: 'this_month' }),
        csvButton('sklad.csv', [['Номер', 'Качество', 'Состояние цены', 'Утверждённая цена']]
          .concat(d.items.map(r => [r.number, L.gradeName(r.grade), r.price_state_name, r.approved_price ? r.approved_price.replace('.', ',') : ''])))].filter(Boolean));
    } catch (e) { clear(out).appendChild(errBox(e)); }
  }

  function salesReport(ctx, root) {
    root.appendChild(h('h1', {}, 'Отчёт по продажам'));
    const picker = periodPicker('this_month', () => load());
    const out = h('div');
    root.append(h('div', { class: 'card' }, h('label', {}, 'Период'), picker.el), out);
    let seq = 0;
    async function load() {
      let p = picker.get();
      if (p.date_from === '' || p.date_to === '') return;
      if (p.period) p = Views.presetToDates(p.period);
      const mine = ++seq;
      clear(out).appendChild(h('p', { class: 'muted' }, 'Загрузка…'));
      try {
        const d = await fetchAll('/sales', { ...p, status: 'all' });
        if (mine !== seq) return;
        const active = d.items.filter(s => s.is_active);
        const revenue = active.reduce((n, s) => n + kopecks(s.sale_price), 0);
        const group = key => {
          const m = new Map();
          active.forEach(s => { const k = key(s); const g = m.get(k) || { count: 0, sum: 0 }; g.count++; g.sum += kopecks(s.sale_price); m.set(k, g); });
          return [...m].map(([k, g]) => [k, g.count, rubles(g.sum)]);
        };
        clear(out);
        out.append(...[cut(d),
          h('div', { class: 'grid' }, box('Продано дверей', String(active.length)), box('Выручка', rubles(revenue)),
            box('Средняя цена', active.length ? rubles(Math.round(revenue / active.length)) : '—'), box('Отменено продаж', String(d.items.length - active.length))),
          active.length ? h('h2', {}, 'По качеству') : null,
          active.length ? table(['Качество', 'Продано', 'Выручка'], group(s => L.gradeName(s.door_grade))) : null,
          active.length ? h('h2', {}, 'По способу оплаты') : null,
          active.length ? table(['Оплата', 'Продано', 'Выручка'], group(s => s.payment_method)) : null,
          pdfButton(ctx, 'my-sales', 'sales', { ...p, status: 'all' }),
          d.items.length ? csvButton('prodazhi.csv', [['Дата', 'Дверь', 'Качество', 'Цена', 'Покупатель', 'Оплата', 'Статус']]
            .concat(d.items.map(s => [dt(s.created_at), s.door_number, L.gradeName(s.door_grade), s.sale_price.replace('.', ','), s.buyer || '', s.payment_method, s.is_active ? 'действует' : 'отменена'])))
            : h('p', { class: 'muted' }, 'Продаж за этот период нет.')].filter(Boolean));
      } catch (e) { if (mine === seq) clear(out).appendChild(errBox(e)); }
    }
    load();
  }

  w.Views.stock = withReport('Склад', stock, stockReport);
  w.Views.sales = withReport('Продажи', sales, salesReport);
  w.Views.prices = prices;
  w.StockUI = { doorModal, gradeDialog, refreshBadge, warehouseBlock };
})(window);
