'use strict';
/* Настройки (для всех ролей): учётная запись, вход (биометрия), уведомления, приложение.
   Сюда перенесено всё, что раньше было разбросано по экранам: вход по отпечатку или лицу (раньше на главной), включение и
   выключение уведомлений на устройстве (раньше на экране «Уведомления»), обновление приложения (раньше только в карточке ошибки).
   Администратору дополнительно доступно «Тестовое уведомление». Права проверяет сервер, здесь они только определяют, что показать. */
(function (w) {
  const { h, clear, errBox, alert } = UI;

  const section = (title, hint) => h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, title), hint ? h('p', { class: 'muted' }, hint) : null);

  /** Вход: биометрия. Сам блок управления — прежняя карточка из webauthn.js, он только переехал сюда. */
  async function loginCard(ctx) {
    if (ctx.offline || !w.Bio) {
      return h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, 'Вход по отпечатку или лицу'), h('p', { class: 'muted' }, ctx.offline ? 'Нет связи с сервером: настройки входа недоступны.' : 'Вход по биометрии не поддерживается этой версией приложения.'));
    }
    let card = null;
    try { card = await w.Bio.card(ctx); } catch (e) { card = null; }
    return card || h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, 'Вход по отпечатку или лицу'),
      h('p', { class: 'muted' }, 'Вход по биометрии на сервере не включён. Чтобы его включить, обратитесь к администратору.'));
  }

  function accountCard(ctx) {
    const p = w.Roles.profile(ctx.role);
    const out = h('button', { class: 'btn danger', type: 'button' }, 'Выйти из системы');
    out.addEventListener('click', () => { if (w.DoorApp && w.DoorApp.logout) w.DoorApp.logout(); });
    return h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, 'Учётная запись'),
      h('dl', { class: 'kv' }, h('dt', {}, 'Имя'), h('dd', {}, ctx.user.full_name || '—'), h('dt', {}, 'Логин'), h('dd', {}, ctx.user.username || '—'), h('dt', {}, 'Роль'), h('dd', {}, p.label)),
      h('p', { class: 'muted' }, 'Пароль и роль меняет администратор в разделе «Пользователи».'), out);
  }

  function appCard() {
    const app = w.DoorApp || {};
    const box = h('div');
    const btn = h('button', { class: 'btn secondary', type: 'button' }, 'Обновить приложение');
    const msg = h('div');
    btn.addEventListener('click', () => {
      if (w.navigator.onLine === false) {                                      // без связи очистка файлов приложения оставила бы его без интерфейса
        clear(msg).appendChild(alert('err', 'Нет связи с сервером. Обновить приложение можно только при подключении к интернету.'));
        return;
      }
      btn.disabled = true;
      if (app.hardRefresh) app.hardRefresh(); else w.location.reload();
    });
    box.append(h('h2', { style: 'margin-top:0' }, 'Приложение'),
      h('dl', { class: 'kv' }, h('dt', {}, 'Версия файлов'), h('dd', {}, app.version ? String(app.version) : '—'),
        h('dt', {}, 'Связь'), h('dd', {}, w.navigator.onLine === false ? 'нет связи' : 'есть')),
      h('p', { class: 'muted' }, 'Если приложение показывает старую версию или экран не открывается, нажмите «Обновить»: будут очищены сохранённые файлы приложения. Неотправленные работы и вход в систему при этом не теряются.'), btn, msg);
    return h('div', { class: 'card' }, box);
  }

  async function settings(ctx, root) {
    root.appendChild(h('h1', {}, 'Настройки'));
    root.appendChild(accountCard(ctx));
    const slots = [h('div'), h('div')];
    root.append(slots[0], slots[1], appCard());
    // тяжёлые карточки подгружаются по очереди, чтобы экран открывался сразу
    loginCard(ctx).then(c => { clear(slots[0]).appendChild(c); }).catch(e => { clear(slots[0]).appendChild(errBox(e)); });
    const notif = w.DoorNotifications && w.DoorNotifications.pushCard;
    if (notif && !ctx.offline) notif(ctx).then(c => { clear(slots[1]).appendChild(c); }).catch(e => { clear(slots[1]).appendChild(errBox(e)); });
    else slots[1].appendChild(section('Уведомления', ctx.offline ? 'Нет связи с сервером: настройки уведомлений недоступны.' : 'Уведомления недоступны в этой версии приложения.'));
  }

  w.Views.settings = settings;
})(window);
