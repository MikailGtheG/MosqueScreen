let API_BASE = 'http://localhost:8080';
let CLIENT_ID = 'moschee-duisburg';
let CACHE_KEY = 'mosque-display-cache-v3:moschee-duisburg';
let currentLang = 'tr';
let state = null;
let stateIsCached = false;
let inactive = false;
let clockOffset = 0;
let ASSET_VERSION = window.MOSQUE_ASSET_VERSION || null;
let lastContact = 0;
const startedAt = Date.now();
let shownDay = null;
let shownNext = null;
const busy = new Set();
let currentThemeVersion = null;

const labels = [
  ['fajr', 'İmsak', 'Imsak'],
  ['sun', 'Güneş', 'Schuruk'],
  ['dhuhr', 'Öğle', 'Dhuhr'],
  ['asr', 'İkindi', 'Asr'],
  ['maghrib', 'Akşam', 'Maghrib'],
  ['isha', 'Yatsı', 'Ischa'],
];

const deDays = ['Sonntag','Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag'];
const trDays = ['Pazar','Pazartesi','Salı','Çarşamba','Perşembe','Cuma','Cumartesi'];
const deMonths = ['Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
const trMonths = ['Ocak','Şubat','Mart','Nisan','Mayıs','Haziran','Temmuz','Ağustos','Eylül','Ekim','Kasım','Aralık'];
const hijriDeMap = { 'Muharrem':'Muharram', 'Safer':'Safar', 'Rebiülevvel':'Rabi al-awwal', 'Rebiülahir':'Rabi ath-thani', 'Cemaziyelevvel':'Dschumada al-ula', 'Cemaziyelahir':'Dschumada ath-thaniya', 'Recep':'Radschab', 'Şaban':'Schaban', 'Ramazan':'Ramadan', 'Şevval':'Schawwal', 'Zilkade':'Dhu al-Qada', 'Zilhicce':'Dhu al-Hiddscha', 'Hicrî':'Hidschri' };

function $(id) { return document.getElementById(id); }
function esc(text) { const div = document.createElement('div'); div.textContent = text ?? ''; return div.innerHTML; }
function nl2br(text) { return esc(text).replace(/\n/g, '<br>'); }
function pad(n) { return String(n).padStart(2, '0'); }

function gregorianStrings(dateIso) {
  const d = dateIso ? new Date(dateIso + 'T12:00:00') : new Date();
  return {
    tr: `${d.getDate()} ${trMonths[d.getMonth()]} ${d.getFullYear()}, ${trDays[d.getDay()]}`,
    de: `${d.getDate()}. ${deMonths[d.getMonth()]} ${d.getFullYear()}, ${deDays[d.getDay()]}`,
  };
}

function hijriDe(text) {
  let out = text || '';
  for (const [tr, de] of Object.entries(hijriDeMap)) out = out.replaceAll(tr, de);
  return out;
}
function fitDisplayTitles() {
  const h1 = document.querySelector('.title h1');
  if (!h1) return;
  h1.classList.toggle('title-long', (h1.textContent || '').length > 42);
  h1.classList.toggle('title-very-long', (h1.textContent || '').length > 60);
}

function renderDisplayTitles(data) {
  const top = String(data?.display_title_top || data?.client?.display_title_top || 'Hacı Bayram Camii').trim() || 'Hacı Bayram Camii';
  const bottom = String(data?.display_title_bottom || data?.client?.display_title_bottom || 'Duisburg-Meiderich').trim() || 'Duisburg-Meiderich';
  const topEl = $('display-title-top');
  const bottomEl = $('display-title-bottom');
  if (topEl) topEl.textContent = top;
  if (bottomEl) bottomEl.textContent = bottom;
  fitDisplayTitles();
}


// Löwe in der freien Ecke unten rechts. Abschalten mit "logo": false in config.json.
function showLion() {
  const lion = new Image();
  lion.src = 'assets/lion.svg';
  lion.alt = '';
  lion.className = 'lion';
  // Als erstes Element liegt er hinter den Feldern, eine lange Ankündigung verdeckt ihn einfach.
  document.querySelector('.side-panel').prepend(lion);
}

async function loadConfig() {
  const params = new URLSearchParams(location.search);
  const fallback = Object.assign({}, window.MOSQUE_CONFIG || {}, window.MOSQUE_BOOT_CONFIG || {});
  let fileConfig = {};
  try {
    const res = await fetch('config.json?cfg=' + Date.now(), { cache: 'no-store' });
    if (res.ok) fileConfig = await res.json();
  } catch (_) {}
  Object.assign(fallback, fileConfig);
  // Reihenfolge: URL-Parameter, config.json, zuletzt genutzter Wert, Fallback aus config.js.
  ASSET_VERSION = fallback.assetVersion || window.MOSQUE_ASSET_VERSION || ASSET_VERSION || '2026-05-06-1';
  window.MOSQUE_ASSET_VERSION = ASSET_VERSION;
  API_BASE = (params.get('apiBase') || fileConfig.apiBase || localStorage.getItem('MOSQUE_API_BASE') || fallback.apiBase || window.MOSQUE_API_BASE || 'http://localhost:8080').replace(/\/$/, '');
  CLIENT_ID = params.get('client') || params.get('clientId') || fileConfig.clientId || localStorage.getItem('MOSQUE_CLIENT_ID') || fallback.clientId || 'moschee-duisburg';
  const lang = (params.get('lang') || fileConfig.lang || localStorage.getItem('MOSQUE_LANG') || fallback.lang || window.MOSQUE_LANG || currentLang || 'tr').toLowerCase();
  currentLang = ['de', 'tr'].includes(lang) ? lang : 'tr';
  if (fallback.logo !== false) showLion();
  localStorage.setItem('MOSQUE_API_BASE', API_BASE);
  localStorage.setItem('MOSQUE_CLIENT_ID', CLIENT_ID);
  localStorage.setItem('MOSQUE_LANG', currentLang);
  CACHE_KEY = `mosque-display-cache-v3:${CLIENT_ID}`;
  // Sofort lokalen Fallback anwenden, falls Server/Netz noch nicht erreichbar ist.
  window.MosqueTheme?.applyTheme(window.MosqueTheme.loadSavedTheme(CLIENT_ID));
}

async function loadServerTheme() {
  if (!window.MosqueTheme) return;
  try {
    const data = await fetchJson('/display/' + encodeURIComponent(CLIENT_ID) + '/theme');
    const version = data.version || 'empty';
    if (version === currentThemeVersion) return;
    currentThemeVersion = version;
    const theme = window.MosqueTheme.sanitizeTheme(data.theme);
    window.MosqueTheme.clearInlineTheme();
    window.MosqueTheme.applyTheme(theme);
    localStorage.setItem(window.MosqueTheme.getThemeStorageKey(CLIENT_ID), JSON.stringify(theme));
  } catch (_) {} // Das gespeicherte Design aus loadConfig bleibt aktiv.
}

// Hängende Verbindungen nach 15 s abbrechen, sonst blockieren sie alle weiteren Anfragen.
async function fetchJson(path) {
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), 15_000);
  try {
    const res = await fetch(API_BASE.replace(/\/$/, '') + path, { cache: 'no-store', signal: ctrl.signal });
    const data = await res.json().catch(() => null);
    if (res.status === 404 && data?.error === 'client_not_found') setInactive(true);
    if (!res.ok || !data) throw new Error(`API ${res.status}`);
    setInactive(false);
    lastContact = Date.now();
    if (data.time) syncClock(data.time);
    return data;
  } finally { clearTimeout(timer); }
}

// Startet eine Aufgabe nur, wenn dieselbe nicht noch läuft.
async function once(name, task) {
  if (busy.has(name)) return;
  busy.add(name);
  try { await task(); } finally { busy.delete(name); }
}

// Serverzeit übernehmen, wenn die Uhr des Pi mehr als 5 s abweicht.
function syncClock(serverMs) {
  const diff = serverMs - Date.now();
  clockOffset = Math.abs(diff) > 5000 ? diff : 0;
}
function now() { return Date.now() + clockOffset; }

function setInactive(value) {
  inactive = value;
  $('inactive-note').hidden = !value;
}

async function loadDisplay() {
  await once('display', async () => {
    try {
      const data = await fetchJson('/display/' + encodeURIComponent(CLIENT_ID));
      state = data;
      stateIsCached = false;
      try { localStorage.setItem(CACHE_KEY, JSON.stringify({ saved_at: new Date().toISOString(), data })); } catch (_) {}
      render(data);
    } catch (_) {
      if (!state) restoreCache();
    }
  });
}

function restoreCache() {
  try {
    const cached = JSON.parse(localStorage.getItem(CACHE_KEY));
    if (!cached?.data) return;
    state = cached.data;
    stateIsCached = true;
    render(state);
  } catch (_) {}
}

function render(data) {
  renderDisplayTitles(data);
  renderWeather(data.weather);
  renderAnnouncement(data.announcement_text || '', data.announcement_active === true || Number(data.announcement_active) === 1);
  const ticker = data.ticker_text || '';
  $('ticker-1').textContent = ticker; $('ticker-2').textContent = ticker;
  shownDay = null; shownNext = null;
  tick();
  applyLang(currentLang);
}

// Datum und Uhrzeit in der Zeitzone der Moschee, unabhängig von der Einstellung des Pi.
let formatter = null;
let formatterZone = null;
function localParts() {
  const zone = state?.app?.timezone;
  if (!formatter || zone !== formatterZone) {
    const options = { hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' };
    try { formatter = new Intl.DateTimeFormat('en-GB', { ...options, timeZone: zone }); }
    catch (_) { formatter = new Intl.DateTimeFormat('en-GB', options); }
    formatterZone = zone;
  }
  const p = Object.fromEntries(formatter.formatToParts(new Date(now())).map(x => [x.type, x.value]));
  return { iso: `${p.year}-${p.month}-${p.day}`, time: `${p.hour}:${p.minute}:${p.second}` };
}

function renderDay(iso) {
  const isServerDay = state.date?.iso === iso;
  const row = state.schedule?.find(d => d.date === iso) || (isServerDay ? state.prayer_times : null);
  const greg = gregorianStrings(iso);
  const gregEl = document.querySelector('[data-i18n="gregorian"]');
  gregEl.dataset.tr = greg.tr; gregEl.dataset.de = greg.de;
  const hijri = (isServerDay && state.date?.hijri_tr) || row?.hijri_tr || '';
  const hijriEl = document.querySelector('[data-i18n="hijri"]');
  hijriEl.dataset.tr = hijri; hijriEl.dataset.de = hijriDe(hijri);
  renderPrayerTimes(row);
}

// Nächste Gebetszeit aus dem Zeitplan. Eine erreichte Zeit bleibt 60 s als "Vakit geldi" stehen.
function findNextPrayer(iso) {
  const limit = now() - 60_000;
  for (const day of state.schedule || []) {
    for (const [key, tr, de] of labels) {
      const at = (day.at?.[key] || 0) * 1000;
      if (at <= limit) continue;
      const later = day.date !== iso;
      return { at, time: day[key], tr: tr + (later ? ' (yarın)' : ''), de: de + (later ? ' (morgen)' : '') };
    }
  }
  // Ältere Server ohne Zeitplan
  const next = state.next_prayer;
  const at = Date.parse(next?.target || '');
  if (!(at > limit)) return null;
  return { at, time: next.time, tr: `${next.label_tr || ''}${next.suffix_tr || ''}`, de: `${next.label_de || ''}${next.suffix_de || ''}` };
}

// Bilder im Vollbild. Ein Bild erscheint erst, wenn es vollständig geladen ist, bis dahin bleiben die Gebetszeiten.
const IMAGE_SECONDS = 20;
const images = new Map();
const poster = document.createElement('div');
poster.id = 'poster';
poster.hidden = true;
document.body.append(poster);

function loadImage(hash) {
  const known = images.get(hash);
  if (known && (known.ready || known.retryAt > Date.now())) return known;
  const entry = { img: new Image(), ready: false, retryAt: Date.now() + 30_000 };
  entry.img.alt = '';
  entry.img.src = `${API_BASE}/display/${encodeURIComponent(CLIENT_ID)}/image/${hash}`;
  entry.img.decode().then(() => { entry.ready = true; renderImages(); }).catch(() => {});
  images.set(hash, entry);
  return entry;
}

function renderImages() {
  const wanted = inactive ? [] : (state?.images || []).filter(image => !image.until || image.until > now());
  for (const hash of images.keys()) if (!wanted.some(image => image.hash === hash)) images.delete(hash);
  const ready = wanted.map(image => loadImage(image.hash)).filter(entry => entry.ready).map(entry => entry.img);
  const slides = state?.images_mix ? ready.flatMap(img => [img, null]) : ready; // null steht für die Gebetszeiten
  const current = slides[Math.floor(now() / 1000 / IMAGE_SECONDS) % slides.length] || null;
  if (current && poster.firstChild !== current) poster.replaceChildren(current);
  if (!current) poster.replaceChildren();
  poster.hidden = !current;
  // Verdeckte Seite ganz ausblenden, sonst rechnet der Lauftext unsichtbar weiter.
  document.querySelector('.page').hidden = !!current;
}

// Läuft jede Sekunde und braucht kein Netz.
function tick() {
  const { iso, time } = localParts();
  $('clock').textContent = time;
  renderOfflineNote();
  renderImages();
  if (!state) return;
  const next = findNextPrayer(iso);
  const nextId = next ? `${iso}:${next.at}` : 'none';
  if (iso !== shownDay || nextId !== shownNext) {
    if (iso !== shownDay) renderDay(iso);
    renderNextPrayer(next);
    shownDay = iso; shownNext = nextId;
    applyLang(currentLang);
  }
  if (next) renderCountdown(next.at - now());
}

// Ohne Serverkontakt seit dem Start ist auch die Uhrzeit des Pi ungeprüft (Pi 4 hat keine Hardware-Uhr).
function renderOfflineNote() {
  const note = $('offline-note');
  const since = lastContact || startedAt;
  note.hidden = inactive || Date.now() - since < (lastContact ? 5 : 1) * 60_000;
  if (note.hidden) return;
  note.dataset.tr = lastContact ? 'Bağlantı yok' : 'Bağlantı yok, saati kontrol edin';
  note.dataset.de = lastContact ? 'Keine Verbindung' : 'Keine Verbindung, Uhrzeit prüfen';
  note.textContent = currentLang === 'de' ? note.dataset.de : note.dataset.tr;
}

function prayerCard(key, tr, de, time) {
  return `<div class="prayer-card">
    <svg class="prayer-star" viewBox="-5 -5 110 110" aria-hidden="true"><defs><linearGradient id="silverGradient-${key}" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="#ffffff" stop-opacity="0.9"/><stop offset="20%" stop-color="#e6e6e6" stop-opacity="0.6"/><stop offset="50%" stop-color="#bfbfbf" stop-opacity="0.4"/><stop offset="80%" stop-color="#f5f5f5" stop-opacity="0.7"/><stop offset="100%" stop-color="#d0d0d0" stop-opacity="0.9"/></linearGradient></defs><polygon points="50,0 62,12 88,12 88,38 100,50 88,62 88,88 62,88 50,100 38,88 12,88 12,62 0,50 12,38 12,12 38,12" fill="none" stroke="url(#silverGradient-${key})" stroke-width="6" stroke-linejoin="round"/></svg>
    <div class="label" data-tr="${esc(tr)}" data-de="${esc(de)}">${esc(tr)}</div>
    <div class="time">${esc(time || '')}</div>
  </div>`;
}

function renderPrayerTimes(times) {
  if (!times) { $('prayer-grid').innerHTML = ''; $('prayer-error').hidden = false; return; }
  $('prayer-error').hidden = true;
  $('prayer-grid').innerHTML = labels.map(([key, tr, de]) => prayerCard(key, tr, de, times[key])).join('');
}

function renderNextPrayer(next) {
  $('next-main').hidden = !next; $('next-error').hidden = !!next;
  if (!next) return;
  $('next-name').dataset.tr = next.tr;
  $('next-name').dataset.de = next.de;
  $('next-time').textContent = next.time || '';
}

function renderCountdown(diffMs) {
  const el = $('next-countdown');
  if (diffMs <= 0) { el.textContent = currentLang === 'de' ? 'Gebetszeit' : 'Vakit geldi'; return; }
  const sec = Math.floor(diffMs / 1000);
  el.textContent = `${pad(Math.floor(sec / 3600))}:${pad(Math.floor(sec / 60) % 60)}:${pad(sec % 60)}`;
}

function renderWeather(weather) {
  if (!weather?.main) {
    $('weather-content').innerHTML = `<p class="error" data-tr="Hava durumu bilgisi şu anda mevcut değil." data-de="Wetterdaten sind aktuell nicht verfügbar.">Hava durumu bilgisi şu anda mevcut değil.</p>`;
    return;
  }
  const temp = Math.round(weather.main.temp ?? 0);
  const feels = Math.round(weather.main.feels_like ?? 0);
  const hum = Math.round(weather.main.humidity ?? 0);
  const wind = Math.round(weather.wind?.speed ?? 0);
  const weatherInfo = weather.weather?.[0] || {};
  const descEn = weatherInfo.description_en || weatherInfo.description || '';
  const descTr = weatherInfo.description_tr || descEn;
  const descDe = weatherInfo.description_de || descEn;
  const initialDesc = currentLang === 'de' ? descDe : descTr;
  $('weather-content').innerHTML = `<div class="weather-main"><div class="temp">${temp}°C</div><div class="desc" data-tr="${esc(descTr)}" data-de="${esc(descDe)}" data-en="${esc(descEn)}">${esc(initialDesc)}</div></div><div class="weather-extra"><div data-tr="Hissedilen:" data-de="Gefühlt:" data-value="${feels}°C">Hissedilen: ${feels}°C</div><div data-tr="Nem:" data-de="Luftfeuchte:" data-value="${hum}%">Nem: ${hum}%</div><div data-tr="Rüzgar:" data-de="Wind:" data-value="${wind} m/s">Rüzgar: ${wind} m/s</div></div>`;
}

function renderAnnouncement(text, active) {
  const box = $('announcements-content');
  if (!active || !String(text || '').trim()) {
    box.innerHTML = `<p class="announcements-text empty" data-tr="Şu anda duyuru bulunmamaktadır." data-de="Derzeit gibt es keine Ankündigung.">Şu anda duyuru bulunmamaktadır.</p>`;
    return;
  }
  box.innerHTML = `<p class="announcements-text">${nl2br(text)}</p>`;
}

function applyLang(lang) {
  document.querySelectorAll('[data-tr][data-de]').forEach(el => {
    if (el.closest('.weather-extra')) return;
    const val = el.getAttribute(lang === 'de' ? 'data-de' : 'data-tr');
    if (val !== null) el.textContent = val;
  });
  document.querySelectorAll('.weather-extra > div[data-tr][data-de]').forEach(el => {
    const prefix = el.getAttribute(lang === 'de' ? 'data-de' : 'data-tr') || '';
    const value = el.dataset.value || '';
    el.textContent = value ? `${prefix} ${value}` : prefix;
  });
}

function toggleLang() { currentLang = currentLang === 'tr' ? 'de' : 'tr'; applyLang(currentLang); }
// data-speed gilt für 4K (1rem = 16px) und wird wie das übrige Layout skaliert.
function updateTickerSpeed() {
  const item = $('ticker-1');
  const width = item.offsetWidth;
  if (!width) return;
  const scale = parseFloat(getComputedStyle(document.documentElement).fontSize) / 16;
  const speed = (Number(item.closest('.ticker').dataset.speed) || 60) * scale;
  item.parentElement.style.setProperty('--ticker-duration', `${Math.max(10, width / speed)}s`);
}
// Rechnet neu, sobald sich die Breite ändert, auch wenn das Layout erst nach dem Text geladen ist.
new ResizeObserver(updateTickerSpeed).observe($('ticker-1'));

async function checkAssetVersion() {
  try {
    const res = await fetch('config.json?cfg=' + Date.now(), { cache: 'no-store' });
    if (!res.ok) return;
    const cfg = await res.json();
    const nextVersion = String(cfg.assetVersion || '').trim();
    if (!nextVersion || !ASSET_VERSION || nextVersion === ASSET_VERSION) return;
    const reloadKey = `mosque-asset-reloaded:${nextVersion}`;
    if (sessionStorage.getItem(reloadKey) === '1') return;
    sessionStorage.setItem(reloadKey, '1');
    location.reload();
  } catch (_) {}
}

// Kleine Abfrage alle 10 s. Inhalte und Design werden nur bei einer neuen Version geladen.
async function checkVersion() {
  try {
    const { version } = await fetchJson('/version/' + encodeURIComponent(CLIENT_ID));
    if (state && !stateIsCached && version === state.app?.version) return;
    await loadServerTheme();
    await loadDisplay();
  } catch (_) {}
}

// Meldet dem lokalen Webserver, dass diese Version Gebetszeiten zeigt. Der Updater prüft das nach einem Update.
let ownVersion = null;
async function reportAlive() {
  try {
    ownVersion ??= (await (await fetch('version.json?t=' + Date.now(), { cache: 'no-store' })).json()).version;
    const rendered = document.querySelectorAll('.prayer-card').length === 6 && !$('next-main').hidden;
    await fetch(`/_alive?v=${encodeURIComponent(ownVersion)}&rendered=${rendered ? 1 : 0}`, { cache: 'no-store' });
  } catch (_) {}
}

async function refreshAll() {
  await loadServerTheme();
  await loadDisplay();
}

function startDisplay() {
  setInterval(tick, 1000);
  tick();
  setTimeout(() => { toggleLang(); setInterval(toggleLang, 18_000); }, 18_000);
  loadConfig().then(refreshAll).then(reportAlive);
  setInterval(reportAlive, 30_000);
  setInterval(() => once('version', checkVersion), 10_000);
  setInterval(refreshAll, 5 * 60_000); // Wetter und Zeitplan
  setInterval(checkAssetVersion, 60_000);
}

// Nach einem Update kann der Browser noch die index.html der alten Version im Cache haben.
// Dann einmal frisch laden. Hilft das nicht, die fehlenden Felder ergänzen, damit die Anzeige trotzdem läuft.
async function replaceStalePage(missing) {
  const key = 'mosque-stale-page:' + window.MOSQUE_ASSET_VERSION;
  try {
    if (sessionStorage.getItem(key) !== '1') {
      sessionStorage.setItem(key, '1');
      const res = await fetch(location.href, { cache: 'reload' });
      if (res.ok) { location.reload(); return; }
    }
  } catch (_) {}
  for (const id of missing) {
    const el = document.createElement('div');
    el.id = id; el.className = id; el.hidden = true;
    document.body.append(el);
  }
  startDisplay();
}

const missing = ['offline-note', 'inactive-note'].filter(id => !$(id));
if (missing.length) replaceStalePage(missing); else startDisplay();
