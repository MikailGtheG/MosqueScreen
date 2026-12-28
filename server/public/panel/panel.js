'use strict';
const view = $('view');
const TABS = ['texte', 'bilder', 'aussehen'];
let clients = [];
let me = null;

async function openApp(user) {
  $('mark').innerHTML = STAR;
  document.body.classList.add('has-nav');
  me = user;
  try { clients = (await api('/my-client')).clients; }
  catch (error) { view.innerHTML = `<p class="note bad">${esc(error.message)}</p>`; return; }
  if (!clients.length) {
    document.body.classList.remove('has-nav');
    document.querySelector('.nav').hidden = true;
    view.innerHTML = '<p class="empty">Dir ist noch keine Moschee zugewiesen. Bitte wende dich an den Super-Admin.</p>';
    view.append(passwordSection(me));
    return;
  }
  let wanted = Number(new URLSearchParams(location.search).get('client_id'));
  try { wanted ||= Number(localStorage.getItem('MD_LAST_CLIENT')); } catch { /* ohne Speicher weiter */ }
  await edit((clients.find(c => c.id === wanted) || clients[0]).id);
}
$('logout').onclick = logout;

// Reiter wechseln nur die Ansicht. Ungespeicherter Text bleibt dabei stehen.
function showTab() {
  const tab = TABS.find(name => location.hash === '#' + name) || TABS[0];
  for (const section of view.querySelectorAll('[data-tab]')) section.hidden = section.dataset.tab !== tab;
  for (const link of document.querySelectorAll('.nav a')) {
    if (link.hash === '#' + tab) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current');
  }
  scrollTo(0, 0);
}
addEventListener('hashchange', showTab);

async function edit(id) {
  let c;
  try { c = (await api('/my-client-content?client_id=' + id)).content; }
  catch (error) { toast(error.message, true); return; }
  try { localStorage.setItem('MD_LAST_CLIENT', id); } catch { /* ohne Speicher weiter */ }
  // Wer nur eine Moschee verwaltet, sieht ihren Namen in der Kopfzeile statt einer Auswahl.
  if (clients.length === 1) document.querySelector('.bar strong').textContent = c.name;
  const save = '<div class="save"><button class="main" disabled>Gespeichert</button></div>';
  view.innerHTML = `${me.role === 'super_admin' ? `<a class="back" href="/admin#/moscheen/${id}">Verwaltung</a>` : ''}
    ${clients.length > 1 ? `<label class="field mosque"><span>Moschee</span><select id="clientSelect">${clients.map(x => `<option value="${x.id}" ${x.id === id ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}</select></label>` : ''}
    <section data-tab="texte"><form>
      <fieldset><legend>Ankündigung</legend>
        <label class="field"><textarea name="announcement_text" rows="4" aria-label="Ankündigung" placeholder="Zum Beispiel: Freitagsgebet 13:30 Uhr">${esc(c.announcement_text)}</textarea><small>Steht rechts neben den Gebetszeiten.</small></label>
        ${toggle('Ankündigung anzeigen', 'announcement_active', c.announcement_active)}</fieldset>
      <fieldset><legend>Lauftext</legend>
        <label class="field"><textarea name="ticker_text" rows="4" aria-label="Lauftext">${esc(c.ticker_text)}</textarea><small>Läuft unten durch das Bild.</small></label></fieldset>
      ${save}</form></section>
    <section data-tab="bilder" id="images"></section>
    <section data-tab="aussehen"><form>
      <fieldset><legend>Name der Moschee</legend>${field('Obere Zeile', 'display_title_top', c.display_title_top)}${field('Untere Zeile', 'display_title_bottom', c.display_title_bottom)}</fieldset>
      <fieldset><legend>Farben</legend><div class="actions"><a class="button" href="/panel/theme?client_id=${id}">Farben anpassen</a></div></fieldset>
      ${save}</form></section>`;
  const dirty = [...view.querySelectorAll('form')].map(form => bindForm(form, id));
  const changed = () => dirty.some(check => check());
  window.onbeforeunload = event => { if (session.token && changed()) event.preventDefault(); };
  view.querySelector('[data-tab=aussehen]').append(passwordSection(me));
  renderImages(c);
  showTab();
  const select = $('clientSelect');
  if (select) select.onchange = () => {
    if (changed() && !confirm('Änderungen verwerfen?')) { select.value = id; return; }
    edit(Number(select.value));
  };
}

// Speichert die Felder eines Formulars. Gibt zurück, ob es ungespeicherte Änderungen hat.
function bindForm(form, id) {
  const button = form.querySelector('.save button');
  const values = () => Object.fromEntries([...form.elements].filter(el => el.name).map(el => [el.name, el.type === 'checkbox' ? el.checked : el.value]));
  let saved = JSON.stringify(values());
  const changed = () => form.isConnected && JSON.stringify(values()) !== saved;
  const refresh = () => { button.disabled = !changed(); button.textContent = changed() ? 'Speichern' : 'Gespeichert'; };
  form.addEventListener('input', refresh);
  form.onsubmit = async event => {
    event.preventDefault();
    const now = values();
    if (await run(button, () => api('/my-client-content', 'PUT', { client_id: id, ...now }), 'Gespeichert. Gleich auf dem Display zu sehen.')) saved = JSON.stringify(now);
    refresh();
  };
  return changed;
}

// Verkleinert ein Foto im Browser auf unter 950 KB, denn nginx nimmt ohne weitere Einstellung nur 1 MB an.
async function shrink(file) {
  const img = new Image();
  img.src = URL.createObjectURL(file);
  try { await img.decode(); }
  catch { throw new Error('Diese Datei lässt sich nicht als Bild öffnen. Bitte JPG oder PNG verwenden, bei einem PDF einen Screenshot machen.'); }
  finally { URL.revokeObjectURL(img.src); }
  for (const [edge, quality] of [[3840, 0.85], [2560, 0.85], [1920, 0.85], [1920, 0.7], [1280, 0.7]]) {
    const scale = Math.min(1, edge / Math.max(img.naturalWidth, img.naturalHeight));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
    canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
    const context = canvas.getContext('2d');
    context.fillStyle = '#fff'; // durchsichtige Bereiche in PNG-Dateien
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(img, 0, 0, canvas.width, canvas.height);
    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
    if (blob && blob.size < 950_000) return blob;
  }
  throw new Error('Das Bild lässt sich nicht klein genug speichern.');
}

// Auswahl, wie lange ein Bild zu sehen ist, als Text für den Server ("2026-12-29T18:00").
const localTime = date => new Date(date - date.getTimezoneOffset() * 60_000).toISOString().slice(0, 16);
function endTime(choice) {
  const date = new Date();
  if (choice === '2h') date.setHours(date.getHours() + 2);
  if (choice === 'heute') date.setHours(23, 59);
  if (choice === 'morgen') { date.setDate(date.getDate() + 1); date.setHours(23, 59); }
  return choice === '' ? '' : localTime(date);
}

function imageRow(image, slug) {
  const on = image.active && !image.expired;
  const until = image.until && new Date(image.until).toLocaleString('de-DE', { weekday: 'short', day: 'numeric', month: 'numeric', hour: '2-digit', minute: '2-digit' });
  return `<li data-id="${image.id}"><img src="/api/display/${encodeURIComponent(slug)}/image/${image.hash}" alt="Hochgeladenes Bild" loading="lazy">
    <div>${toggle('Anzeigen', 'active', on)}
    ${on ? `<label class="field"><span>Wie lange?</span><select name="until">${until ? `<option value="keep" selected>Bis ${until} Uhr</option>` : ''}
      <option value="">Bis ich es ausschalte</option><option value="2h">Noch 2 Stunden</option><option value="heute">Bis heute Abend</option><option value="morgen">Bis morgen Abend</option><option value="eigene">Andere Zeit …</option></select></label>
      <label class="field" hidden><span>Ausblenden am</span><input type="datetime-local" name="custom" min="${localTime(new Date())}"></label>
      <button type="button" class="apply" hidden>Zeit übernehmen</button>`
    : '<button type="button" class="danger">Löschen</button>'}</div></li>`;
}

// Bilder im Vollbild. Jede Änderung hier gilt sofort, ohne Speichern.
function renderImages(content) {
  const box = $('images');
  const live = 'Gleich auf dem Display zu sehen.';
  const shown = content.images.filter(image => image.active && !image.expired).length;
  box.innerHTML = `<h1>Bilder</h1>
    <p class="muted">${shown ? (content.images_mix ? 'Das Display wechselt zwischen Bild und Gebetszeiten.' : 'Das Display zeigt gerade ' + (shown > 1 ? shown + ' Bilder im Wechsel' : 'ein Bild') + ' statt der Gebetszeiten.') : 'Ein eingeschaltetes Bild füllt den ganzen Bildschirm, zum Beispiel für Cenaze oder Mevlüt.'}</p>
    <label class="button main upload"><input type="file" accept="image/*"><span>Bild hochladen</span></label>
    <ul>${content.images.map(image => imageRow(image, content.slug)).join('')}</ul>
    ${shown ? toggle('Gebetszeiten zwischendurch zeigen', 'mix', content.images_mix) : ''}`;
  const send = async (action, message) => {
    const result = await run(null, action, message);
    renderImages(result ? { ...content, ...(result.content || { images: result.images }) } : content);
  };
  box.querySelectorAll('li').forEach(row => {
    const change = (body, message) => send(() => api('/images/' + row.dataset.id, 'PUT', body), message);
    const part = selector => row.querySelector(selector);
    part('[name=active]').onchange = event => change({ active: event.target.checked }, live);
    if (part('.danger')) part('.danger').onclick = () => { if (confirm('Dieses Bild löschen?')) send(() => api('/images/' + row.dataset.id, 'DELETE'), 'Bild gelöscht'); };
    if (!part('[name=until]')) return;
    part('[name=until]').onchange = event => {
      const own = event.target.value === 'eigene';
      part('[name=custom]').parentElement.hidden = part('.apply').hidden = !own;
      if (!own && event.target.value !== 'keep') change({ until_local: endTime(event.target.value) }, 'Übernommen');
    };
    part('.apply').onclick = () => {
      if (part('[name=custom]').value) change({ until_local: part('[name=custom]').value }, 'Übernommen'); else toast('Bitte Datum und Uhrzeit wählen.', true);
    };
  });
  const mix = box.querySelector('[name=mix]');
  if (mix) mix.onchange = () => send(() => api('/my-client-content', 'PUT', { client_id: content.client_id, images_mix: mix.checked }), live);
  box.querySelector('.upload input').onchange = event => {
    const file = event.target.files[0];
    if (!file) return;
    box.querySelector('.upload span').textContent = 'Wird hochgeladen …';
    event.target.disabled = true;
    send(async () => api(`/clients/${content.client_id}/images`, 'POST', await shrink(file)), 'Hochgeladen. Jetzt „Anzeigen“ einschalten.');
  };
}
