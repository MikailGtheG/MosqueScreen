'use strict';
const view = $('view');
const ROLES = { client_admin: 'Verwalter', super_admin: 'Super-Admin' };
let me = null;
let drawing = 0;

async function openApp(user) {
  if (user.role !== 'super_admin') { location.replace('/panel'); return; }
  me = user;
  document.body.classList.add('has-nav');
  $('mark').innerHTML = STAR;
  await route();
}
$('logout').onclick = logout;
window.addEventListener('hashchange', () => { if (me && session.token) route(); });

const loadClients = async () => (await api('/clients')).clients;
const loadUsers = async () => (await api('/users')).users;
const loadDevices = () => api('/devices');
const go = hash => { if (location.hash === hash) route(); else location.hash = hash; };

// Listen und Detailseiten haben eigene Adressen, damit die Zurück-Taste des Handys funktioniert.
async function route() {
  const [, area_ = 'moscheen', id] = location.hash.split('/');
  const pages = { moscheen: id ? clientPage : clientList, benutzer: id ? userPage : userList, geraete: id ? devicePage : deviceList };
  document.querySelectorAll('.nav a').forEach(a => {
    if (a.hash === '#/' + area_) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
  });
  const turn = ++drawing;
  try {
    const draw = await (pages[area_] || clientList)(id);
    if (turn !== drawing) return; // inzwischen weitergeblättert
    draw();
    scrollTo(0, 0);
  } catch (error) {
    if (turn === drawing && session.token) view.innerHTML = `<p class="note bad">${esc(error.message)}</p><p class="actions" style="margin-top:16px"><button onclick="route()">Erneut laden</button></p>`;
  }
}

function list(title, newHash, newLabel, rows, empty) {
  view.innerHTML = `<div class="head"><h1>${title}</h1>${newHash ? `<a class="button main" href="${newHash}">${newLabel}</a>` : ''}</div>
    ${rows.length ? `<ul class="rows">${rows.join('')}</ul>` : `<p class="empty">${empty}</p>`}`;
}
const row = (href, title, sub, state = '', kind = '') => `<li><a href="${href}"><span><b>${esc(title)}</b><span class="muted small">${esc(sub)}</span></span>${state ? `<span class="state ${kind}">${esc(state)}</span>` : ''}</a></li>`;
const notFound = (hash, text) => () => { view.innerHTML = `<a class="back" href="${hash}">Zurück</a><p class="empty">${text}</p>`; };

function removeButton(label, question, path, hash, done) {
  const box = document.createElement('div');
  box.className = 'remove';
  box.innerHTML = `<button type="button" class="danger">${label}</button>`;
  box.firstChild.onclick = async event => {
    if (confirm(question) && await run(event.target, () => api(path, 'DELETE'), done)) go(hash);
  };
  view.append(box);
}

/* Moscheen */
async function clientList() {
  const clients = await loadClients();
  return () => list('Moscheen', '#/moscheen/neu', 'Hinzufügen',
    clients.map(c => row('#/moscheen/' + c.id, c.name, c.slug, c.is_active ? '' : 'Ausgeschaltet', 'warn')), 'Noch keine Moschee angelegt.');
}

async function clientPage(id) {
  const isNew = id === 'neu';
  const c = isNew ? { location_id: 11007, weather_city: 'Duisburg,DE', is_active: 1 } : (await loadClients()).find(x => x.id === Number(id));
  if (!c) return notFound('#/moscheen', 'Diese Moschee gibt es nicht mehr.');
  return () => {
    view.innerHTML = `<a class="back" href="#/moscheen">Moscheen</a><div class="head"><h1>${isNew ? 'Neue Moschee' : esc(c.name)}</h1></div>
      <form><fieldset><legend>Anzeige</legend>
        <div class="field pair" style="gap:16px">${field('Titel oben', 'display_title_top', c.display_title_top, 'placeholder="Hacı Bayram Camii"')}${field('Titel unten', 'display_title_bottom', c.display_title_bottom, 'placeholder="Duisburg-Meiderich"')}</div>
        ${area('Lauftext', 'ticker_text', c.ticker_text, 'rows="3"')}
        ${area('Ankündigung', 'announcement_text', c.announcement_text, 'rows="3"')}
        ${check('Ankündigung anzeigen', 'announcement_active', c.announcement_active)}</fieldset>
      <fieldset><legend>Standort und Wetter</legend>
        ${field('Diyanet-Orts-ID', 'location_id', c.location_id, 'inputmode="numeric" pattern="[0-9]+" required', '11007 ist Duisburg')}
        ${field('Wetter-Ort', 'weather_city', c.weather_city, 'required')}
        ${field('Eigener OpenWeather-Key', 'weather_api_key', '', 'autocomplete="off" autocapitalize="none" spellcheck="false"', c.has_weather_api_key ? 'Ein Key ist gespeichert. Leer lassen, um ihn zu behalten.' : 'Ohne Eintrag gilt der Key des Servers.')}
        ${c.has_weather_api_key ? check('Gespeicherten Key löschen', 'clear_weather_api_key', false) : ''}</fieldset>
      <fieldset><legend>Verwaltung</legend>
        ${field('Name', 'name', c.name, 'required')}
        ${field('Kennung (Client-ID)', 'slug', c.slug, 'autocapitalize="none" spellcheck="false"', isNew ? 'Leer lassen, um sie aus dem Namen zu bilden.' : 'Steht auch auf dem Raspberry Pi. Eine Änderung trennt die Displays, bis sie dort angepasst ist.')}
        ${check('Display eingeschaltet', 'is_active', c.is_active)}</fieldset>
      <div class="save"><button class="main">Speichern</button></div></form>`;
    const form = view.querySelector('form');
    form.onsubmit = async event => {
      event.preventDefault();
      const body = Object.fromEntries(['display_title_top', 'display_title_bottom', 'ticker_text', 'announcement_text', 'location_id', 'weather_city', 'weather_api_key', 'name', 'slug'].map(k => [k, form[k].value]));
      for (const k of ['announcement_active', 'is_active', 'clear_weather_api_key']) body[k] = !!form[k]?.checked;
      const saved = await run(event.submitter, () => api('/clients' + (isNew ? '' : '/' + c.id), isNew ? 'POST' : 'PUT', body), 'Gespeichert');
      if (saved) go('#/moscheen');
    };
    if (isNew) return;
    const design = document.createElement('p');
    design.className = 'actions';
    design.style.marginBottom = '24px';
    design.innerHTML = `<a class="button" href="/panel/theme?client_id=${c.id}">Farben anpassen</a>`;
    form.before(design);
    removeButton('Moschee löschen', `„${c.name}“ mit allen Texten und Farben löschen?`, '/clients/' + c.id, '#/moscheen', 'Moschee gelöscht');
  };
}

/* Benutzer */
async function userList() {
  const users = await loadUsers();
  return () => list('Benutzer', '#/benutzer/neu', 'Hinzufügen', users.map(u => row('#/benutzer/' + u.id, u.email,
    u.role === 'super_admin' ? 'Alle Moscheen' : u.clients.map(c => c.name).join(', ') || 'Keine Moschee zugewiesen',
    u.is_active ? ROLES[u.role] : 'Gesperrt', u.is_active ? '' : 'bad')), 'Noch keine Benutzer.');
}

async function userPage(id) {
  const isNew = id === 'neu';
  const [clients, users] = await Promise.all([loadClients(), isNew ? [] : loadUsers()]);
  const u = isNew ? { role: 'client_admin', client_ids: [], is_active: 1 } : users.find(x => x.id === Number(id));
  if (!u) return notFound('#/benutzer', 'Diesen Benutzer gibt es nicht mehr.');
  return () => {
    view.innerHTML = `<a class="back" href="#/benutzer">Benutzer</a><div class="head"><h1 style="overflow-wrap:anywhere">${isNew ? 'Neuer Benutzer' : esc(u.email)}</h1></div>
      <form><fieldset><legend>Zugang</legend>
        ${field('E-Mail', 'email', u.email, 'type="email" autocomplete="off" autocapitalize="none" required')}
        ${u.id === me.id ? '' : field(isNew ? 'Passwort' : 'Neues Passwort', 'password', '', `type="password" autocomplete="new-password" minlength="8" ${isNew ? 'required' : ''}`, isNew ? 'Mindestens 8 Zeichen' : 'Leer lassen, um es zu behalten. Ein neues Passwort meldet den Benutzer überall ab.')}
        <label class="field"><span>Rolle</span><select name="role"><option value="client_admin">Verwalter, nur zugewiesene Moscheen</option><option value="super_admin">Super-Admin, darf alles</option></select></label>
        ${isNew ? '' : check('Zugang aktiv', 'is_active', u.is_active)}</fieldset>
      <fieldset id="assigned"><legend>Moscheen</legend><div>${clients.map(c => check(esc(c.name), 'client_ids', u.client_ids.includes(c.id), c.id)).join('') || '<p class="muted">Lege zuerst eine Moschee an.</p>'}</div></fieldset>
      <div class="save"><button class="main">Speichern</button></div></form>`;
    const form = view.querySelector('form');
    const syncRole = () => { $('assigned').hidden = form.role.value === 'super_admin'; };
    form.role.value = u.role;
    form.role.onchange = syncRole;
    syncRole();
    form.onsubmit = async event => {
      event.preventDefault();
      const body = { email: form.email.value.trim(), role: form.role.value, client_ids: [...form.querySelectorAll('[name=client_ids]:checked')].map(x => Number(x.value)) };
      if (form.password?.value) body.password = form.password.value;
      if (!isNew) body.is_active = form.is_active.checked;
      if (await run(event.submitter, () => api('/users' + (isNew ? '' : '/' + u.id), isNew ? 'POST' : 'PUT', body), 'Gespeichert')) go('#/benutzer');
    };
    if (!isNew && u.id === me.id) view.append(passwordSection(me));
    if (!isNew && u.id !== me.id) removeButton('Benutzer löschen', `${u.email} löschen?`, '/users/' + u.id, '#/benutzer', 'Benutzer gelöscht');
  };
}

/* Geräte und Fernupdate */
const newer = (a, b) => {
  const [x, y] = [a, b].map(v => String(v || '0.0.0').split('.').map(Number));
  return (x[0] - y[0] || x[1] - y[1] || x[2] - y[2]) > 0;
};
function ago(iso) {
  const minutes = Math.max(0, Math.round((Date.now() - Date.parse(iso)) / 60000));
  if (minutes < 2) return 'gerade eben';
  if (minutes < 120) return `vor ${minutes} Minuten`;
  return minutes < 2880 ? `vor ${Math.round(minutes / 60)} Stunden` : `vor ${Math.round(minutes / 1440)} Tagen`;
}
const offline = d => Date.now() - Date.parse(d.last_seen) > 45 * 60000;
function deviceState(d) {
  if (!d.approved) return ['Bestätigen', 'warn'];
  if (offline(d)) return ['Kein Kontakt', 'bad'];
  if (d.target_version) return ['Update geplant', 'warn'];
  if (d.status === 'failed') return ['Update fehlgeschlagen', 'bad'];
  return ['Läuft', 'ok'];
}

async function deviceList() {
  const { devices, latest_version: latest } = await loadDevices();
  return () => {
    list('Geräte', '', '', devices.map(d => row('#/geraete/' + d.id, d.name, `${d.client_name || d.client_slug}, Version ${d.version}`, ...deviceState(d))),
      'Noch kein Gerät. Ein Raspberry Pi meldet sich nach dem Kiosk-Setup von selbst.');
    const due = devices.filter(d => d.approved && latest && newer(latest, d.version) && d.target_version !== latest);
    const box = document.createElement('div');
    box.className = 'note';
    box.style.marginBottom = '20px';
    box.innerHTML = latest ? `<p>Neueste Version: <b>${esc(latest)}</b></p>` : '<p>Noch keine signierte Version veröffentlicht.</p>';
    if (due.length) {
      box.innerHTML += `<p class="muted small">Teste sie zuerst auf einem Gerät. Tippe es dafür unten an.</p><p class="actions" style="margin-top:12px"><button type="button">Auf ${due.length === 1 ? 'einem Gerät' : `allen ${due.length} Geräten`} heute Nacht installieren</button></p>`;
      box.querySelector('button').onclick = async event => {
        if (!confirm(`Version ${latest} auf ${due.length} ${due.length === 1 ? 'Gerät' : 'Geräten'} heute Nacht installieren?`)) return;
        if (await run(event.target, async () => { for (const d of due) await api('/devices/' + d.id, 'PUT', { target_version: latest, install_now: false }); }, 'Update freigegeben')) route();
      };
    }
    if (devices.length) view.querySelector('.rows').before(box);
  };
}

async function devicePage(id) {
  const { devices, latest_version: latest } = await loadDevices();
  const d = devices.find(x => x.id === Number(id));
  if (!d) return notFound('#/geraete', 'Dieses Gerät gibt es nicht mehr.');
  return () => {
    const update = (body, text) => async event => { if (await run(event.target, () => api('/devices/' + d.id, 'PUT', body), text)) route(); };
    const [state] = deviceState(d);
    view.innerHTML = `<a class="back" href="#/geraete">Geräte</a><div class="head"><h1>${esc(d.name)}</h1></div>
      <dl class="facts"><dt>Status</dt><dd>${esc(state)}</dd><dt>Moschee</dt><dd>${esc(d.client_name || d.client_slug)}</dd><dt>Version</dt><dd>${esc(d.version)}</dd><dt>Kontakt</dt><dd>${ago(d.last_seen)}</dd><dt>Gerätecode</dt><dd>${esc(d.code)}</dd></dl>
      ${d.message ? `<p class="note ${d.status === 'failed' ? 'bad' : ''}" style="margin-bottom:24px">${esc(d.message)}</p>` : ''}<div class="actions" id="todo" style="margin-bottom:28px"></div>`;
    const button = (label, action, main) => {
      const b = document.createElement('button');
      b.type = 'button'; b.textContent = label; b.onclick = action;
      if (main) b.className = 'main';
      $('todo').append(b);
    };
    if (!d.approved) {
      $('todo').insertAdjacentHTML('beforebegin', '<p style="margin-bottom:16px">Vergleiche den Gerätecode mit dem auf dem Raspberry Pi. Erst danach nimmt das Gerät an Updates teil.</p>');
      button('Gerät bestätigen', update({ approved: true }, 'Gerät bestätigt'), true);
    } else if (d.target_version) {
      $('todo').insertAdjacentHTML('beforebegin', `<p style="margin-bottom:16px">Version ${esc(d.target_version)} wird ${d.install_now ? 'beim nächsten Kontakt, spätestens in etwa 10 Minuten,' : 'heute Nacht zwischen 2 und 3 Uhr'} installiert.</p>`);
      if (!d.install_now) button('Jetzt installieren', update({ target_version: d.target_version, install_now: true }, 'Update startet gleich'), true);
      button('Update abbrechen', update({ target_version: null }, 'Update abgebrochen'));
    } else if (latest && newer(latest, d.version)) {
      button(`${latest} heute Nacht installieren`, update({ target_version: latest, install_now: false }, 'Update freigegeben'), true);
      button('Jetzt installieren', update({ target_version: latest, install_now: true }, 'Update startet gleich'));
    } else $('todo').remove();
    view.insertAdjacentHTML('beforeend', `<form>${field('Name', 'name', d.name, 'required maxlength="80"')}<div class="actions"><button>Name speichern</button></div></form>`);
    view.querySelector('form').onsubmit = event => { event.preventDefault(); update({ name: event.target.name.value }, 'Gespeichert')({ target: event.submitter }); };
    removeButton('Gerät entfernen', `„${d.name}“ aus der Liste entfernen? Läuft es noch, meldet es sich erneut an.`, '/devices/' + d.id, '#/geraete', 'Gerät entfernt');
  };
}
