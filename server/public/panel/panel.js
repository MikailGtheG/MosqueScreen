'use strict';
const view = $('view');
const FIELDS = ['announcement_text', 'ticker_text', 'display_title_top', 'display_title_bottom'];
let clients = [];
let me = null;

async function openApp(user) {
  $('mark').innerHTML = STAR;
  me = user;
  try { clients = (await api('/my-client')).clients; }
  catch (error) { view.innerHTML = `<p class="note bad">${esc(error.message)}</p>`; return; }
  if (!clients.length) {
    view.innerHTML = '<p class="empty">Dir ist noch keine Moschee zugewiesen. Bitte wende dich an den Super-Admin.</p>';
    view.append(passwordSection(me));
    return;
  }
  let last = 0;
  try { last = Number(localStorage.getItem('MD_LAST_CLIENT')); } catch { /* ohne Speicher weiter */ }
  await edit((clients.find(c => c.id === last) || clients[0]).id);
}
$('logout').onclick = logout;

async function edit(id) {
  let c;
  try { c = (await api('/my-client-content?client_id=' + id)).content; }
  catch (error) { toast(error.message, true); return; }
  try { localStorage.setItem('MD_LAST_CLIENT', id); } catch { /* ohne Speicher weiter */ }
  view.innerHTML = `${me.role === 'super_admin' ? '<a class="back" href="/admin">Verwaltung</a>' : ''}
    ${clients.length > 1 ? `<label class="field" style="margin-bottom:28px"><span>Moschee</span><select id="clientSelect">${clients.map(x => `<option value="${x.id}" ${x.id === id ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}</select></label>` : `<div class="head"><h1>${esc(c.name)}</h1></div>`}
    <form><fieldset><legend>Ankündigung</legend>
      <label class="field"><span>Text</span><textarea name="announcement_text" rows="4" placeholder="Zum Beispiel: Freitagsgebet 13:30 Uhr">${esc(c.announcement_text)}</textarea></label>
      ${check('Auf dem Display anzeigen', 'announcement_active', c.announcement_active)}</fieldset>
    <fieldset><legend>Lauftext</legend><label class="field"><span>Text am unteren Rand</span><textarea name="ticker_text" rows="4">${esc(c.ticker_text)}</textarea></label></fieldset>
    <fieldset><legend>Titel</legend><div class="field pair" style="gap:16px">${field('Obere Zeile', 'display_title_top', c.display_title_top)}${field('Untere Zeile', 'display_title_bottom', c.display_title_bottom)}</div>
      <div class="actions"><a class="button" href="/panel/theme?client_id=${id}">Farben anpassen</a></div></fieldset>
    <div class="save"><button class="main" disabled>Gespeichert</button></div></form>`;
  const form = view.querySelector('form');
  const save = form.querySelector('.save button');
  const values = () => ({ ...Object.fromEntries(FIELDS.map(k => [k, form[k].value])), announcement_active: form.announcement_active.checked });
  let saved = JSON.stringify(values());
  const changed = () => JSON.stringify(values()) !== saved;
  const refresh = () => { save.disabled = !changed(); save.textContent = changed() ? 'Speichern' : 'Gespeichert'; };
  form.addEventListener('input', refresh);
  window.onbeforeunload = event => { if (session.token && form.isConnected && changed()) event.preventDefault(); };
  form.onsubmit = async event => {
    event.preventDefault();
    const now = values();
    if (await run(save, () => api('/my-client-content', 'PUT', { client_id: id, ...now }), 'Gespeichert. Gleich auf dem Display zu sehen.')) saved = JSON.stringify(now);
    refresh();
  };
  view.append(passwordSection(me));
  const select = $('clientSelect');
  if (select) select.onchange = () => {
    if (changed() && !confirm('Änderungen verwerfen?')) { select.value = id; return; }
    edit(Number(select.value));
  };
}
