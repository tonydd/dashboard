import './tabletLogic.js';

const pad = (value) => String(value).padStart(2, '0');
const logClientFailure = (action, error) => {
  console.warn(`${action} failed`, error && error.name ? error.name : 'Error');
};
const TabletLogic = globalThis.TabletLogic;
const stage = document.querySelector('.dashboard-stage');
const reduceMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;

function getStoredValue(key) {
  try {
    return localStorage.getItem(key);
  } catch (error) {
    logClientFailure(`Local storage read (${key})`, error);
    return null;
  }
}
function setStoredValue(key, value) {
  try {
    localStorage.setItem(key, value);
    return true;
  } catch (error) {
    logClientFailure(`Local storage write (${key})`, error);
    return false;
  }
}
function removeStoredValue(key) {
  try {
    localStorage.removeItem(key);
  } catch (error) {
    logClientFailure(`Local storage removal (${key})`, error);
  }
}
function clearChildren(element) {
  while (element.firstChild) element.removeChild(element.firstChild);
}
function capitalize(value) {
  return value ? value.charAt(0).toUpperCase() + value.slice(1) : value;
}
function formatNumber(value, maximumFractionDigits = 1) {
  if (value === null || value === undefined || value === '') return '—';
  const number = Number(value);
  return Number.isFinite(number) ? new Intl.NumberFormat('fr-FR', { maximumFractionDigits }).format(number) : '—';
}
function formatTemperature(value) {
  if (value === null || value === undefined || value === '') return '—';
  const number = Number(value);
  return Number.isFinite(number) ? `${formatNumber(number)}°` : '—';
}
function formatPrice(value) {
  if (value === null || value === undefined || value === '') return '—';
  const number = Number(value);
  return Number.isFinite(number) ? new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 3, maximumFractionDigits: 3 }).format(number) : '—';
}
function parisDate(offsetDays = 0) {
  return new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Paris' }).format(new Date(Date.now() + offsetDays * 86400000));
}

function renderRoomDetail(row, room, mode = stage?.dataset.mode || 'evening') {
  const detail = row.querySelector('[data-room-detail]');
  if (!detail) return;
  const temperature = room.temperature === null || room.temperature === undefined || room.temperature === '' ? NaN : Number(room.temperature);
  const setpoint = room.setpoint === null || room.setpoint === undefined || room.setpoint === '' ? NaN : Number(room.setpoint);
  const humidity = room.humidity === null || room.humidity === undefined || room.humidity === '' ? NaN : Number(room.humidity);
  if (mode === 'active') {
    if (room.heating) detail.textContent = `en chauffe${Number.isFinite(setpoint) ? ` → ${formatTemperature(setpoint)}` : ''}`;
    else if (Number.isFinite(temperature) && Number.isFinite(setpoint) && temperature >= setpoint) detail.textContent = 'consigne atteinte';
    else detail.textContent = `${Number.isFinite(setpoint) ? `consigne ${formatTemperature(setpoint)}` : '—'}${Number.isFinite(humidity) ? ` · ${Math.round(humidity)} %` : ''}`;
  } else {
    detail.textContent = `${Number.isFinite(setpoint) ? `consigne ${formatTemperature(setpoint)}` : 'consigne —'}${Number.isFinite(humidity) ? ` · ${Math.round(humidity)} %` : ''}`;
  }
}

let latestWeather = null;
function applyTabletContext() {
  if (!stage || !TabletLogic || !latestWeather?.current) return;
  const current = latestWeather.current;
  const daypart = TabletLogic.dayPeriod(Date.now(), current);
  const weather = TabletLogic.weatherCategory(current);
  const mode = TabletLogic.modeForDaypart(daypart);
  const fx = TabletLogic.weatherEffects(current, daypart).join(' ');
  if (stage.dataset.daypart !== daypart) stage.dataset.daypart = daypart;
  if (stage.dataset.weather !== weather) stage.dataset.weather = weather;
  if (stage.dataset.mode !== mode) stage.dataset.mode = mode;
  if (stage.dataset.fx !== fx) stage.dataset.fx = fx;
  document.querySelectorAll('[data-heating-room]').forEach((row) => {
    if (!row.roomData) {
      row.roomData = {
        temperature: row.dataset.temperature,
        setpoint: row.dataset.setpoint,
        humidity: row.dataset.humidity,
        heating: row.dataset.heating === 'true',
      };
    }
    renderRoomDetail(row, row.roomData, mode);
  });
}

function updateClock() {
  const now = new Date();
  const date = capitalize(new Intl.DateTimeFormat('fr-FR', {
    timeZone: 'Europe/Paris', weekday: 'long', day: 'numeric', month: 'long',
  }).format(now));
  const time = new Intl.DateTimeFormat('fr-FR', {
    timeZone: 'Europe/Paris', hour: '2-digit', minute: '2-digit', hour12: false,
  }).format(now);
  document.querySelectorAll('[data-clock-date]').forEach((element) => { element.textContent = date; });
  document.querySelectorAll('[data-clock-time]').forEach((element) => { element.textContent = time; });
  applyTabletContext();
}
updateClock();
setInterval(updateClock, 1000);

// Keep the screen on while the dashboard is visible.
let wakeLock = null;
async function requestWakeLock() {
  if (!navigator.wakeLock) return;
  try {
    if (!wakeLock || wakeLock.released) wakeLock = await navigator.wakeLock.request('screen');
  } catch (error) {
    logClientFailure('Screen wake lock', error);
  }
}
document.addEventListener('visibilitychange', () => {
  if (document.visibilityState === 'visible') requestWakeLock();
});
requestWakeLock();

// ---------------------------------------------------------------------------
// Shared tablet/slideshow stage: image readiness, animated view state and dwell.
// ---------------------------------------------------------------------------
const CONTENT_FADE_MS = 500;
const BACKGROUND_FADE_MS = 800;
const EASING = 'ease-in-out';
let currentView = stage?.dataset.view === 'slideshow' ? 'slideshow' : 'tablet';
let dwellTimer = null;
let transitionState = null;
let queuedTransition = null;
let imagePromise = null;
let imageAvailable = false;
let fallbackUsed = false;
const slideshowImage = stage?.querySelector('[data-slideshow-image]');
const primarySlideshowSource = slideshowImage?.getAttribute('src') || '/api/slideshow/image';
const DEFAULT_HEADER_COLOR = '#fff';
let headerColors = { clock: DEFAULT_HEADER_COLOR, weather: DEFAULT_HEADER_COLOR };

function applyHeaderColors() {
  if (!stage) return;
  const phase = stage.dataset.phase;
  const useImageColors = stage.dataset.imageUnavailable !== 'true' && (phase
    ? phase === 'background-in' || phase === 'background-out'
    : currentView === 'slideshow');
  stage.style.setProperty('--header-clock-color', useImageColors ? headerColors.clock : DEFAULT_HEADER_COLOR);
  stage.style.setProperty('--header-weather-color', useImageColors ? headerColors.weather : DEFAULT_HEADER_COLOR);
}

function updateHeaderContrast() {
  if (!stage || !slideshowImage) return;
  const naturalWidth = slideshowImage.naturalWidth;
  const naturalHeight = slideshowImage.naturalHeight;
  if (!naturalWidth || !naturalHeight) {
    headerColors = { clock: DEFAULT_HEADER_COLOR, weather: DEFAULT_HEADER_COLOR };
    applyHeaderColors();
    return;
  }

  try {
    const imageRect = slideshowImage.getBoundingClientRect();
    const displayScale = Math.min(imageRect.width / naturalWidth, imageRect.height / naturalHeight);
    if (!Number.isFinite(displayScale) || displayScale <= 0) throw new Error('Invalid slideshow bounds');
    const displayedWidth = naturalWidth * displayScale;
    const displayedHeight = naturalHeight * displayScale;
    const displayedLeft = imageRect.left + (imageRect.width - displayedWidth) / 2;
    const displayedTop = imageRect.top + (imageRect.height - displayedHeight) / 2;

    // Sampling a small canvas keeps old tablets from allocating a full-size
    // bitmap while preserving enough resolution for the header regions.
    const canvasScale = Math.min(1, 320 / Math.max(naturalWidth, naturalHeight));
    const canvasWidth = Math.max(1, Math.round(naturalWidth * canvasScale));
    const canvasHeight = Math.max(1, Math.round(naturalHeight * canvasScale));
    const canvas = document.createElement('canvas');
    canvas.width = canvasWidth;
    canvas.height = canvasHeight;
    const context = canvas.getContext('2d');
    if (!context) throw new Error('Canvas 2D unavailable');
    context.drawImage(slideshowImage, 0, 0, canvasWidth, canvasHeight);

    const sampleRegion = (selector) => {
      const element = stage.querySelector(selector);
      if (!element) return DEFAULT_HEADER_COLOR;
      const rect = element.getBoundingClientRect();
      if (rect.width <= 0 || rect.height <= 0) return DEFAULT_HEADER_COLOR;
      const left = (rect.left - displayedLeft) / displayedWidth;
      const top = (rect.top - displayedTop) / displayedHeight;
      const right = (rect.right - displayedLeft) / displayedWidth;
      const bottom = (rect.bottom - displayedTop) / displayedHeight;
      // object-fit: contain leaves a light layer around the image.
      if (right <= 0 || bottom <= 0 || left >= 1 || top >= 1) return '#111';
      const x = Math.max(0, Math.floor(left * canvasWidth));
      const y = Math.max(0, Math.floor(top * canvasHeight));
      const x2 = Math.min(canvasWidth, Math.ceil(right * canvasWidth));
      const y2 = Math.min(canvasHeight, Math.ceil(bottom * canvasHeight));
      if (x2 <= x || y2 <= y) return DEFAULT_HEADER_COLOR;
      const pixels = context.getImageData(x, y, x2 - x, y2 - y).data;
      let luminance = 0;
      let count = 0;
      for (let index = 0; index < pixels.length; index += 4) {
        const alpha = pixels[index + 3] / 255;
        // Composite transparency over the slideshow layer's light background.
        const red = pixels[index] * alpha + 223 * (1 - alpha);
        const green = pixels[index + 1] * alpha + 229 * (1 - alpha);
        const blue = pixels[index + 2] * alpha + 236 * (1 - alpha);
        luminance += 0.2126 * red + 0.7152 * green + 0.0722 * blue;
        count += 1;
      }
      const average = count ? luminance / count : NaN;
      return TabletLogic?.contrastTextColor
        ? TabletLogic.contrastTextColor(average)
        : (average >= 160 ? '#111' : DEFAULT_HEADER_COLOR);
    };

    headerColors = {
      clock: sampleRegion('.stage-header .clock-link'),
      weather: sampleRegion('.stage-header .stage-weather'),
    };
  } catch (error) {
    logClientFailure('Header background contrast', error);
    headerColors = { clock: DEFAULT_HEADER_COLOR, weather: DEFAULT_HEADER_COLOR };
  }
  applyHeaderColors();
}

function loadSlideshowSource(source) {
  return new Promise((resolve, reject) => {
    if (!slideshowImage) {
      reject(new Error('Slideshow image element missing.'));
      return;
    }
    let settled = false;
    const cleanup = () => {
      slideshowImage.removeEventListener('load', loaded);
      slideshowImage.removeEventListener('error', failed);
    };
    const loaded = () => {
      if (settled) return;
      settled = true;
      cleanup();
      if (typeof slideshowImage.decode === 'function') {
        slideshowImage.decode().then(resolve).catch(reject);
      } else {
        resolve();
      }
    };
    const failed = () => {
      if (settled) return;
      settled = true;
      cleanup();
      reject(new Error(`Unable to load ${source}`));
    };
    slideshowImage.addEventListener('load', loaded);
    slideshowImage.addEventListener('error', failed);
    slideshowImage.src = source;
    if (slideshowImage.complete && slideshowImage.naturalWidth > 0) loaded();
  });
}

function prepareSlideshowImage() {
  if (!stage || !slideshowImage) return Promise.resolve(false);
  if (imageAvailable) return Promise.resolve(true);
  if (imagePromise) return imagePromise;
  imagePromise = (async () => {
    try {
      await loadSlideshowSource(primarySlideshowSource);
      imageAvailable = true;
      fallbackUsed = false;
      stage.dataset.imageUnavailable = 'false';
      updateHeaderContrast();
      return true;
    } catch (error) {
      if (!fallbackUsed) {
        fallbackUsed = true;
        try {
          await loadSlideshowSource('/api/background');
          imageAvailable = true;
          stage.dataset.imageUnavailable = 'false';
          updateHeaderContrast();
          return true;
        } catch (fallbackError) {
          logClientFailure('Slideshow local fallback', fallbackError);
        }
      }
      imageAvailable = false;
      stage.dataset.imageUnavailable = 'true';
      headerColors = { clock: DEFAULT_HEADER_COLOR, weather: DEFAULT_HEADER_COLOR };
      applyHeaderColors();
      console.error('The slideshow image and its local fallback could not be loaded.');
      return false;
    } finally {
      imagePromise = null;
    }
  })();
  return imagePromise;
}

function setViewAccessibility(view) {
  if (!stage) return;
  const tabletFade = stage.querySelector('.tablet-fade');
  const slideshowLayer = stage.querySelector('.slideshow-layer');
  if (tabletFade) {
    tabletFade.inert = view !== 'tablet';
    tabletFade.setAttribute('aria-hidden', String(view !== 'tablet'));
  }
  if (slideshowLayer) {
    slideshowLayer.inert = view !== 'slideshow';
    slideshowLayer.setAttribute('aria-hidden', String(view !== 'slideshow'));
  }
  const clockLink = stage.querySelector('.stage-header .clock-link');
  if (clockLink) {
    const destination = view === 'tablet' ? 'slideshow' : 'tablet';
    clockLink.setAttribute('href', targetUrl(destination));
    clockLink.setAttribute('aria-label', view === 'tablet' ? 'Afficher le diaporama' : 'Afficher la tablette');
  }
}

function scheduleDwell() {
  if (!stage) return;
  clearTimeout(dwellTimer);
  const attribute = currentView === 'tablet' ? 'autoSlideshow' : 'autoTablet';
  const fallback = currentView === 'tablet' ? 900000 : 1200000;
  const duration = Number(stage.dataset[attribute]);
  dwellTimer = setTimeout(() => {
    requestView(currentView === 'tablet' ? 'slideshow' : 'tablet', { history: 'replace', automatic: true });
  }, Number.isFinite(duration) && duration > 0 ? duration : fallback);
}

function targetUrl(view) {
  const url = new URL(window.location.href);
  url.pathname = view === 'tablet' ? '/tablet' : '/slideshow';
  return `${url.pathname}${url.search}${url.hash}`;
}

function writeHistory(view, mode) {
  if (!mode || mode === 'none' || transitionState?.suppressHistory) return;
  const method = mode === 'push' ? 'pushState' : 'replaceState';
  window.history[method]({}, '', targetUrl(view));
}

async function animatePhase(phase, animations) {
  if (!stage) return;
  stage.dataset.phase = phase;
  applyHeaderColors();
  if (reduceMotion() || typeof Element === 'undefined' || typeof Element.prototype.animate !== 'function') return;
  const running = animations.map(({ selector, from, to, duration }) => {
    const element = stage.querySelector(selector);
    if (!element) return null;
    return element.animate([{ opacity: from }, { opacity: to }], {
      duration, easing: EASING, fill: 'forwards',
    });
  }).filter(Boolean);
  await Promise.all(running.map((animation) => animation.finished.catch(() => {})));
  running.forEach((animation) => animation.cancel());
}

function closeStageDialogs() {
  document.querySelectorAll('dialog[open]').forEach((dialog) => dialog.close());
}

async function requestView(view, { history = 'none', automatic = false } = {}) {
  if (!stage || (view !== 'tablet' && view !== 'slideshow')) return;
  if (transitionState) {
    // Only popstate is queued; repeated manual/automatic requests are ignored.
    if (history === 'none') {
      queuedTransition = { view, history: 'none' };
      transitionState.suppressHistory = true;
    }
    return;
  }
  if (view === currentView && !automatic) return;

  transitionState = { suppressHistory: false };
  clearTimeout(dwellTimer);
  stage.setAttribute('aria-busy', 'true');
  stage.dataset.transitioning = 'true';
  closeStageDialogs();

  if (view === 'slideshow') {
    const ready = await prepareSlideshowImage();
    if (!ready) {
      transitionState = null;
      stage.removeAttribute('aria-busy');
      delete stage.dataset.transitioning;
      scheduleDwell();
      if (queuedTransition) {
        const queued = queuedTransition;
        queuedTransition = null;
        requestView(queued.view, queued);
      }
      return;
    }
  }

  const previousView = currentView;
  stage.dispatchEvent(new CustomEvent('dashboard:viewwillchange', {
    detail: { view }, bubbles: true,
  }));

  if (previousView === 'tablet' && view === 'slideshow') {
    await animatePhase('content-out', [
      { selector: '.tablet-fade', from: 1, to: 0, duration: CONTENT_FADE_MS },
    ]);
    await animatePhase('background-in', [
      { selector: '.weather-background', from: 1, to: 0, duration: BACKGROUND_FADE_MS },
      { selector: '.weather-fx', from: 1, to: 0, duration: BACKGROUND_FADE_MS },
      { selector: '.slideshow-layer', from: 0, to: 1, duration: BACKGROUND_FADE_MS },
    ]);
  } else if (previousView === 'slideshow' && view === 'tablet') {
    applyTabletContext();
    await animatePhase('background-out', [
      { selector: '.slideshow-layer', from: 1, to: 0, duration: BACKGROUND_FADE_MS },
      { selector: '.weather-background', from: 0, to: 1, duration: BACKGROUND_FADE_MS },
      { selector: '.weather-fx', from: 0, to: 1, duration: BACKGROUND_FADE_MS },
    ]);
    await animatePhase('content-in', [
      { selector: '.tablet-fade', from: 0, to: 1, duration: CONTENT_FADE_MS },
    ]);
  }

  currentView = view;
  stage.dataset.view = view;
  stage.classList.toggle('slideshow-page', view === 'slideshow');
  delete stage.dataset.phase;
  applyHeaderColors();
  setViewAccessibility(view);
  stage.removeAttribute('aria-busy');
  delete stage.dataset.transitioning;
  writeHistory(view, history);
  scheduleDwell();
  transitionState = null;

  if (queuedTransition) {
    const queued = queuedTransition;
    queuedTransition = null;
    requestView(queued.view, queued);
  }
}

if (stage) {
  setViewAccessibility(currentView);
  applyHeaderColors();
  prepareSlideshowImage();
  window.addEventListener('resize', updateHeaderContrast);
  scheduleDwell();
  document.addEventListener('click', (event) => {
    const link = event.target.closest('[data-stage-toggle]');
    if (!link || !stage) return;
    event.preventDefault();
    const destination = new URL(link.href, window.location.origin).pathname === '/slideshow' ? 'slideshow' : 'tablet';
    requestView(destination, { history: 'push' });
  });
  window.addEventListener('popstate', () => {
    const view = window.location.pathname === '/slideshow' ? 'slideshow' : 'tablet';
    requestView(view, { history: 'none' });
  });
}

// ---------------------------------------------------------------------------
// Login (kept independent from the shared stage).
// ---------------------------------------------------------------------------
const loginForm = document.querySelector('#dashboard-login');
if (loginForm) {
  const usernameInput = document.querySelector('#username');
  const trustDeviceInput = document.querySelector('#trust-device');
  const deviceNameField = document.querySelector('#device-name-field');
  const deviceNameInput = document.querySelector('#device-name');
  const rememberedUsername = localStorage.getItem('dashboard:username');
  if (rememberedUsername) usernameInput.value = rememberedUsername;
  trustDeviceInput?.addEventListener('change', () => {
    if (deviceNameField) deviceNameField.hidden = !trustDeviceInput.checked;
  });
  loginForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const username = usernameInput.value.trim() || 'tablet';
    localStorage.setItem('dashboard:username', username);
    const password = document.querySelector('#password').value;
    const trustDevice = Boolean(trustDeviceInput?.checked);
    const deviceName = deviceNameInput?.value.trim() ?? '';
    const error = document.querySelector('#login-error');
    error.textContent = '';
    try {
      const response = await fetch('/api/login', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'include',
        body: JSON.stringify({ username, password, trustDevice, deviceName }),
      });
      if (response.status === 401) throw new Error('Identifiant ou mot de passe incorrect.');
      if (!response.ok) throw new Error('Impossible de se connecter au serveur.');
      const sessionResponse = await fetch('/api/session', { credentials: 'include', cache: 'no-store' });
      if (!sessionResponse.ok) throw new Error('Impossible de vérifier la session.');
      const session = await sessionResponse.json();
      if (session.authenticated !== true) throw new Error("La session n'a pas été établie.");
      const requested = document.querySelector('[data-login-redirect]')?.value ?? '';
      const safePath = requested.startsWith('/') && !requested.startsWith('//') && !requested.startsWith('/\\')
        ? requested : '/tablet';
      window.location.replace(safePath);
    } catch (err) {
      logClientFailure('Dashboard login', err);
      error.textContent = err instanceof Error ? err.message : 'Connexion impossible.';
    }
  });
}

// ---------------------------------------------------------------------------
// Timers and dialogs.
// ---------------------------------------------------------------------------
function timerSeconds(name) {
  const key = `timer-${name}`;
  const stored = getStoredValue(key);
  if (!stored) return 0;
  const endTime = Number(stored);
  if (!Number.isFinite(endTime)) {
    console.warn(`Invalid stored timer value (${key}); clearing it.`);
    removeStoredValue(key);
    return 0;
  }
  return Math.max(0, Math.floor((endTime - Date.now()) / 1000));
}
function formatSeconds(seconds) {
  const hours = Math.floor(seconds / 3600);
  const minutes = Math.floor((seconds % 3600) / 60);
  if (hours > 0) return `${hours}:${pad(minutes)}:${pad(seconds % 60)}`;
  return `${pad(minutes)}:${pad(seconds % 60)}`;
}
function beepTimer() {
  try {
    const context = new (window.AudioContext || window.webkitAudioContext)();
    const oscillator = context.createOscillator();
    oscillator.connect(context.destination);
    oscillator.frequency.value = 880;
    oscillator.start();
    oscillator.stop(context.currentTime + 0.35);
  } catch (error) {
    logClientFailure('Timer tone', error);
  }
  navigator.vibrate?.([500, 350, 500]);
}
const expiredTimers = new Set();
function refreshTimers() {
  document.querySelectorAll('[data-timer]').forEach((button) => {
    const name = button.dataset.timer;
    const seconds = timerSeconds(name);
    const target = button.querySelector('[data-timer-value]');
    if (target) target.textContent = formatSeconds(seconds);
    const stored = getStoredValue(`timer-${name}`);
    if (stored && Number(stored) <= Date.now() && !expiredTimers.has(name)) {
      expiredTimers.add(name);
      removeStoredValue(`timer-${name}`);
      beepTimer();
    } else if (stored && Number(stored) > Date.now()) {
      expiredTimers.delete(name);
    }
  });
}
refreshTimers();
setInterval(refreshTimers, 1000);

const dialog = document.querySelector('#timer-dialog');
let selectedTimer = null;
document.querySelectorAll('[data-timer]').forEach((button) => {
  button.addEventListener('click', () => {
    selectedTimer = button.dataset.timer;
    const input = document.querySelector('#timer-seconds');
    if (input) input.value = '0';
    dialog?.showModal();
  });
});
document.querySelectorAll('[data-add-seconds]').forEach((button) => {
  button.addEventListener('click', () => {
    const input = document.querySelector('#timer-seconds');
    if (input) input.value = String(Number(input.value) + Number(button.dataset.addSeconds));
  });
});
document.querySelector('#timer-reset')?.addEventListener('click', () => {
  const input = document.querySelector('#timer-seconds');
  if (input) input.value = '0';
});
document.querySelector('#timer-start')?.addEventListener('click', () => {
  if (!selectedTimer) return;
  const input = document.querySelector('#timer-seconds');
  const seconds = Number(input?.value);
  if (Number.isFinite(seconds) && seconds > 0) setStoredValue(`timer-${selectedTimer}`, String(Date.now() + seconds * 1000));
  else removeStoredValue(`timer-${selectedTimer}`);
  refreshTimers();
  dialog?.close();
});

function setWidgetError(selector, message) {
  const widget = document.querySelector(selector);
  if (!widget) return;
  let status = widget.querySelector('.widget-error');
  if (!status) {
    status = document.createElement('span');
    status.className = 'widget-error';
    status.setAttribute('role', 'status');
    widget.appendChild(status);
  }
  status.textContent = message;
}
function clearWidgetError(selector) {
  const status = document.querySelector(`${selector} .widget-error`);
  if (status?.parentNode) status.parentNode.removeChild(status);
}
function setWidgetState(name, state) {
  const widget = document.querySelector(`[data-widget="${name}"]`);
  if (!widget) return;
  if (state) widget.dataset.state = state;
  else delete widget.dataset.state;
}

// ---------------------------------------------------------------------------
// Weather forecast dialog and current weather header.
// ---------------------------------------------------------------------------
const weatherDialog = document.querySelector('#weather-dialog');
const weatherForecast = document.querySelector('#weather-forecast');
const weatherWidget = document.querySelector('[data-widget="weather"]');

function renderWeatherForecast(data) {
  if (!weatherForecast) return;
  clearChildren(weatherForecast);
  if (!Array.isArray(data?.daily) || data.daily.length === 0) {
    const message = document.createElement('p');
    message.textContent = 'Aucune prévision disponible.';
    weatherForecast.appendChild(message);
    return;
  }
  let renderedDays = 0;
  data.daily.forEach((day) => {
    const date = new Date(Number(day.dt) * 1000);
    if (!Number.isFinite(date.getTime())) return;
    const row = document.createElement('article');
    row.className = 'weather-day';
    const heading = document.createElement('div');
    heading.className = 'weather-day-heading';
    const dateLabel = document.createElement('h3');
    dateLabel.textContent = date.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' });
    heading.appendChild(dateLabel);
    if (typeof day.summary === 'string' && day.summary) {
      const summary = document.createElement('p');
      summary.textContent = day.summary;
      heading.appendChild(summary);
    }
    const iconCode = day.weather?.[0]?.icon;
    if (typeof iconCode === 'string' && /^[0-9]{2}[dn]$/.test(iconCode)) {
      const icon = document.createElement('img');
      icon.src = `https://openweathermap.org/img/wn/${iconCode}@2x.png`;
      icon.alt = day.weather?.[0]?.description || '';
      icon.loading = 'lazy';
      row.appendChild(icon);
    }
    const temperatures = document.createElement('p');
    temperatures.className = 'weather-day-temperatures';
    const minimum = Number(day.temp?.min);
    const maximum = Number(day.temp?.max);
    temperatures.textContent = `Min. ${Number.isFinite(minimum) ? `${Math.round(minimum)} °C` : '—'} · Max. ${Number.isFinite(maximum) ? `${Math.round(maximum)} °C` : '—'}`;
    const conditions = document.createElement('p');
    const windSpeed = Number(day.wind_speed);
    const rain = Number(day.rain);
    const precipitationProbability = Number(day.pop);
    const precipitationLabel = Number.isFinite(rain) ? `${rain} mm` : `${Number.isFinite(precipitationProbability) ? Math.round(precipitationProbability * 100) : 0} %`;
    conditions.textContent = `Vent ${Number.isFinite(windSpeed) ? windSpeed : '—'} m/s · Pluie ${precipitationLabel}`;
    row.append(heading, temperatures, conditions);
    weatherForecast.appendChild(row);
    renderedDays += 1;
  });
  if (renderedDays === 0) {
    const message = document.createElement('p');
    message.textContent = 'Aucune prévision disponible.';
    weatherForecast.appendChild(message);
  }
}

async function refreshEndpoint(endpoint, selector, render) {
  try {
    const response = await fetch(endpoint, { credentials: 'same-origin' });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error || `HTTP ${response.status}`);
    render(data);
    clearWidgetError(selector);
  } catch (error) {
    logClientFailure(`Dashboard request ${endpoint}`, error);
    setWidgetError(selector, error.message || 'Impossible d’actualiser ces données.');
  }
}

function renderWeather(data) {
  if (!data?.current) throw new Error('Réponse météo invalide.');
  latestWeather = data;
  applyTabletContext();
  if (weatherDialog?.open) renderWeatherForecast(data);
  const target = document.querySelector('[data-weather-current]');
  if (!target) return;
  clearChildren(target);
  const temperature = document.createElement('p');
  temperature.dataset.weatherTemperature = '';
  temperature.textContent = formatTemperature(data.current.temp);
  const description = document.createElement('span');
  description.dataset.weatherDescription = '';
  description.textContent = capitalize(data.current.weather?.[0]?.description || '');
  const humidity = document.createElement('small');
  humidity.dataset.weatherHumidity = '';
  humidity.textContent = Number.isFinite(Number(data.current.humidity)) ? `Humidité ${data.current.humidity} %` : '';
  target.append(temperature, description, humidity);
  updateHeaderContrast();
}

// ---------------------------------------------------------------------------
// Live widgets. All polling intervals and stream names remain unchanged.
// ---------------------------------------------------------------------------
if (stage) {
  const renderSolar = (data) => {
    const target = document.querySelector('[data-solar-production]');
    if (!target) return;
    if (data.available === false) {
      target.textContent = 'Indisponible';
      setWidgetState('solar', null);
      const status = document.querySelector('[data-solar-production-status]');
      if (status) status.textContent = '—';
      return;
    }
    if (typeof data.production !== 'number' || !Number.isFinite(data.production)) throw new Error('Production solaire indisponible.');
    target.textContent = `${formatNumber(data.production / 1000)} kW`;
    const status = document.querySelector('[data-solar-production-status]');
    if (status) status.textContent = data.production > 0 ? 'en production' : '—';
    setWidgetState('solar', data.production > 0 ? 'ok' : null);
  };
  const solarSource = new EventSource('/api/solar/stream');
  solarSource.addEventListener('solar', (event) => {
    try {
      renderSolar(JSON.parse(event.data));
    } catch (error) {
      logClientFailure('Dashboard solar stream payload', error);
      setWidgetError('[data-widget="solar"]', 'Données solaires invalides.');
    }
  });
  solarSource.onerror = () => {
    logClientFailure('Dashboard solar stream', new Error('stream interrompu'));
    setWidgetError('[data-widget="solar"]', 'Flux solaire interrompu, reconnexion…');
  };

  const solarKwhLabel = (value) => (typeof value === 'number' && Number.isFinite(value) ? value.toFixed(1).replace('.', ',') : '—');
  const renderSolarAdvice = (data) => {
    const todayTarget = document.querySelector('[data-solar-today]');
    const yesterdayTarget = document.querySelector('[data-solar-yesterday]');
    if (data.available !== true || !Array.isArray(data.days)) return;
    if (todayTarget) {
      const day = data.days.find((entry) => entry && entry.date === parisDate(0));
      if (day) {
        clearChildren(todayTarget);
        todayTarget.textContent = `prévu ce jour ${solarKwhLabel(day.kwh)}`;
        if (data.source !== 'llm') {
          const note = document.createElement('span');
          note.className = 'widget-detail-note';
          note.textContent = ' (modèle physique)';
          todayTarget.appendChild(note);
        }
      }
    }
    if (yesterdayTarget && data.yesterday?.date === parisDate(-1)) yesterdayTarget.textContent = `${solarKwhLabel(data.yesterday.kwh)} kWh`;
  };
  const refreshSolarAdvice = async () => {
    try {
      const response = await fetch('/api/solar/forecast/advice', { credentials: 'same-origin' });
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      renderSolarAdvice(await response.json());
    } catch (error) {
      logClientFailure('Dashboard solar advice', error);
    }
  };

  function heatIcon() {
    const namespace = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(namespace, 'svg');
    svg.setAttribute('class', 'heat');
    svg.setAttribute('viewBox', '0 0 26 34');
    svg.setAttribute('aria-hidden', 'true');
    [5, 13, 21].forEach((x) => {
      const path = document.createElementNS(namespace, 'path');
      path.setAttribute('d', `M${x} 32 q-5 -7 0 -15 t0 -15`);
      svg.appendChild(path);
    });
    return svg;
  }

  const renderHeating = (data) => {
    const widget = document.querySelector('[data-widget="heating"]');
    const container = widget?.querySelector('[data-heating-rooms]');
    if (!widget || !container || !Array.isArray(data.rooms)) throw new Error('Données chauffage invalides.');
    clearChildren(container);
    let heatingRooms = 0;
    data.rooms.forEach((room) => {
      const row = document.createElement('div');
      row.className = `r heating-row${room.heating ? ' on' : ''}`;
      row.dataset.heatingRoom = '';
      row.dataset.heating = String(Boolean(room.heating));
      row.roomData = room;
      const copy = document.createElement('div');
      copy.className = 'room-copy';
      copy.style.flex = '1';
      copy.appendChild(document.createTextNode(room.name || room.entityId || '?'));
      const detail = document.createElement('small');
      detail.className = 'room-detail';
      detail.dataset.roomDetail = '';
      copy.appendChild(detail);
      const value = document.createElement('b');
      value.className = 'room-value';
      value.dataset.roomTemperature = '';
      value.textContent = formatTemperature(room.temperature);
      row.append(copy, heatIcon(), value);
      container.appendChild(row);
      renderRoomDetail(row, room);
      if (room.heating) heatingRooms += 1;
    });
    if (data.rooms.length === 0) {
      const row = document.createElement('div');
      row.className = 'r';
      const copy = document.createElement('div');
      copy.textContent = '—';
      row.appendChild(copy);
      container.appendChild(row);
    }
    setWidgetState('heating', heatingRooms > 0 ? 'alert' : null);
  };
  const heatingSource = new EventSource('/api/heating/stream');
  heatingSource.addEventListener('heating', (event) => {
    try {
      renderHeating(JSON.parse(event.data));
    } catch (error) {
      logClientFailure('Dashboard heating stream payload', error);
      setWidgetError('[data-widget="heating"]', 'Données chauffage invalides.');
    }
  });
  heatingSource.onerror = () => {
    logClientFailure('Dashboard heating stream', new Error('stream interrompu'));
    setWidgetError('[data-widget="heating"]', 'Flux chauffage interrompu, reconnexion…');
  };

  const refreshThermor = () => refreshEndpoint('/api/thermor', '[data-widget="thermor"]', (data) => {
    if (!data || typeof data !== 'object' || Array.isArray(data)) throw new Error('État du chauffe-eau indisponible.');
    const thermor = TabletLogic.thermorStatus(data);
    const value = document.querySelector('[data-thermor-value]');
    if (value) value.textContent = thermor.value;
    const status = document.querySelector('[data-thermor-status]');
    if (status) status.textContent = thermor.status;
    const tank = document.querySelector('[data-widget="thermor"] [data-thermor-tank]');
    if (tank) {
      tank.style.setProperty('--thermor-level', `${thermor.levelPercent ?? 0}%`);
      tank.dataset.level = thermor.levelPercent === null ? 'unknown' : 'known';
    }
    const heatingLabel = document.querySelector('[data-thermor-heating]');
    const absenceLabel = document.querySelector('[data-thermor-absence]');
    if (heatingLabel) heatingLabel.hidden = true;
    if (absenceLabel) absenceLabel.hidden = true;
    setWidgetState('thermor', data.absenceMode ? 'off' : data.heatingState ? 'alert' : null);
  });
  const refreshAirQuality = () => refreshEndpoint('/api/airQuality', '[data-widget="air-quality"]', (data) => {
    if (data.score === undefined) throw new Error('Qualité de l’air indisponible.');
    const value = document.querySelector('[data-air-score]');
    if (value) value.textContent = formatNumber(data.score);
    const status = document.querySelector('[data-air-status]');
    if (status) status.textContent = data.status || '';
  });
  const refreshWaterQuality = () => refreshEndpoint('/api/waterQuality', '[data-widget="water-quality"]', (data) => {
    if (data.score === undefined) throw new Error('Qualité de l’eau indisponible.');
    const value = document.querySelector('[data-water-score]');
    if (value) value.textContent = formatNumber(data.score);
    const status = document.querySelector('[data-water-status]');
    if (status) status.textContent = data.status || '';
  });
  const refreshFuel = () => refreshEndpoint('/api/fuel', '[data-widget="fuel"]', (data) => {
    if (!data || typeof data !== 'object') throw new Error('Données carburant invalides.');
    const sp95 = document.querySelector('[data-fuel-sp95]');
    const sp98 = document.querySelector('[data-fuel-sp98]');
    const diesel = document.querySelector('[data-fuel-diesel]');
    if (sp95) sp95.textContent = formatPrice(data.SP95E10?.price);
    if (sp98) sp98.textContent = formatPrice(data.SP98?.price);
    if (diesel) diesel.textContent = formatPrice(data.Gazole?.price);
  });
  const refreshWaste = () => refreshEndpoint('/api/local/waste', '[data-widget="waste"]', (data) => {
    const target = document.querySelector('[data-waste-list]');
    if (!target || !data || typeof data !== 'object') throw new Error('Calendrier des déchets indisponible.');
    clearChildren(target);
    const today = parisDate(0);
    [['recycling', 'Tri'], ['household', 'Ordures']].forEach(([key, label]) => {
      const row = document.createElement('div');
      row.className = 'r waste-row';
      const copy = document.createElement('div');
      const name = document.createElement('i');
      name.className = 'collection-name';
      name.textContent = label;
      const date = document.createElement('small');
      date.className = 'collection-date';
      copy.append(name, date);
      const days = document.createElement('b');
      days.className = 'collection-days';
      if (typeof data[key] === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(data[key])) {
        const value = new Date(`${data[key]}T12:00:00Z`);
        date.textContent = data[key] === today ? 'Aujourd’hui' : value.toLocaleDateString('fr-FR', { timeZone: 'Europe/Paris', weekday: 'short', day: 'numeric', month: 'short' });
        const difference = TabletLogic?.calendarDaysBetween(data[key], today);
        days.textContent = Number.isFinite(difference) ? `${difference} j` : '—';
      } else {
        date.textContent = 'Indisponible';
        days.textContent = '—';
      }
      row.append(copy, days);
      target.appendChild(row);
    });
  });

  let latestTrains = null;
  const renderTrains = () => {
    const target = document.querySelector('[data-trains-list]');
    const status = document.querySelector('[data-trains-status]');
    if (!target || !latestTrains) return;
    const data = latestTrains;
    clearChildren(target);
    if (!data.available) {
      target.textContent = 'Horaires indisponibles.';
      if (status) {
        status.textContent = 'Train Nomade · SNCF';
        status.dataset.stale = 'true';
      }
      return;
    }
    if (status) {
      const collected = new Date(data.collectedAt);
      const time = Number.isFinite(collected.getTime()) ? collected.toLocaleTimeString('fr-FR', { timeZone: 'Europe/Paris', hour: '2-digit', minute: '2-digit' }) : '—';
      status.textContent = `${data.stale ? 'Direct indisponible · relevé' : 'Relevé'} ${time} · Train Nomade / SNCF`;
      status.dataset.stale = String(data.stale);
    }
    if (!Array.isArray(data.departures) || data.departures.length === 0) {
      target.textContent = 'Aucun départ connu dans le flux.';
      return;
    }
    data.departures.forEach((train) => {
      const row = document.createElement('div');
      row.className = 'r train-row';
      const copy = document.createElement('div');
      copy.className = 'room-copy';
      copy.appendChild(document.createTextNode(train.destination || '—'));
      const detail = document.createElement('small');
      detail.className = 'train-detail';
      const scheduled = new Date(train.scheduled);
      const estimated = new Date(train.estimated || train.scheduled);
      const live = !data.stale && !train.noRealtime && !train.cancelled && Number.isFinite(estimated.getTime());
      const displayDate = live ? estimated : scheduled;
      const timeLabel = Number.isFinite(displayDate.getTime()) ? displayDate.toLocaleTimeString('fr-FR', { timeZone: 'Europe/Paris', hour: '2-digit', minute: '2-digit' }) : '—';
      const details = [timeLabel];
      if (!data.stale && train.platform) details.push(`voie ${train.platform}`);
      if (!data.stale && train.noRealtime && !train.cancelled) details.push('horaire');
      detail.textContent = details.join(' · ');
      copy.appendChild(detail);
      const value = document.createElement('b');
      value.className = 'train-value';
      if (train.cancelled && !data.stale) value.textContent = 'supprimé';
      else if (live) {
        const minutes = Math.floor((estimated.getTime() - Date.now()) / 60000);
        const number = document.createElement('em');
        number.textContent = String(minutes);
        value.append(number, document.createTextNode(' min'));
      } else value.textContent = '—';
      row.append(copy, value);
      target.appendChild(row);
    });
  };
  const refreshTrains = () => refreshEndpoint('/api/local/trains', '[data-widget="trains"]', (data) => {
    if (!data || typeof data.available !== 'boolean') throw new Error('Horaires indisponibles.');
    latestTrains = data;
    renderTrains();
  });
  setInterval(renderTrains, 30000);

  const refreshWeather = () => refreshEndpoint('/api/weather', '[data-widget="weather"]', renderWeather);

  // One visible news line, rotating every six seconds; no pagination dots.
  const NEWS_SLIDE_SECONDS = 6;
  const NEWS_MAX_ITEMS = 3;
  let newsSlides = [];
  let newsIndex = 0;
  let newsTimer = null;
  const showNewsSlide = (index) => {
    if (newsSlides.length === 0) return;
    newsIndex = (index + newsSlides.length) % newsSlides.length;
    newsSlides.forEach((slide, i) => slide.classList.toggle('active', i === newsIndex));
  };
  const startNewsRotation = () => {
    clearInterval(newsTimer);
    if (newsSlides.length > 1) newsTimer = setInterval(() => showNewsSlide(newsIndex + 1), NEWS_SLIDE_SECONDS * 1000);
  };
  const refreshNews = () => refreshEndpoint('/api/news', '[data-widget="news"]', (data) => {
    const container = document.querySelector('[data-news-carousel]');
    if (!container || !Array.isArray(data.items)) throw new Error('Réponse actualités invalide.');
    clearInterval(newsTimer);
    clearChildren(container);
    newsSlides = [];
    data.items.slice(0, NEWS_MAX_ITEMS).forEach((item) => {
      const link = document.createElement('a');
      link.href = item.link;
      link.dataset.newsArticle = '';
      link.dataset.newsTitle = item.title;
      link.textContent = `Actus SSF — ${item.title}`;
      container.appendChild(link);
      newsSlides.push(link);
    });
    if (newsSlides.length === 0) {
      const empty = document.createElement('span');
      empty.textContent = 'Actus SSF — Aucune actualité disponible.';
      container.appendChild(empty);
    }
    showNewsSlide(0);
    startNewsRotation();
  });

  refreshThermor();
  refreshAirQuality();
  refreshWaterQuality();
  refreshFuel();
  refreshWaste();
  refreshTrains();
  refreshWeather();
  refreshNews();
  refreshSolarAdvice();
  setInterval(refreshThermor, 120000);
  setInterval(refreshAirQuality, 86400000);
  setInterval(refreshWaterQuality, 720000);
  setInterval(refreshFuel, 21600000);
  setInterval(refreshWaste, 3600000);
  setInterval(refreshTrains, 120000);
  setInterval(refreshWeather, 600000);
  setInterval(refreshNews, 900000);
  setInterval(refreshSolarAdvice, 900000);
}

weatherWidget?.addEventListener('click', () => {
  if (!weatherDialog) return;
  if (latestWeather) renderWeatherForecast(latestWeather);
  else if (weatherForecast) weatherForecast.textContent = 'Les prévisions ne sont pas encore disponibles.';
  weatherDialog.showModal();
});
weatherDialog?.addEventListener('click', (event) => {
  if (event.target === weatherDialog) weatherDialog.close();
});

const newsDialog = document.querySelector('#news-dialog');
const newsFrame = document.querySelector('#news-frame');
const newsDialogTitle = document.querySelector('#news-dialog-title');
const newsFallbackLink = document.querySelector('#news-fallback-link');
document.addEventListener('click', (event) => {
  const link = event.target.closest('a[data-news-article]');
  if (!link || !newsDialog || !newsFrame || !newsDialogTitle || !newsFallbackLink) return;
  let articleUrl;
  try {
    articleUrl = new URL(link.href, window.location.origin);
  } catch (error) {
    logClientFailure('News article URL', error);
    event.preventDefault();
    return;
  }
  if (!['http:', 'https:'].includes(articleUrl.protocol)) {
    event.preventDefault();
    console.warn('Refusing to open a news article with an unsupported URL scheme.');
    return;
  }
  event.preventDefault();
  newsDialogTitle.textContent = link.dataset.newsTitle || link.textContent;
  newsFrame.src = articleUrl.href;
  newsFallbackLink.href = articleUrl.href;
  newsDialog.showModal();
});
newsDialog?.addEventListener('close', () => {
  if (newsFrame) newsFrame.src = 'about:blank';
});
newsDialog?.addEventListener('click', (event) => {
  if (event.target === newsDialog) newsDialog.close();
});
