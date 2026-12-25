'use strict';
const view = $('view');
const theme = window.MosqueTheme;
const GROUPS = [
  ['Hintergrund', { '--color-bg-deep': 'Grundfarbe', '--color-bg-soft': 'Verlauf', '--theme-bg-glow-start': 'Lichtschein oben', '--theme-bg-glow-end': 'Lichtschein unten' }],
  ['Schrift', { '--color-text-main': 'Hauptschrift', '--color-text-muted': 'Nebenschrift', '--weather-desc-color': 'Wetterbeschreibung' }],
  ['Gebetszeiten', { '--prayer-card-start': 'Karte oben', '--prayer-card-end': 'Karte unten', '--color-accent-orange': 'Countdown' }],
  ['Felder und Rahmen', { '--color-bg-panel': 'Feldfläche', '--color-border-main': 'Rahmen', '--color-border-glow': 'Rahmenleuchten' }],
  ['Lauftext', { '--ticker-bg-start': 'Links', '--ticker-bg-mid': 'Mitte', '--ticker-bg-end': 'Rechts' }],
];
// Alles, was oben nicht eingeordnet ist, landet hier und geht so nie verloren.
const known = new Set(GROUPS.flatMap(([, fields]) => Object.keys(fields)));
GROUPS.push(['Weitere Akzente', Object.fromEntries(theme.THEME_FIELDS.filter(f => !known.has(f.key)).map(f => [f.key, f.label]))]);

$('logout').onclick = logout;

async function openApp(user) {
  $('mark').innerHTML = STAR;
  const id = Number(new URLSearchParams(location.search).get('client_id'));
  const back = user.role === 'super_admin' ? '/admin#/moscheen/' + id : '/panel';
  let data;
  try {
    if (!id) throw new Error('Es ist keine Moschee ausgewählt.');
    data = await api(`/clients/${id}/theme`);
  } catch (error) {
    if (session.token) view.innerHTML = `<a class="back" href="/panel">Anzeige bearbeiten</a><p class="note bad">${esc(error.message)}</p>`;
    return;
  }
  const c = data.client;
  view.innerHTML = `<a class="back" href="${back}">${user.role === 'super_admin' ? 'Moschee' : 'Anzeige bearbeiten'}</a>
    <div class="head"><h1>${esc(c.name)}</h1></div>
    <div class="preview" aria-hidden="true"><div class="preview-top"><b>${esc(c.display_title_top || c.name)}</b><span>25 Aralık</span></div>
      <div class="preview-mid"><div class="preview-card"><span>Akşam</span><b>16:35</b></div><div class="preview-side"><b>01:34:59</b><span class="preview-weather">5°C Sis</span></div></div>
      <div class="preview-ticker">Lauftext</div></div>
    <form>${GROUPS.map(([title, fields]) => `<fieldset><legend>${title}</legend><div class="colors">${Object.entries(fields).map(([key, label]) =>
    `<label class="color"><span>${esc(label)}</span><input type="color" name="${key}"></label>`).join('')}</div></fieldset>`).join('')}
    <details><summary>Farben kopieren oder einfügen</summary>
      <label class="field"><span>Farbcode</span><textarea id="json" rows="6" spellcheck="false" autocapitalize="none"></textarea><small>Kopiere den Text, um die Farben in eine andere Moschee zu übernehmen.</small></label>
      <div class="actions" style="margin-top:12px"><button type="button" id="paste">Farbcode anwenden</button></div></details>
    <div class="save"><button class="main" disabled>Gespeichert</button></div></form>
    <div class="remove"><button type="button" class="danger" id="reset">Standardfarben wiederherstellen</button></div>`;

  const form = view.querySelector('form');
  const save = form.querySelector('.save button');
  const inputs = [...form.querySelectorAll('input[type=color]')];
  const values = () => Object.fromEntries(inputs.map(i => [i.name, i.value.toUpperCase()]));
  const fill = colors => {
    const all = { ...theme.DEFAULT_THEME, ...theme.sanitizeTheme(colors) };
    inputs.forEach(i => { i.value = all[i.name].toLowerCase(); });
  };
  let saved = '';
  const changed = () => JSON.stringify(values()) !== saved;
  const refresh = () => {
    theme.applyTheme(values());
    if (document.activeElement !== $('json')) $('json').value = JSON.stringify(values(), null, 2);
    save.disabled = !changed();
    save.textContent = changed() ? 'Speichern' : 'Gespeichert';
  };
  fill(data.theme);
  saved = JSON.stringify(values());
  refresh();

  inputs.forEach(i => i.addEventListener('input', refresh));
  window.onbeforeunload = event => { if (session.token && changed()) event.preventDefault(); };
  form.onsubmit = async event => {
    event.preventDefault();
    const now = values();
    if (await run(save, () => api(`/clients/${id}/theme`, 'PUT', { theme: now }), 'Gespeichert. Gleich auf dem Display zu sehen.')) saved = JSON.stringify(now);
    refresh();
  };
  $('paste').onclick = () => {
    let colors = {};
    try { colors = theme.sanitizeTheme(JSON.parse($('json').value)); } catch { /* unten gemeldet */ }
    if (!Object.keys(colors).length) { toast('Das ist kein gültiger Farbcode.', true); return; }
    fill(colors);
    refresh();
    toast('Übernommen. Zum Anzeigen auf dem Display noch speichern.');
  };
  $('reset').onclick = async event => {
    if (!confirm('Eigene Farben löschen und die Standardfarben anzeigen?')) return;
    if (await run(event.target, () => api(`/clients/${id}/theme`, 'DELETE'), 'Standardfarben wiederhergestellt')) {
      fill({});
      saved = JSON.stringify(values());
      refresh();
    }
  };
}
