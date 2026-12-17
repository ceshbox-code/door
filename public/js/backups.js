'use strict';
/* Резервные копии БД (только администратор; право backups.manage проверяется на сервере).
   Экран ничего не восстанавливает: боевое восстановление выполняется только администратором сервера по SSH (restore-db.sh). */
(function (w) {
  const { h, clear, dt, errBox, alert } = UI;

  const size = n => n >= 1048576 ? (n / 1048576).toFixed(1).replace('.', ',') + '\u00a0МБ' : Math.max(1, Math.round(n / 1024)) + '\u00a0КБ';
  const KIND = { auto: 'Автоматическая', pre_restore: 'Перед восстановлением' };
  const JOB = { backup: 'Создание копии', restore_test: 'Проверка восстановления' };
  const JOB_STATUS = { running: ['wait', 'Выполняется'], ok: ['ok', 'Готово'], warn: ['wait', 'Выполнено с замечанием'], fail: ['bad', 'Ошибка'] };

  function statusCard(title, s, emptyText) {
    return h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, title),
      s ? [h('p', {}, h('span', { class: 'tag ' + (s.ok ? 'ok' : 'bad') }, s.ok ? 'Успешно' : 'Ошибка'), ' ', dt(s.at)),
           s.detail ? h('p', { class: 'muted', style: 'word-break:break-word;margin-bottom:0' }, s.detail) : null]
        : h('p', { class: 'muted', style: 'margin-bottom:0' }, emptyText));
  }

  async function backups(ctx, root) {
    root.appendChild(h('h1', {}, 'Резервные копии'));
    const box = h('div');
    root.appendChild(box);
    let timer = null;
    const stop = () => { if (timer) { clearInterval(timer); timer = null; } };

    async function act(type, btn) {
      btn.disabled = true;
      try {
        await Api.post('/backups', { type });
        await load(true);
      } catch (e) { btn.disabled = false; box.insertBefore(errBox(e), box.firstChild); }
    }
    async function get(name, btn) {
      btn.disabled = true;
      try { await Api.download('/backups/' + encodeURIComponent(name) + '/download'); }
      catch (e) { box.insertBefore(errBox(e), box.firstChild); }
      btn.disabled = false;
    }

    async function load(keepPolling) {
      let d;
      try { d = await Api.get('/backups'); }
      catch (e) { stop(); clear(box).appendChild(errBox(e)); return; }
      if (!root.isConnected) { stop(); return; }       // пользователь ушёл с экрана
      clear(box);

      if (!d.configured) {
        box.appendChild(alert('err', 'Каталог резервных копий не подключён к приложению. Администратору сервера нужно добавить монтирование в docker-compose.yml (см. README-WEB-BACKUPS.md).'));
      } else if (d.stale) {
        box.appendChild(alert('err', 'Свежей автоматической копии нет более ' + d.stale_after_hours + ' ч. Проверьте задачу резервного копирования на сервере.'));
      }

      box.appendChild(h('div', { class: 'row' }, statusCard('Последняя копия', d.last_backup, 'Данных о копировании пока нет.'),
        statusCard('Проверка восстановления', d.last_restore_test, 'Проверка ещё не выполнялась.'),
        statusCard('Копия на сетевой диск', d.last_remote, 'Не настроено или ещё не выполнялось. Подключение диска выполняет администратор сервера: setup-remote.sh.')));

      const bCreate = h('button', { class: 'btn', type: 'button', disabled: d.busy || !d.can_request, onclick: ev => act('backup', ev.currentTarget) }, 'Создать копию сейчас');
      const bTest = h('button', { class: 'btn secondary', type: 'button', disabled: d.busy || !d.can_request, onclick: ev => act('restore_test', ev.currentTarget) }, 'Проверить восстановление');
      box.appendChild(h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, 'Действия'),
        h('div', { class: 'row' }, bCreate, bTest),
        d.busy ? h('p', { class: 'muted', style: 'margin-bottom:0' }, 'Операция выполняется или ожидает запуска (сервер проверяет очередь раз в минуту)…')
          : !d.can_request ? h('p', { class: 'muted', style: 'margin-bottom:0' }, 'Запуск из интерфейса не настроен на сервере.')
          : h('p', { class: 'muted', style: 'margin-bottom:0' }, 'Проверка восстановления разворачивает последнюю копию во временную БД и удаляет её: рабочие данные не затрагиваются. Запуск происходит в течение минуты.')));

      box.appendChild(h('h2', {}, 'Копии'));
      box.appendChild(d.backups.length ? h('table', { class: 'resp' },
        h('thead', {}, h('tr', {}, ['Дата (UTC→местное)', 'Тип', 'Размер', ''].map(x => h('th', {}, x)))),
        h('tbody', {}, d.backups.map(b => h('tr', {},
          h('td', { 'data-l': 'Дата' }, dt(b.created_at)),
          h('td', { 'data-l': 'Тип' }, KIND[b.kind] || b.kind),
          h('td', { 'data-l': 'Размер', class: 'right' }, size(b.size)),
          h('td', { 'data-l': '' }, h('button', { class: 'btn secondary', type: 'button', onclick: ev => get(b.name, ev.currentTarget) }, 'Скачать'))))))
        : h('p', { class: 'muted' }, 'Копий пока нет.'));
      box.appendChild(h('p', { class: 'muted' }, 'Копия содержит все данные системы, включая финансовые и хэши паролей: храните скачанные файлы в безопасном месте. Каждое скачивание фиксируется в журнале действий.'));

      if (d.jobs.length) {
        box.appendChild(h('h2', {}, 'Последние запуски'));
        box.appendChild(h('table', { class: 'resp' },
          h('thead', {}, h('tr', {}, ['Начало', 'Операция', 'Результат'].map(x => h('th', {}, x)))),
          h('tbody', {}, d.jobs.map(j => { const [cls, txt] = JOB_STATUS[j.status] || JOB_STATUS.fail;
            return h('tr', {}, h('td', { 'data-l': 'Начало' }, dt(j.started_at)), h('td', { 'data-l': 'Операция' }, JOB[j.type] || j.type),
              h('td', { 'data-l': 'Результат' }, h('span', { class: 'tag ' + cls }, txt), j.status !== 'ok' && j.status !== 'running' && j.message ? [' ', h('span', { class: 'muted' }, j.message)] : null)); }))));
      }

      box.appendChild(h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, 'Восстановление данных'),
        h('p', { class: 'muted', style: 'margin-bottom:0' }, 'Из интерфейса восстановление рабочей базы не выполняется — это сделано намеренно. Его запускает администратор сервера по SSH командой restore-db.sh; перед заменой данных автоматически создаётся страховочная копия.')));

      // пока идёт операция — обновляем экран каждые 10 секунд
      stop();
      if (d.busy) timer = setInterval(() => load(), 10000);
    }
    window.addEventListener('hashchange', stop, { once: true });
    await load();
  }

  w.Views.backups = backups;
})(window);
