let API_BASE = 'http://localhost:8080';
let CLIENT_ID = 'moschee-duisburg';
let CACHE_KEY = 'mosque-display-cache-v3:moschee-duisburg';
let currentLang = 'tr';
let state = null;
let initialVersion = null;
let ASSET_VERSION = window.MOSQUE_ASSET_VERSION || null;
let countdownTimer = null;
let currentThemeVersion = null;
let lastThemeLoadOk = false;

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
  localStorage.setItem('MOSQUE_API_BASE', API_BASE);
  localStorage.setItem('MOSQUE_CLIENT_ID', CLIENT_ID);
  localStorage.setItem('MOSQUE_LANG', currentLang);
  CACHE_KEY = `mosque-display-cache-v3:${CLIENT_ID}`;
  // Sofort lokalen Fallback anwenden, falls Server/Netz noch nicht erreichbar ist.
  window.MosqueTheme?.applyTheme(window.MosqueTheme.loadSavedTheme(CLIENT_ID));
}

async function loadServerTheme(force = false) {
  if (!window.MosqueTheme || !CLIENT_ID) return;
  try {
    const data = await fetchJson('/display/' + encodeURIComponent(CLIENT_ID) + '/theme');
    const version = data.version || data.updated_at || 'empty';
    if (!force && version === currentThemeVersion) return;
    currentThemeVersion = version;
    lastThemeLoadOk = true;
    const theme = window.MosqueTheme.sanitizeTheme(data.theme || {});
    const key = window.MosqueTheme.getThemeStorageKey(CLIENT_ID);
    if (Object.keys(theme).length) {
      window.MosqueTheme.clearInlineTheme();
      window.MosqueTheme.applyTheme(theme);
      localStorage.setItem(key, JSON.stringify(theme));
    } else {
      localStorage.removeItem(key);
      window.MosqueTheme.clearInlineTheme();
    }
  } catch (_) {
    if (!lastThemeLoadOk) window.MosqueTheme.applyTheme(window.MosqueTheme.loadSavedTheme(CLIENT_ID));
  }
}

async function fetchJson(path) {
  const res = await fetch(API_BASE.replace(/\/$/, '') + path, { cache: 'no-store' });
  if (!res.ok) throw new Error(`API ${res.status}`);
  return res.json();
}

async function loadDisplay() {
  try {
    const data = await fetchJson('/display/' + encodeURIComponent(CLIENT_ID));
    state = data;
    initialVersion ??= data.app?.version || '0';
    localStorage.setItem(CACHE_KEY, JSON.stringify({ saved_at: new Date().toISOString(), data }));
    render(data, false);
  } catch (err) {
    const cached = localStorage.getItem(CACHE_KEY);
    if (cached) render(JSON.parse(cached).data, true);
    else render(null, true);
  }
}

function render(data, offline) {
  if (!data) return;
  renderDisplayTitles(data);
  const greg = gregorianStrings(data.date?.iso);
  const gregEl = document.querySelector('[data-i18n="gregorian"]');
  gregEl.dataset.tr = greg.tr; gregEl.dataset.de = greg.de;
  const hijriEl = document.querySelector('[data-i18n="hijri"]');
  hijriEl.dataset.tr = data.date?.hijri_tr || ''; hijriEl.dataset.de = hijriDe(data.date?.hijri_tr || '');
  renderPrayerTimes(data.prayer_times);
  renderNextPrayer(data.next_prayer);
  renderWeather(data.weather);
  renderAnnouncement(data.announcement_text || '', data.announcement_active === true || Number(data.announcement_active) === 1);
  const ticker = data.ticker_text || (offline ? 'Offline - zwischengespeicherte Daten werden angezeigt' : '');
  $('ticker-1').textContent = ticker; $('ticker-2').textContent = ticker;
  applyLang(currentLang);
  updateTickerSpeed();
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
  clearInterval(countdownTimer);
  const panel = $('next-prayer-panel');
  if (!next) { $('next-main').hidden = true; $('next-error').hidden = false; return; }
  $('next-main').hidden = false; $('next-error').hidden = true;
  $('next-name').dataset.tr = `${next.label_tr || ''}${next.suffix_tr || ''}`;
  $('next-name').dataset.de = `${next.label_de || ''}${next.suffix_de || ''}`;
  $('next-time').textContent = next.time || '';
  panel.dataset.nextTarget = next.target || '';
  tickCountdown();
  countdownTimer = setInterval(tickCountdown, 1000);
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
function updateClock() { const now = new Date(); $('clock').textContent = `${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`; }
function tickCountdown() {
  const targetIso = $('next-prayer-panel').dataset.nextTarget;
  if (!targetIso) return;
  const diffMs = new Date(targetIso) - new Date();
  const el = $('next-countdown');
  if (diffMs <= 0) { el.textContent = currentLang === 'de' ? 'Gebetszeit' : 'Vakit geldi'; if (diffMs <= -60000) loadConfig().then(() => loadServerTheme(true)).then(loadDisplay); return; }
  let sec = Math.floor(diffMs / 1000);
  const h = pad(Math.floor(sec / 3600)); sec %= 3600;
  const m = pad(Math.floor(sec / 60)); const s = pad(sec % 60);
  el.textContent = `${h}:${m}:${s}`;
}
function updateTickerSpeed() {
  const ticker = document.querySelector('.ticker'); const track = ticker?.querySelector('.ticker__track'); if (!track) return;
  const speed = Number(ticker.dataset.speed) || 60; const width = track.scrollWidth / 2; track.style.setProperty('--ticker-duration', `${Math.max(10, width / speed)}s`);
}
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

async function checkVersion() {
  try { const v = await fetchJson('/version/' + encodeURIComponent(CLIENT_ID)); if (initialVersion && v.version && v.version !== initialVersion) { initialVersion = v.version; await loadConfig().then(() => loadServerTheme(true)).then(loadDisplay); } } catch (_) {}
}

setInterval(updateClock, 1000); updateClock();
setTimeout(() => { toggleLang(); setInterval(toggleLang, 18000); }, 18000);
setInterval(loadDisplay, 60_000);
setInterval(checkVersion, 5_000);
setInterval(checkAssetVersion, 60_000);
setInterval(() => loadServerTheme(false), 4_000);
window.addEventListener('load', updateTickerSpeed);
loadConfig().then(() => loadServerTheme(true)).then(loadDisplay);
