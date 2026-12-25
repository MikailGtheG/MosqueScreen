(function () {
  'use strict';

  const GLOBAL_KEY = 'mosque-theme:global';
  const CHANNEL_NAME = 'mosque-theme-updates';

  const THEME_FIELDS = [
    { key: '--color-bg-deep', label: 'Seitenhintergrund', fallback: '#061326' },
    { key: '--color-bg-soft', label: 'Hintergrund-Verlauf', fallback: '#0b1f3b' },
    { key: '--theme-bg-glow-start', label: 'Hintergrund-Glow oben', fallback: '#38bdf8' },
    { key: '--theme-bg-glow-end', label: 'Hintergrund-Glow unten', fallback: '#bfdbfe' },
    { key: '--color-bg-panel', label: 'Kartenfläche', fallback: '#0c2048' },
    { key: '--color-border-main', label: 'Kartenrahmen', fallback: '#bfdbfe' },
    { key: '--color-border-glow', label: 'Rahmen-Leuchten', fallback: '#67e8f9' },
    { key: '--color-text-main', label: 'Hauptschrift', fallback: '#e5f0ff' },
    { key: '--color-text-muted', label: 'Nebenschrift', fallback: '#c7ddff' },
    { key: '--color-accent-gold', label: 'Haupt-Hervorhebung', fallback: '#facc15' },
    { key: '--color-accent-gold-soft', label: 'Weiche Hervorhebung', fallback: '#fbbf24' },
    { key: '--color-accent-emerald', label: 'Positive Hervorhebung', fallback: '#22c55e' },
    { key: '--color-accent-emerald-dark', label: 'Positive Hervorhebung dunkel', fallback: '#16a34a' },
    { key: '--color-accent-sky', label: 'Info-Hervorhebung', fallback: '#38bdf8' },
    { key: '--color-accent-indigo', label: 'Sekundäre Hervorhebung', fallback: '#818cf8' },
    { key: '--color-accent-orange', label: 'Countdown-Hervorhebung', fallback: '#f97316' },
    { key: '--accent-turquoise', label: 'Sanftes Leuchten', fallback: '#67e8f9' },
    { key: '--prayer-card-start', label: 'Gebetskarten Start', fallback: '#3b82f6' },
    { key: '--prayer-card-end', label: 'Gebetskarten Ende', fallback: '#0c2048' },
    { key: '--ticker-bg-start', label: 'Lauftext Start', fallback: '#0c2346' },
    { key: '--ticker-bg-mid', label: 'Lauftext Mitte', fallback: '#093257' },
    { key: '--ticker-bg-end', label: 'Lauftext Ende', fallback: '#0c2346' },
    { key: '--weather-desc-color', label: 'Wetterbeschreibung', fallback: '#dbeafe' }
  ];

  const ALLOWED_KEYS = new Set(THEME_FIELDS.map(field => field.key));
  const DEFAULT_THEME = Object.fromEntries(THEME_FIELDS.map(field => [field.key, field.fallback]));
  let channel = null;
  try { channel = new BroadcastChannel(CHANNEL_NAME); } catch (_) {}

  function normalizeClientId(clientId) {
    return String(clientId || '').trim();
  }

  function getThemeStorageKey(clientId) {
    const id = normalizeClientId(clientId);
    return id ? `mosque-theme:${id}` : GLOBAL_KEY;
  }

  function getThemeClientId(fallbackConfig) {
    const params = new URLSearchParams(window.location.search);
    const cfg = fallbackConfig || window.MOSQUE_CONFIG || {};
    return params.get('clientId') || params.get('client') || localStorage.getItem('MOSQUE_CLIENT_ID') || cfg.clientId || '';
  }

  async function loadThemeConfig() {
    const cfg = Object.assign({}, window.MOSQUE_CONFIG || {}, window.MOSQUE_BOOT_CONFIG || {});
    try {
      const res = await fetch('config.json?themeTs=' + Date.now(), { cache: 'no-store' });
      if (res.ok) {
        Object.assign(cfg, await res.json());
        window.MOSQUE_BOOT_CONFIG = Object.assign({}, window.MOSQUE_BOOT_CONFIG || {}, cfg);
        window.MOSQUE_ASSET_VERSION = cfg.assetVersion || window.MOSQUE_ASSET_VERSION || '2026-05-06-1';
      }
    } catch (_) {}
    return cfg;
  }

  function hexToRgb(hex) {
    const clean = String(hex || '').replace('#', '').trim();
    if (!/^[0-9a-f]{6}$/i.test(clean)) return null;
    return {
      r: parseInt(clean.slice(0, 2), 16),
      g: parseInt(clean.slice(2, 4), 16),
      b: parseInt(clean.slice(4, 6), 16)
    };
  }

  function rgba(hex, alpha) {
    const rgb = hexToRgb(hex);
    if (!rgb) return String(hex || '');
    return `rgba(${rgb.r}, ${rgb.g}, ${rgb.b}, ${alpha})`;
  }

  function isHex(value) {
    return /^#[0-9a-f]{6}$/i.test(String(value || '').trim());
  }

  function sanitizeTheme(theme) {
    const out = {};
    if (!theme || typeof theme !== 'object') return out;
    for (const [key, value] of Object.entries(theme)) {
      const cleanKey = String(key || '').trim();
      const cleanValue = String(value || '').trim();
      if (ALLOWED_KEYS.has(cleanKey) && isHex(cleanValue)) out[cleanKey] = cleanValue;
    }
    return out;
  }

  function setThemeVar(key, value) {
    if (!ALLOWED_KEYS.has(key) || !isHex(value)) return;
    const root = document.documentElement;
    root.style.setProperty(key, value);

    if (key === '--color-bg-panel') root.style.setProperty('--color-bg-panel-rgba', rgba(value, 0.94));
    if (key === '--color-border-main') root.style.setProperty('--color-border-main-rgba', rgba(value, 0.55));
    if (key === '--color-border-glow') root.style.setProperty('--color-border-glow-rgba', rgba(value, 0.22));
    if (key === '--theme-bg-glow-start') root.style.setProperty('--theme-bg-glow-start-rgba', rgba(value, 0.28));
    if (key === '--theme-bg-glow-end') root.style.setProperty('--theme-bg-glow-end-rgba', rgba(value, 0.22));
    if (key === '--accent-turquoise') root.style.setProperty('--accent-turquoise-soft', rgba(value, 0.18));
    if (key === '--prayer-card-start') root.style.setProperty('--prayer-card-start-rgba', rgba(value, 0.85));
    if (key === '--prayer-card-end') root.style.setProperty('--prayer-card-end-rgba', rgba(value, 0.97));
  }

  function clearInlineTheme() {
    const root = document.documentElement;
    for (const field of THEME_FIELDS) root.style.removeProperty(field.key);
    [
      '--color-bg-panel-rgba', '--color-border-main-rgba', '--color-border-glow-rgba',
      '--theme-bg-glow-start-rgba', '--theme-bg-glow-end-rgba', '--accent-turquoise-soft',
      '--prayer-card-start-rgba', '--prayer-card-end-rgba'
    ].forEach(key => root.style.removeProperty(key));
  }

  function applyTheme(theme) {
    const clean = sanitizeTheme(theme || {});
    for (const [key, value] of Object.entries(clean)) setThemeVar(key, value);
    return clean;
  }

  function loadSavedTheme(clientId) {
    const key = getThemeStorageKey(clientId);
    try {
      const raw = localStorage.getItem(key);
      if (!raw) return {};
      return sanitizeTheme(JSON.parse(raw));
    } catch (_) {
      return {};
    }
  }

  function saveTheme(clientId, theme) {
    const clean = sanitizeTheme(theme || {});
    localStorage.setItem(getThemeStorageKey(clientId), JSON.stringify(clean));
    applyTheme(clean);
    broadcastThemeChange(clientId, clean, 'save');
    return clean;
  }

  function resetTheme(clientId) {
    localStorage.removeItem(getThemeStorageKey(clientId));
    clearInlineTheme();
    broadcastThemeChange(clientId, {}, 'reset');
  }

  function broadcastThemeChange(clientId, theme, action) {
    const payload = {
      type: 'mosque-theme-change',
      action: action || 'preview',
      clientId: normalizeClientId(clientId),
      theme: sanitizeTheme(theme || {}),
      ts: Date.now()
    };
    try { channel?.postMessage(payload); } catch (_) {}
    try { localStorage.setItem('mosque-theme:broadcast', JSON.stringify(payload)); } catch (_) {}
  }

  function listenForThemeChanges(clientId) {
    const id = normalizeClientId(clientId);
    function accept(payload) {
      if (!payload || payload.type !== 'mosque-theme-change') return;
      if (normalizeClientId(payload.clientId) !== id) return;
      if (payload.action === 'reset') clearInlineTheme();
      else applyTheme(payload.theme || {});
    }
    try { if (channel) channel.onmessage = event => accept(event.data); } catch (_) {}
    window.addEventListener('storage', event => {
      if (event.key === getThemeStorageKey(id)) {
        if (event.newValue) applyTheme(loadSavedTheme(id));
        else clearInlineTheme();
      }
      if (event.key === 'mosque-theme:broadcast' && event.newValue) {
        try { accept(JSON.parse(event.newValue)); } catch (_) {}
      }
    });
  }

  async function applySavedThemeFromConfig() {
    const cfg = await loadThemeConfig();
    const clientId = getThemeClientId(cfg);
    applyTheme(loadSavedTheme(clientId));
    listenForThemeChanges(clientId);
    return { config: cfg, clientId };
  }

  window.MosqueTheme = {
    THEME_FIELDS,
    VARS: THEME_FIELDS,
    DEFAULT_THEME,
    GLOBAL_KEY,
    CHANNEL_NAME,
    getThemeClientId,
    getThemeStorageKey,
    loadThemeConfig,
    applyTheme,
    loadSavedTheme,
    saveTheme,
    resetTheme,
    broadcastThemeChange,
    listenForThemeChanges,
    clearInlineTheme,
    sanitizeTheme,
    applySavedThemeFromConfig
  };
})();
