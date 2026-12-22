'use strict';
/* Экран «Модули» (только администратор; право modules.manage проверяется на сервере).
   Модуль — папка на сервере: встроенные лежат в modules/, добавленные — в modules-ext/. Отключение модуля не удаляет
   ни его папку, ни его данные. Новый модуль копируется в modules-ext администратором сервера и здесь только подключается. */
(function (w) {
  const { h, clear, errBox, alert, modal } = UI;

  const STATUS = {
    enabled: ['ok', 'Включён'], disabled: ['wait', 'Выключен'], new: ['wait', 'Новый, не подключён'],
    error: ['bad', 'Ошибка'], missing: ['bad', 'Папка не найдена'],
  };
  const SOURCE = { builtin: 'Встроенный', external: 'Добавленный', unknown: '—' };

  async function modules(ctx, root) {
    root.appendChild(h('h1', {}, 'Модули'));
    root.appendChild(h('p', { class: 'muted' },
      'Каждый раздел системы может быть отдельным модулем. Если модуль выключен, удалён или в нём ошибка, остальные разделы работают. ' +
      'Новый модуль копируется в папку modules-ext на сервере, после чего его можно подключить здесь.'));
    const box = h('div');
    root.appendChild(box);

    function confirmBox(title, lines, okText, onOk) {
      modal(close => [
        h('h2', { style: 'margin-top:0' }, title),
        lines.map(t => h('p', {}, t)),
        h('div', { class: 'row' },
          h('button', { class: 'btn', type: 'button', onclick: () => { close(); onOk(); } }, okText),
          h('button', { class: 'btn secondary', type: 'button', onclick: close }, 'Отмена')),
      ]);
    }

    async function act(m, action, confirmMigrations, btn) {
      if (btn) btn.disabled = true;
      try {
        await Api.post('/modules/' + encodeURIComponent(m.name) + '/' + action, confirmMigrations ? { confirm_migrations: true } : {});
        location.reload();                                  // меню и экраны перестраиваются по новому составу модулей
      } catch (e) {
        if (btn) btn.disabled = false;
        if (e && e.code === 'MODULE_MIGRATIONS_CONFIRM') {
          const files = (e.details && e.details.migrations) || [];
          confirmBox('Модуль изменит базу данных',
            ['При подключении «' + m.title + '» будут применены миграции: ' + files.join(', ') + '.',
              'Откат миграций не предусмотрен. Сначала создайте резервную копию БД, затем подтвердите подключение.'],
            'Подключить', () => act(m, 'enable', true, null));
          return;
        }
        box.insertBefore(errBox(e), box.firstChild);
      }
    }

    function row(m) {
      const [cls, txt] = STATUS[m.status] || STATUS.error;
      const canEnable = m.status === 'disabled' || m.status === 'new';
      const migr = (m.pending_migrations || []).length;
      const actions = [];
      if (canEnable) actions.push(h('button', { class: 'btn', type: 'button', onclick: ev => act(m, 'enable', false, ev.currentTarget) }, 'Включить'));
      if (m.status === 'enabled') actions.push(h('button', { class: 'btn secondary', type: 'button', onclick: () =>
        confirmBox('Отключить модуль?', ['Раздел «' + m.title + '» станет недоступен всем пользователям. Данные модуля не удаляются.'],
          'Отключить', () => act(m, 'disable', false, null)) }, 'Отключить'));
      return h('tr', {},
        h('td', { 'data-l': 'Модуль' }, h('strong', {}, m.title), h('br'), h('span', { class: 'muted' }, m.name + (m.version ? ' · ' + m.version : ''))),
        h('td', { 'data-l': 'Тип' }, SOURCE[m.source] || m.source),
        h('td', { 'data-l': 'Статус' }, h('span', { class: 'tag ' + cls }, txt)),
        h('td', { 'data-l': 'Описание' },
          m.description ? h('div', {}, m.description) : null,
          m.error ? h('div', { class: 'muted', style: 'word-break:break-word' }, m.error) : null,
          m.status === 'missing' ? h('div', { class: 'muted' }, 'Запись о модуле есть, а папки на сервере нет. Данные модуля в базе сохранены.') : null,
          canEnable && migr ? h('div', { class: 'muted' }, 'При подключении будут применены миграции БД: ' + migr + '.') : null),
        h('td', { 'data-l': '' }, actions));
    }

    async function load() {
      let d;
      try { d = await Api.get('/modules'); } catch (e) { clear(box).appendChild(errBox(e)); return; }
      clear(box);
      if (!d.modules.length) { box.appendChild(h('p', { class: 'muted' }, 'Модулей нет.')); return; }
      box.appendChild(h('table', { class: 'resp' },
        h('thead', {}, h('tr', {}, ['Модуль', 'Тип', 'Статус', 'Описание', ''].map(x => h('th', {}, x)))),
        h('tbody', {}, d.modules.map(row))));
      box.appendChild(alert('ok', 'Ядро системы (вход, пользователи, права, журнал действий) отключить нельзя: оно не является модулем.'));
    }
    await load();
  }

  w.Views.modules = modules;
})(window);
