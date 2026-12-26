'use strict';
(function (w) {
  const { h, clear, errBox, alert, modal } = UI;

  // Библиотека распознавания для браузеров без BarcodeDetector (iPhone); файл кладёт установщик
  const zxingUrl = document.currentScript.src.replace(/doormodels\.js.*$/, 'zxing.js');
  const loadZxing = () => w.ZXing ? Promise.resolve() : new Promise((ok, no) =>
    document.head.appendChild(h('script', { src: zxingUrl, onload: ok, onerror: no })));
  if (!('BarcodeDetector' in w)) loadZxing().catch(() => {});

  // Распознавание кадра: сначала встроенное, затем ZXing с усиленным поиском
  async function decode(canvas) {
    if ('BarcodeDetector' in w) {
      try { const f = await new w.BarcodeDetector().detect(canvas); if (f.length) return f[0].rawValue; } catch (e) { /* пробуем ZXing */ }
    }
    await loadZxing();
    const Z = w.ZXing;
    try {
      const bitmap = new Z.BinaryBitmap(new Z.HybridBinarizer(new Z.HTMLCanvasElementLuminanceSource(canvas)));
      return new Z.MultiFormatReader().decode(bitmap, new Map([[Z.DecodeHintType.TRY_HARDER, true]])).getText();
    } catch (e) { return null; }
  }

  function crop(src, x, y, width, height) {
    const k = Math.min(1, 1280 / width), c = document.createElement('canvas');
    c.width = Math.round(width * k); c.height = Math.round(height * k);
    c.getContext('2d').drawImage(src, x, y, width, height, 0, 0, c.width, c.height);
    return c;
  }

  // Окно камеры с прицелом. Код принимается, когда два кадра дали одинаковый результат.
  async function scanLive(onCode) {
    const stream = await navigator.mediaDevices.getUserMedia({ audio: false,
      video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } } });
    const video = h('video', { playsinline: true, autoplay: true });
    video.muted = true; video.srcObject = stream;
    const aim = h('div', {}), line = h('div', {}), view = h('div', {}, video, aim);
    aim.appendChild(line);
    Object.assign(view.style, { position: 'relative', width: '100%', overflow: 'hidden' });
    Object.assign(video.style, { display: 'block', width: '100%' });
    Object.assign(aim.style, { position: 'absolute', left: '7%', top: '35%', width: '86%', height: '30%',
      border: '3px solid #fff', borderRadius: '12px', boxShadow: '0 0 0 2000px rgba(0,0,0,.55)' });
    Object.assign(line.style, { position: 'absolute', left: '4%', right: '4%', top: '50%', height: '2px', background: '#f33' });
    let open = true;
    const close = () => { open = false; stream.getTracks().forEach(x => x.stop()); box.remove(); w.removeEventListener('hashchange', close); };
    const hint = h('p', {}, 'Наведите штрихкод в рамку, красная линия поперёк штрихов');
    const bar = h('div', {}, hint, h('button', { type: 'button', class: 'btn secondary', onclick: close }, 'Закрыть'));
    const track = stream.getVideoTracks()[0];
    if (track.getCapabilities && track.getCapabilities().torch) {
      let on = false;
      bar.appendChild(h('button', { type: 'button', class: 'btn secondary', onclick: () => { on = !on; track.applyConstraints({ advanced: [{ torch: on }] }).catch(() => {}); } }, 'Фонарик'));
    }
    const box = h('div', {}, view, bar);
    Object.assign(box.style, { position: 'fixed', inset: '0', zIndex: '1000', background: '#000', color: '#fff', textAlign: 'center',
      display: 'flex', flexDirection: 'column', justifyContent: 'center', alignItems: 'center', padding: 'env(safe-area-inset-top) 0 env(safe-area-inset-bottom)' });
    video.addEventListener('loadedmetadata', () => { view.style.width = Math.min(w.innerWidth, w.innerHeight * 0.7 * video.videoWidth / video.videoHeight) + 'px'; });
    document.body.appendChild(box);
    w.addEventListener('hashchange', close);
    let last = null;
    const tick = async () => {
      if (!open) return;
      const W = video.videoWidth, H = video.videoHeight;
      if (W) {
        try {
          const code = await decode(crop(video, W * 0.07, H * 0.35, W * 0.86, H * 0.3));
          if (!open) return;
          if (code && code === last) { close(); onCode(code); return; }
          if (code) last = code;
        } catch (e) { hint.textContent = 'Распознавание не загрузилось. Проверьте связь или введите цифры вручную.'; }
      }
      setTimeout(tick, 150);
    };
    tick();
  }

  // Очередь отправки кодов: переживает обрыв связи и перезапуск приложения
  const KEY = 'doormodels-queue';
  const read = () => { try { return JSON.parse(localStorage.getItem(KEY)) || []; } catch (e) { return []; } };
  const write = q => { try { localStorage.setItem(KEY, JSON.stringify(q)); } catch (e) { /* хранилище недоступно */ } };
  let busy = false;
  async function flush() {
    if (busy) return;
    busy = true;
    try {
      for (const x of read()) {
        try { await Api.post('/doormodels/scan', x); }
        catch (e) {
          if (e.code === 'NETWORK' || e.status === 401 || e.status >= 500 || e.status === 429 || (e.status === 403 && e.code !== 'FORBIDDEN')) break;
          w.alert('Штрихкод ' + x.barcode + ' для двери ' + x.door_number + ' не сохранён: ' + e.message);
        }
        write(read().filter(y => y.door_number !== x.door_number || y.barcode !== x.barcode));
      }
    } finally { busy = false; }
  }
  const send = (door_number, barcode) => { if (!barcode) return; write(read().concat({ door_number, barcode })); flush(); };
  w.DoorSent = (w.DoorSent || []).concat((door, fields) => send(door, fields.barcode));
  w.addEventListener('online', flush);
  setInterval(() => { if (read().length) flush(); }, 60000);

  // Поле штрихкода в форме регистрации
  w.DoorExtras = w.DoorExtras || [];
  w.DoorExtras.push(ctx => {
    if (!ctx.permissions.includes('doormodels.scan')) return null;
    const input = h('input', { type: 'text', maxlength: '64', placeholder: 'Штрихкод двери', inputmode: 'numeric' });
    const msg = h('div', {});
    const el = h('div', {}, h('label', {}, 'Штрихкод (необязательно)'), input, msg);
    const got = code => { input.value = code; clear(msg).appendChild(alert('ok', 'Код считан: ' + code)); };
    const fail = text => clear(msg).appendChild(alert('err', text));
    // запасной путь, если камера в браузере недоступна: снимок
    const file = h('input', { type: 'file', accept: 'image/*', capture: 'environment', class: 'hidden' });
    file.addEventListener('change', async () => {
      try {
        const img = await createImageBitmap(file.files[0]);
        const code = await decode(crop(img, 0, 0, img.width, img.height));
        if (code) got(code); else fail('Не удалось считать, введите цифры вручную');
      } catch (e) { fail('Не удалось считать, введите цифры вручную'); }
      file.value = '';
    });
    el.append(file, h('button', { type: 'button', class: 'btn secondary btn-scan', onclick: () => scanLive(got).catch(e => {
      fail('Камера недоступна (' + e.name + '). Разрешите доступ к камере или сделайте снимок.');
      msg.appendChild(h('button', { type: 'button', class: 'btn secondary', onclick: () => file.click() }, 'Сделать снимок'));
    }) }, '▥ Сканировать'));
    return { el, fields: () => ({ barcode: input.value.trim() }), done: door => send(door, input.value.trim()) };
  });

  // Модель рядом с номером двери (карточка двери и карточка работы)
  w.DoorInfo = w.DoorInfo || [];
  let wait = [];
  async function fill() {
    const list = wait; wait = [];
    for (let i = 0; i < list.length; i += 200) {
      const part = list.slice(i, i + 200);
      try {
        const d = await Api.get('/doormodels/doors', { numbers: [...new Set(part.map(x => x.number))].join(',') });
        const map = new Map(d.items.map(x => [x.number, x]));
        part.forEach(x => {
          const f = map.get(x.number);
          if (!f) return;
          x.el.textContent = 'Модель: ' + (f.model || 'не определена (код ' + f.barcode + ')') + ' ';
          if (x.edit) x.el.appendChild(h('button', { type: 'button', class: 'btn secondary', onclick: async () => {
            const code = w.prompt('Правильный штрихкод двери ' + x.number, f.barcode);
            if (!code || code === f.barcode) return;
            try { await Api.post('/doormodels/fix', { door_number: x.number, barcode: code }); x.el.textContent = 'Код исправлен, откройте карточку заново'; }
            catch (e) { w.alert(e.message); }
          } }, 'Исправить код'));
        });
      } catch (e) { /* без связи модель не показываем */ }
    }
  }
  w.DoorInfo.push((ctx, number, edit) => {
    if (!ctx.permissions.includes('doormodels.view')) return null;
    const el = h('div', { class: 'muted' });
    if (!wait.length) setTimeout(fill, 0);
    wait.push({ number, el, edit: edit && ctx.permissions.includes('doormodels.manage') });
    return el;
  });

  const small = { padding: '.2rem .55rem', minHeight: '32px', fontSize: '.85rem', width: 'auto', flex: '0 0 auto' };
  const equal = { flex: '1 1 0', minWidth: '0', minHeight: '44px', padding: '.4rem', fontSize: '.95rem' };
  const inLine = el => { Object.assign(el.style, { flexWrap: 'nowrap', alignItems: 'center' }); return el; };

  /** Карточка модели: название, штрихкоды (ручной ввод и сканер), двери. */
  function modelCard(ctx, id, changed) {
    modal(close => {
      const body = h('div', {}, h('p', { class: 'muted' }, 'Загрузка…'));
      async function render(typed) {
        try {
          const [m, all] = await Promise.all([Api.get('/doormodels/models/' + id), Api.get('/doormodels')]);
          const msg = h('div');
          const fail = e => clear(msg).appendChild(errBox(e));
          const name = h('input', { type: 'text', maxlength: '190', value: typed === undefined ? m.name : typed });

          // штрихкоды
          const list = h('div', {});
          if (!m.codes.length) list.appendChild(h('p', { class: 'muted' }, 'Нет привязанных штрихкодов'));
          m.codes.forEach(code => {
            const off = h('button', { type: 'button', class: 'btn danger', 'aria-label': 'Отвязать штрихкод ' + code, onclick: async () => {
              if (!w.confirm('Отвязать штрихкод ' + code + ' от модели?')) return;
              try { await Api.post('/doormodels/save', { rename: [], codes: [{ barcode: code, model: '' }] }); changed(); render(name.value); }
              catch (e) { fail(e); }
            } }, '✕');
            Object.assign(off.style, small);
            list.appendChild(inLine(h('div', { class: 'row' }, h('span', {}, code), off)));
          });
          const free = all.items.filter(x => !x.model);
          const input = h('input', { type: 'text', maxlength: '64', placeholder: 'Штрихкод', 'aria-label': 'Штрихкод', list: 'door-free-codes', inputmode: 'numeric' });
          const add = async () => {
            const code = input.value.trim();
            if (!code) { clear(msg).appendChild(alert('err', 'Введите или отсканируйте штрихкод')); return; }
            const other = all.items.find(x => x.barcode === code && x.model && x.model !== m.name);
            if (other && !w.confirm('Штрихкод ' + code + ' привязан к модели «' + other.model + '». Перенести в «' + m.name + '»?')) return;
            try { await Api.post('/doormodels', { barcode: code, model: m.name }); changed(); render(name.value); }
            catch (e) { fail(e); }
          };
          const got = code => { input.value = code; clear(msg).appendChild(alert('ok', 'Код считан: ' + code + '. Нажмите «Добавить».')); };
          // запасной путь, если камера в браузере недоступна: снимок
          const file = h('input', { type: 'file', accept: 'image/*', capture: 'environment', class: 'hidden' });
          const unread = () => clear(msg).appendChild(alert('err', 'Не удалось считать, введите цифры вручную'));
          file.addEventListener('change', async () => {
            try {
              const img = await createImageBitmap(file.files[0]);
              const code = await decode(crop(img, 0, 0, img.width, img.height));
              if (code) got(code); else unread();
            } catch (e) { unread(); }
            file.value = '';
          });
          const scan = h('button', { type: 'button', class: 'btn secondary btn-scan', onclick: () => scanLive(got).catch(e => {
            clear(msg).appendChild(alert('err', 'Камера недоступна (' + e.name + '). Разрешите доступ к камере или сделайте снимок.'));
            msg.appendChild(h('button', { type: 'button', class: 'btn secondary', onclick: () => file.click() }, 'Сделать снимок'));
          }) }, '▥ Сканировать');
          const addBtn = h('button', { type: 'button', class: 'btn', onclick: add }, 'Добавить');
          [scan, addBtn].forEach(b => Object.assign(b.style, equal));

          // двери и действия
          const canOpen = ctx.permissions.includes('doors.view') || ctx.permissions.includes('doors.lookup');
          const doors = [];
          m.doors.forEach(n => doors.push(canOpen ? h('a', { href: '#/doors/' + n, onclick: close }, n) : h('span', {}, n), ' '));
          const save = h('button', { type: 'button', class: 'btn', onclick: async () => {
            save.disabled = true; clear(msg);
            try { await Api.post('/doormodels/save', { rename: [{ id: m.id, name: name.value.trim() }], codes: [] }); close(); changed(); }
            catch (e) { fail(e); save.disabled = false; }
          } }, 'Сохранить');
          const del = h('button', { type: 'button', class: 'btn danger', onclick: async () => {
            if (!w.confirm('Удалить модель «' + m.name + '»? Её штрихкоды станут «не определена».')) return;
            try { await Api.post('/doormodels/models/' + m.id + '/delete'); close(); changed(); }
            catch (e) { fail(e); }
          } }, 'Удалить');
          const shut = h('button', { type: 'button', class: 'btn secondary', onclick: close }, 'Закрыть');
          [save, del, shut].forEach(b => Object.assign(b.style, equal));
          const actions = inLine(h('div', { class: 'row' }, save, del, shut));
          actions.style.marginTop = '1rem';

          clear(body).append(h('h1', {}, m.name), h('label', {}, 'Название модели'), name,
            h('h2', {}, 'Штрихкоды: ' + m.codes.length), list,
            h('datalist', { id: 'door-free-codes' }, free.map(x => h('option', { value: x.barcode }))),
            input, file, inLine(h('div', { class: 'row', style: 'margin-top:.5rem' }, scan, addBtn)),
            h('h2', {}, 'Двери: ' + m.doors_total), h('p', {}, doors.length ? doors : 'Дверей нет'),
            m.doors_total > m.doors.length ? h('p', { class: 'muted' }, 'Показаны последние ' + m.doors.length + '.') : h('span', {}),
            msg, actions);
        } catch (e) {
          clear(body).append(errBox(e), h('button', { type: 'button', class: 'btn secondary', onclick: close }, 'Закрыть'));
        }
      }
      render();
      return body;
    });
  }

  // Справочник моделей; штрихкоды привязываются в карточке модели
  w.Views.doormodels = async function (ctx, root) {
    const manage = ctx.permissions.includes('doormodels.manage');
    const box = h('div');
    root.appendChild(box);
    async function load() {
      try {
        const d = await Api.get('/doormodels');
        clear(box);
        const msg = h('div');
        const list = h('div', { class: 'card' }, h('h2', {}, 'Модели'));
        if (manage) {
          const fresh = h('input', { type: 'text', maxlength: '190', placeholder: 'Новая модель', 'aria-label': 'Новая модель' });
          const add = h('button', { type: 'button', class: 'btn', onclick: async () => {
            if (!fresh.value.trim()) { clear(msg).appendChild(alert('err', 'Введите название модели')); return; }
            add.disabled = true;
            try { await Api.post('/doormodels/models', { name: fresh.value.trim() }); await load(); }
            catch (e) { clear(msg).appendChild(errBox(e)); add.disabled = false; }
          } }, 'Добавить');
          Object.assign(add.style, small);
          list.appendChild(h('div', { class: 'row' }, fresh, add));
        }
        const free = d.items.filter(x => !x.model);
        if (manage && free.length) list.appendChild(h('p', { class: 'muted' }, 'Штрихкоды без модели: ' + free.map(x => x.barcode).join(', ')));
        if (!d.models.length) list.appendChild(h('p', { class: 'muted' }, 'Моделей пока нет'));
        d.models.forEach(m => {
          const label = m.name + ' · штрихкодов: ' + m.codes;
          if (!manage) { list.appendChild(h('p', {}, label)); return; }
          const open = h('button', { type: 'button', class: 'btn secondary', onclick: () => modelCard(ctx, Number(m.id), load) }, label);
          Object.assign(open.style, { flex: '1 1 0', textAlign: 'left' });
          const del = h('button', { type: 'button', class: 'btn danger', 'aria-label': 'Удалить модель ' + m.name, onclick: async () => {
            if (!w.confirm('Удалить модель «' + m.name + '»? Её штрихкоды станут «не определена».')) return;
            try { await Api.post('/doormodels/models/' + m.id + '/delete'); load(); } catch (e) { clear(msg).appendChild(errBox(e)); }
          } }, '✕');
          Object.assign(del.style, small);
          const line = inLine(h('div', { class: 'row' }, open, del));
          line.style.marginTop = '.4rem';
          list.appendChild(line);
        });
        box.append(list, msg);
      } catch (e) { clear(box).appendChild(errBox(e)); }
    }
    await load();
  };
})(window);
