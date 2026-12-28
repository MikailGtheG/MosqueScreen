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
    <section class="images" id="images"></section>
    <form><fieldset><legend>Ankündigung</legend>
      <label class="field"><span>Text</span><textarea name="announcement_text" rows="4" placeholder="Zum Beispiel: Freitagsgebet 13:30 Uhr">${esc(c.announcement_text)}</textarea></label>
      ${check('Auf dem Display anzeigen', 'announcement_active', c.announcement_active)}</fieldset>
    <fieldset><legend>Lauftext</legend><label class="field"><span>Text am unteren Rand</span><textarea name="ticker_text" rows="4">${esc(c.ticker_text)}</textarea></label></fieldset>
    <fieldset><legend>Titel</legend><div class="field pair" style="gap:16px">${field('Obere Zeile', 'display_title_top', c.display_title_top)}${field('Untere Zeile', 'display_title_bottom', c.display_title_bottom)}</div>
      <div class="actions"><a class="button" href="/panel/theme?client_id=${id}">Farben anpassen</a></div></fieldset>
    <div class="save"><button class="main" disabled>Gespeichert</button></div></form>`;
  renderImages(c);
  const form = view.querySelector('.images ~ form');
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

// Bilder im Vollbild. Jede Änderung hier gilt sofort, ohne Speichern.
function renderImages(content) {
  const box = $('images');
  const live = 'Gleich auf dem Display zu sehen.';
  const status = image => image.active && image.expired ? 'Endzeit erreicht, wird nicht mehr angezeigt' : '';
  box.innerHTML = `<h2>Bilder im Vollbild</h2>
    <p class="muted">Für Cenaze, Mevlüt oder Veranstaltungen. Angehakte Bilder erscheinen statt der Gebetszeiten, mehrere im Wechsel. Am besten passt Querformat 16:9.</p>
    <ul>${content.images.map(image => `<li data-id="${image.id}"><img src="/api/display/${encodeURIComponent(content.slug)}/image/${image.hash}" alt="Hochgeladenes Bild" loading="lazy">
      <div>${check('Anzeigen', 'active', image.active && !image.expired)}
      <label class="field"><span>Automatisch ausblenden am</span><input type="datetime-local" name="until" value="${image.until_local}"><small>${status(image) || 'Leer lassen, um es selbst abzuhaken.'}</small></label>
      <button type="button" class="danger">Löschen</button></div></li>`).join('')}</ul>
    ${content.images.length ? check('Im Wechsel mit den Gebetszeiten zeigen', 'mix', content.images_mix) : ''}
    <label class="button upload"><input type="file" accept="image/*"><span>Bild hochladen</span></label>`;
  const send = async (action, message) => {
    const result = await run(null, action, message);
    renderImages(result ? { ...content, ...(result.content || { images: result.images }) } : content);
  };
  box.querySelectorAll('li').forEach(row => {
    const id = row.dataset.id;
    const active = row.querySelector('[name=active]');
    active.onchange = () => send(() => api('/images/' + id, 'PUT', { active: active.checked }), live);
    // Erst beim Verlassen des Feldes, sonst würde schon eine halb getippte Jahreszahl gespeichert.
    row.querySelector('[name=until]').onblur = event => {
      const { value, defaultValue } = event.target;
      if (value !== defaultValue) send(() => api('/images/' + id, 'PUT', { until_local: value }), 'Endzeit gespeichert');
    };
    row.querySelector('button').onclick = () => { if (confirm('Dieses Bild löschen?')) send(() => api('/images/' + id, 'DELETE'), 'Bild gelöscht'); };
  });
  const mix = box.querySelector('[name=mix]');
  if (mix) mix.onchange = () => send(() => api('/my-client-content', 'PUT', { client_id: content.client_id, images_mix: mix.checked }), live);
  box.querySelector('.upload input').onchange = event => {
    const file = event.target.files[0];
    if (!file) return;
    box.querySelector('.upload span').textContent = 'Wird hochgeladen …';
    event.target.disabled = true;
    send(async () => api(`/clients/${content.client_id}/images`, 'POST', await shrink(file)), 'Hochgeladen. Zum Zeigen anhaken.');
  };
}
