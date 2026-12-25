(function () {
  'use strict';

  const $ = id => document.getElementById(id);
  const params = new URLSearchParams(location.search);
  const clientId = Number(params.get('client_id') || params.get('clientId') || 0);
  const token = localStorage.getItem('MD_TOKEN') || localStorage.getItem('MD_PANEL_TOKEN') || '';
  let currentTheme = {};
  let saveTimer = null;
  let flashTimer = null;

  function flash(message, kind) {
    clearTimeout(flashTimer);
    const el = $('theme-status');
    el.textContent = message;
    el.dataset.kind = kind || 'ok';
    el.hidden = false;
    flashTimer = setTimeout(() => { el.hidden = true; }, 2600);
  }

  async function api(path, options = {}) {
    const res = await fetch('/api' + path, {
      ...options,
      headers: {
        'Content-Type': 'application/json',
        ...(token ? { Authorization: 'Bearer ' + token } : {}),
        ...(options.headers || {})
      }
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.message || data.error || 'Fehler');
    return data;
  }

  function mergedTheme(theme) {
    return Object.assign({}, window.MosqueTheme.DEFAULT_THEME, window.MosqueTheme.sanitizeTheme(theme || {}));
  }

  function getInputsTheme() {
    const out = {};
    document.querySelectorAll('[data-theme-var]').forEach(input => { out[input.dataset.themeVar] = input.value; });
    return window.MosqueTheme.sanitizeTheme(out);
  }

  function setInputs(theme) {
    const merged = mergedTheme(theme);
    document.querySelectorAll('[data-theme-var]').forEach(input => { input.value = merged[input.dataset.themeVar] || '#000000'; });
    currentTheme = window.MosqueTheme.sanitizeTheme(merged);
    updateExportBox();
  }

  function updateExportBox() {
    $('theme-json').value = JSON.stringify(getInputsTheme(), null, 2);
  }

  function buildForm() {
    const form = $('theme-form');
    form.innerHTML = window.MosqueTheme.THEME_FIELDS.map(field => `
      <label class="theme-field">
        <span>${field.label}</span>
        <input type="color" data-theme-var="${field.key}" value="${field.fallback}" aria-label="${field.label}">
      </label>
    `).join('');
    form.querySelectorAll('[data-theme-var]').forEach(input => {
      input.addEventListener('input', applyLiveAndQueueSave);
      input.addEventListener('change', saveNow);
    });
  }

  function applyLiveAndQueueSave() {
    currentTheme = getInputsTheme();
    window.MosqueTheme.applyTheme(currentTheme);
    updateExportBox();
    flash('Live-Vorschau aktiv · wird gespeichert', 'live');
    clearTimeout(saveTimer);
    saveTimer = setTimeout(saveNow, 450);
  }

  async function saveNow() {
    clearTimeout(saveTimer);
    currentTheme = getInputsTheme();
    window.MosqueTheme.applyTheme(currentTheme);
    try {
      const data = await api(`/clients/${clientId}/theme`, { method: 'PUT', body: JSON.stringify({ theme: currentTheme }) });
      const saved = data.theme || currentTheme;
      setInputs(saved);
      window.MosqueTheme.applyTheme(saved);
      flash('Gespeichert');
    } catch (err) {
      flash(err.message, 'error');
    }
  }

  async function loadTheme() {
    if (!token) { location.href = '/panel'; return; }
    if (!clientId) { flash('Keine client_id übergeben.', 'error'); return; }
    buildForm();
    try {
      const data = await api(`/clients/${clientId}/theme`);
      $('theme-client-label').textContent = data.client ? `${data.client.name} (${data.client.slug})` : String(clientId);
      const theme = data.theme || {};
      setInputs(theme);
      window.MosqueTheme.applyTheme(theme);
      flash('Theme geladen');
    } catch (err) {
      flash(err.message, 'error');
      if (String(err.message).includes('unauthorized')) setTimeout(() => { location.href = '/panel'; }, 900);
    }
  }

  $('theme-save').addEventListener('click', saveNow);

  $('theme-reset').addEventListener('click', async () => {
    clearTimeout(saveTimer);
    try {
      await api(`/clients/${clientId}/theme`, { method: 'DELETE' });
      window.MosqueTheme.clearInlineTheme();
      setInputs(window.MosqueTheme.DEFAULT_THEME);
      flash('Zurückgesetzt');
    } catch (err) { flash(err.message, 'error'); }
  });

  $('theme-export').addEventListener('click', () => {
    updateExportBox();
    $('theme-json').select();
    flash('Aktuelle Werte exportiert');
  });

  $('theme-import').addEventListener('click', async () => {
    try {
      const parsed = JSON.parse($('theme-json').value || '{}');
      const clean = window.MosqueTheme.sanitizeTheme(parsed);
      if (!Object.keys(clean).length) { flash('Keine gültigen Theme-Werte gefunden.', 'error'); return; }
      setInputs(clean);
      window.MosqueTheme.applyTheme(clean);
      await saveNow();
      flash('Import angewendet und gespeichert');
    } catch (_) { flash('JSON ist ungültig. Bitte Format prüfen.', 'error'); }
  });

  loadTheme();
})();
