'use strict';
// Gemeinsame Helfer für Super-Admin und Panel.
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const STAR = '<svg class="star" viewBox="-5 -5 110 110" aria-hidden="true"><polygon points="50,0 62,12 88,12 88,38 100,50 88,62 88,88 62,88 50,100 38,88 12,88 12,62 0,50 12,38 12,12 38,12" fill="none" stroke="#facc15" stroke-width="7" stroke-linejoin="round"/></svg>';

// Admin und Panel teilen sich eine Anmeldung. MD_PANEL_TOKEN stammt aus älteren Versionen.
const session = {
  get token() { return localStorage.getItem('MD_TOKEN') || localStorage.getItem('MD_PANEL_TOKEN') || ''; },
  set token(value) {
    localStorage.removeItem('MD_PANEL_TOKEN');
    if (value) localStorage.setItem('MD_TOKEN', value); else localStorage.removeItem('MD_TOKEN');
  },
};

async function api(path, method = 'GET', body) {
  let res;
  try {
    res = await fetch('/api' + path, {
      method, body: body === undefined || body instanceof Blob ? body : JSON.stringify(body),
      headers: { 'Content-Type': body instanceof Blob ? body.type : 'application/json', ...(session.token ? { Authorization: 'Bearer ' + session.token } : {}) },
    });
  } catch { throw new Error('Keine Verbindung zum Server.'); }
  const data = await res.json().catch(() => ({}));
  if (res.status === 401 && session.token && path !== '/auth/login') {
    session.token = '';
    showLogin('Deine Anmeldung ist abgelaufen. Bitte melde dich neu an.');
  }
  if (!res.ok) throw new Error(data.message || (res.status === 403 ? 'Dafür fehlt dir die Berechtigung.' : 'Das hat nicht geklappt (Fehler ' + res.status + ').'));
  return data;
}

let toastTimer;
function toast(text, bad = false) {
  const el = $('toast');
  clearTimeout(toastTimer);
  el.textContent = text;
  el.classList.toggle('bad', bad);
  el.hidden = false;
  toastTimer = setTimeout(() => { el.hidden = true; }, bad ? 7000 : 2500);
}

// Führt eine Aktion aus, sperrt solange die Schaltfläche und meldet das Ergebnis.
async function run(button, action, success) {
  if (button) button.disabled = true;
  try {
    const result = await action();
    if (success) toast(success);
    return result ?? true;
  } catch (error) { toast(error.message, true); return null; }
  finally { if (button) button.disabled = false; }
}

function field(label, name, value = '', attrs = '', hint = '') {
  return `<label class="field"><span>${label}</span><input name="${name}" value="${esc(value)}" ${attrs}>${hint ? `<small>${hint}</small>` : ''}</label>`;
}
function area(label, name, value = '', attrs = '') {
  return `<label class="field"><span>${label}</span><textarea name="${name}" ${attrs}>${esc(value)}</textarea></label>`;
}
function check(label, name, checked, value = '1') {
  return `<label class="check"><input type="checkbox" name="${name}" value="${esc(value)}" ${checked ? 'checked' : ''}><span>${label}</span></label>`;
}

// Wie check(), aber als Schalter für Dinge, die das Display ein- oder ausblendet.
function toggle(label, name, checked) { return check(label, name, checked).replace('class="check"', 'class="check switch"'); }

function showLogin(message = '') {
  $('app').hidden = true;
  $('login').hidden = false;
  document.body.classList.remove('has-nav');
  $('login').innerHTML = `${STAR}<div><h1>${esc(document.body.dataset.title)}</h1><p class="muted">${esc(document.body.dataset.subtitle)}</p></div>
    ${message ? `<p class="note">${esc(message)}</p>` : ''}
    <form>${field('E-Mail', 'email', '', 'type="email" autocomplete="username" autocapitalize="none" spellcheck="false" required')}
    <label class="field"><span>Passwort</span><input name="password" type="password" autocomplete="current-password" required></label>
    <label class="check"><input type="checkbox" id="showPassword"><span>Passwort anzeigen</span></label>
    <p class="note bad" id="loginError" role="alert" hidden></p><button class="main">Anmelden</button></form>`;
  const form = $('login').querySelector('form');
  $('showPassword').onchange = e => { form.password.type = e.target.checked ? 'text' : 'password'; };
  form.onsubmit = async event => {
    event.preventDefault();
    const button = form.querySelector('button');
    button.disabled = true;
    $('loginError').hidden = true;
    try {
      const data = await api('/auth/login', 'POST', { email: form.email.value.trim(), password: form.password.value });
      session.token = data.token;
      await start();
    } catch (error) {
      $('loginError').textContent = error.message;
      $('loginError').hidden = false;
    } finally { button.disabled = false; }
  };
}

// Eigenes Passwort ändern, als aufklappbarer Bereich am Ende einer Seite
function passwordSection(user) {
  const box = document.createElement('details');
  box.className = 'remove';
  box.innerHTML = `<summary>Mein Passwort ändern</summary><form style="gap:16px"><input name="username" type="email" value="${esc(user.email)}" autocomplete="username" hidden>
    <label class="field"><span>Bisheriges Passwort</span><input name="current" type="password" autocomplete="current-password" required></label>
    <label class="field"><span>Neues Passwort</span><input name="next" type="password" autocomplete="new-password" minlength="8" required><small>Mindestens 8 Zeichen. Auf anderen Geräten wirst du abgemeldet.</small></label>
    <div class="actions"><button>Passwort ändern</button></div></form>`;
  const form = box.querySelector('form');
  form.onsubmit = async event => {
    event.preventDefault();
    if (await run(event.submitter, () => api('/me/password', 'PUT', { current_password: form.current.value, new_password: form.next.value }), 'Passwort geändert')) {
      form.reset();
      box.open = false;
    }
  };
  return box;
}

async function logout() {
  try { await api('/auth/logout', 'POST'); } catch { /* Sitzung war schon beendet */ }
  session.token = '';
  location.hash = '';
  showLogin();
}

// Prüft die Anmeldung und startet die Seite über openApp(user).
async function start() {
  if (!session.token) return showLogin();
  let user;
  try { user = (await api('/me')).user; }
  catch (error) { if (session.token) showLogin(error.message); return; }
  $('login').hidden = true;
  $('app').hidden = false;
  await openApp(user);
}
document.addEventListener('DOMContentLoaded', start);
