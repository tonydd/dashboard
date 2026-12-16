const pad = (value) => String(value).padStart(2, '0');
const logClientFailure = (action, error) => {
  console.warn(`${action} failed`, error && error.name ? error.name : 'Error');
};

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

function updateClock() {
  const now = new Date();
  const date = now.toLocaleDateString('fr-FR', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
  const time = `${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`;
  document.querySelectorAll('[data-clock-date]').forEach((element) => element.textContent = date);
  document.querySelectorAll('[data-clock-time]').forEach((element) => element.textContent = time);
}

updateClock();
setInterval(updateClock, 1000);

// Keep the screen on while the dashboard is visible; the kiosk browser used
// to handle this and Chrome relies on the Screen Wake Lock API instead.
let wakeLock = null;
async function requestWakeLock() {
  if (!navigator.wakeLock) return;
  try {
    if (!wakeLock || wakeLock.released) {
      wakeLock = await navigator.wakeLock.request('screen');
    }
  } catch (error) {
    logClientFailure('Screen wake lock', error);
  }
}
document.addEventListener('visibilitychange', () => {
  if (document.visibilityState === 'visible') requestWakeLock();
});
requestWakeLock();

const tablet = document.querySelector('[data-auto-slideshow]');
if (tablet) {
  setTimeout(() => window.location.replace('/slideshow'), Number(tablet.dataset.autoSlideshow));
}

// /slideshow loops back to /tablet after its configured duration so the two
// screens alternate without any interaction.
const slideshow = document.querySelector('[data-auto-tablet]');
if (slideshow) {
  setTimeout(() => window.location.replace('/tablet'), Number(slideshow.dataset.autoTablet));
}

const slideshowImage = document.querySelector('.slideshow-image');
slideshowImage?.addEventListener('error', () => {
  if (slideshowImage.dataset.localFallback) {
    console.error('The slideshow image and its local fallback could not be loaded.');
    return;
  }
  slideshowImage.dataset.localFallback = 'true';
  console.warn('The requested slideshow image could not be loaded; trying the local background.');
  slideshowImage.src = '/api/background';
});

const loginForm = document.querySelector('#dashboard-login');
if (loginForm) {
  const usernameInput = document.querySelector('#username');
  const trustDeviceInput = document.querySelector('#trust-device');
  const deviceNameField = document.querySelector('#device-name-field');
  const deviceNameInput = document.querySelector('#device-name');
  const rememberedUsername = localStorage.getItem('dashboard:username');
  if (rememberedUsername) usernameInput.value = rememberedUsername;
  trustDeviceInput?.addEventListener('change', () => {
    if (deviceNameField) {
      deviceNameField.hidden = !trustDeviceInput.checked;
    }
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
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'include',
        body: JSON.stringify({ username, password, trustDevice, deviceName }),
      });
      if (response.status === 401) throw new Error('Identifiant ou mot de passe incorrect.');
      if (!response.ok) throw new Error('Impossible de se connecter au serveur.');
      const sessionResponse = await fetch('/api/session', {
        credentials: 'include',
        cache: 'no-store',
      });
      if (!sessionResponse.ok) throw new Error('Impossible de vérifier la session.');
      const session = await sessionResponse.json();
      if (session.authenticated !== true) throw new Error("La session n'a pas été établie.");
      // Send the user back to the page they asked for before being shown
      // the login form; only same-origin relative URLs are accepted.
      const requested = document.querySelector('[data-login-redirect]')?.value ?? '';
      const safePath = requested.startsWith('/') && !requested.startsWith('//') && !requested.startsWith('/\\')
        ? requested
        : '/tablet';
      window.location.replace(safePath);
    } catch (err) {
      logClientFailure('Dashboard login', err);
      error.textContent = err instanceof Error ? err.message : 'Connexion impossible.';
    }
  });
}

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
  return `${pad(hours)}:${pad(minutes)}:${pad(seconds % 60)}`;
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
    button.querySelector('[data-timer-value]').textContent = formatSeconds(seconds);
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
    document.querySelector('#timer-seconds').value = '0';
    dialog.showModal();
  });
});
document.querySelectorAll('[data-add-seconds]').forEach((button) => {
  button.addEventListener('click', () => {
    const input = document.querySelector('#timer-seconds');
    input.value = String(Number(input.value) + Number(button.dataset.addSeconds));
  });
});
document.querySelector('#timer-reset')?.addEventListener('click', () => {
  document.querySelector('#timer-seconds').value = '0';
});
document.querySelector('#timer-start')?.addEventListener('click', () => {
  if (!selectedTimer) return;
  const seconds = Number(document.querySelector('#timer-seconds').value);
  if (Number.isFinite(seconds) && seconds > 0) {
    setStoredValue(`timer-${selectedTimer}`, String(Date.now() + seconds * 1000));
  } else {
    removeStoredValue(`timer-${selectedTimer}`);
  }
  refreshTimers();
  dialog.close();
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
  if (status && status.parentNode) status.parentNode.removeChild(status);
}

// Generic widget state: drives the border color/animation declared in CSS
// (.widget[data-state]). Pass null to clear the state. Options:
// - duration: CSS value for --state-duration, the border spin speed
//   (shorter = faster); omit for the default fixed speed.
// - borderColor: CSS value for --state-border, overriding the color declared
//   in CSS for the state (inline style wins over the class rule).
function setWidgetState(name, state, { duration, borderColor } = {}) {
  const widget = document.querySelector(`[data-widget="${name}"]`);
  if (!widget) return;
  if (state) {
    widget.dataset.state = state;
    if (duration) widget.style.setProperty('--state-duration', duration);
    else widget.style.removeProperty('--state-duration');
    if (borderColor) widget.style.setProperty('--state-border', borderColor);
    else widget.style.removeProperty('--state-border');
  } else {
    delete widget.dataset.state;
    widget.style.removeProperty('--state-duration');
    widget.style.removeProperty('--state-border');
  }
}

// Manual production tiers for the solar widget border: from a production
// in watts (inclusive) to the border spin duration and border color, from a
// pale yellow at low production to a vivid yellow at high production; 600 W
// and above spin at the fastest speed with the most vivid yellow.
const SOLAR_SPEED_TIERS = [
  [600, '3.2s', '#ffd400'],
  [400, '4s', '#f5c518'],
  [250, '5s', '#e6bd3a'],
  [100, '7.5s', '#d4b95c'],
  [0, '9s', '#c3b26e'],
];

function solarBorderDuration(watts) {
  for (const [threshold, duration] of SOLAR_SPEED_TIERS) {
    if (watts >= threshold) return duration;
  }
  return SOLAR_SPEED_TIERS[SOLAR_SPEED_TIERS.length - 1][1];
}

function solarBorderColor(watts) {
  for (const [threshold, , color] of SOLAR_SPEED_TIERS) {
    if (watts >= threshold) return color;
  }
  return SOLAR_SPEED_TIERS[SOLAR_SPEED_TIERS.length - 1][2];
}

function clearChildren(element) {
  while (element.firstChild) {
    element.removeChild(element.firstChild);
  }
}

const weatherDialog = document.querySelector('#weather-dialog');
const weatherForecast = document.querySelector('#weather-forecast');
const weatherWidget = document.querySelector('[data-widget="weather"]');
let latestWeather = null;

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
    dateLabel.textContent = date.toLocaleDateString('fr-FR', {
      weekday: 'long',
      day: 'numeric',
      month: 'long',
    });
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
    const precipitationLabel = Number.isFinite(rain)
      ? `${rain} mm`
      : `${Number.isFinite(precipitationProbability) ? Math.round(precipitationProbability * 100) : 0} %`;
    conditions.textContent = `Vent ${Number.isFinite(windSpeed) ? windSpeed : '—'} m/s · Pluie ${precipitationLabel}`;

    row.appendChild(heading);
    row.appendChild(temperatures);
    row.appendChild(conditions);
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
    if (!response.ok) {
      throw new Error(data.error || `HTTP ${response.status}`);
    }
    render(data);
    clearWidgetError(selector);
  } catch (error) {
    logClientFailure(`Dashboard request ${endpoint}`, error);
    setWidgetError(selector, error.message || 'Impossible d’actualiser ces données.');
  }
}

if (tablet) {
  // The solar value changes every few seconds: a server-sent events stream
  // replaces periodic polling and pushes each change as soon as it is recorded.
  const renderSolar = (data) => {
    const target = document.querySelector('[data-widget="solar"] strong');
    if (target && data.available === false) {
      target.textContent = 'Indisponible';
      setWidgetState('solar', null);
      clearWidgetError('[data-widget="solar"]');
      return;
    }
    if (!target || typeof data.production !== 'number' || !Number.isFinite(data.production)) throw new Error('Production solaire indisponible.');
    const watts = data.production;
    target.textContent = `${watts} W`;
    setWidgetState('solar', watts > 0 ? 'ok' : null, {
      duration: solarBorderDuration(watts),
      borderColor: solarBorderColor(watts),
    });
    clearWidgetError('[data-widget="solar"]');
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
    // EventSource reconnects on its own; the error state is cleared by the
    // next event received after the reconnection.
    logClientFailure('Dashboard solar stream', new Error('stream interrompu'));
    setWidgetError('[data-widget="solar"]', 'Flux solaire interrompu, reconnexion…');
  };
  // Prévision solaire journalière (base physique + LLM local), rafraîchie par
  // polling : deux lignes de détail que le SSE ne touche jamais. En cas
  // d'échec, les valeurs affichées sont conservées — le SSE reste propriétaire
  // de l'état et de la ligne d'erreur de la carte.
  const parisDate = (offsetDays) => new Intl.DateTimeFormat('fr-CA', {
    timeZone: 'Europe/Paris',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(new Date(Date.now() + offsetDays * 86400000));
  const solarKwhLabel = (value) => (typeof value === 'number' && Number.isFinite(value) ? value.toFixed(1).replace('.', ',') : '—');
  const renderSolarAdvice = (data) => {
    const todayTarget = document.querySelector('[data-solar-today]');
    const yesterdayTarget = document.querySelector('[data-solar-yesterday]');
    if (!todayTarget && !yesterdayTarget) return;
    if (data.available !== true || !Array.isArray(data.days)) return;
    if (todayTarget) {
      const day = data.days.find((entry) => entry && entry.date === parisDate(0));
      if (day) {
        todayTarget.textContent = `Prévision : ${solarKwhLabel(day.kwh)} kWh aujourd'hui`;
        if (data.source !== 'llm') {
          const note = document.createElement('span');
          note.className = 'widget-detail-note';
          note.textContent = '(modèle physique)';
          todayTarget.appendChild(note);
        }
      }
    }
    if (yesterdayTarget && data.yesterday && data.yesterday.date === parisDate(-1)) {
      yesterdayTarget.textContent = `Hier : ${solarKwhLabel(data.yesterday.kwh)} kWh`;
    }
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
  // Heating rooms come from Home Assistant through the same push-then-SSE
  // pattern as the solar value: the collector records states, this stream
  // pushes each change to the tablet.
  const renderHeating = (data) => {
    const widget = document.querySelector('[data-widget="heating"]');
    if (!widget || !Array.isArray(data.rooms)) throw new Error('Données chauffage invalides.');
    let container = widget.querySelector('[data-heating-rooms]');
    // The server renders the empty state without a rooms container; create it
    // on the first event that carries rooms.
    if (!container) {
      if (data.rooms.length === 0) return;
      container = document.createElement('div');
      container.dataset.heatingRooms = '';
      const placeholder = widget.querySelector('strong');
      if (placeholder) placeholder.remove();
      widget.appendChild(container);
    }
    clearChildren(container);
    let heatingRooms = 0;
    data.rooms.forEach((room) => {
      const row = document.createElement('div');
      row.className = 'heating-row';
      const label = document.createElement('span');
      label.textContent = room.name || room.entityId || '?';
      const value = document.createElement('strong');
      const temperature = Number(room.temperature);
      const setpoint = room.setpoint === null ? NaN : Number(room.setpoint);
      value.textContent = `${Number.isFinite(temperature) ? temperature.toFixed(1) : '—'} °C`;
      if (Number.isFinite(setpoint)) {
        const target = document.createElement('em');
        target.textContent = `→ ${setpoint.toFixed(1)} °C`;
        value.appendChild(target);
      }
      row.appendChild(label);
      row.appendChild(value);
      if (room.humidity !== null && room.humidity !== undefined && Number.isFinite(Number(room.humidity))) {
        const humidity = document.createElement('span');
        humidity.className = 'heating-humidity';
        humidity.textContent = `${Math.round(Number(room.humidity))} %`;
        row.appendChild(humidity);
      }
      // Widget-level animated alert border as soon as one actuator heats,
      // on top of the per-room "En chauffe" label.
      if (room.heating) {
        heatingRooms += 1;
        const active = document.createElement('span');
        active.className = 'heating-active';
        active.textContent = 'En chauffe';
        row.appendChild(active);
      }
      container.appendChild(row);
    });
    setWidgetState('heating', heatingRooms > 0 ? 'alert' : null);
    clearWidgetError('[data-widget="heating"]');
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
    const widget = document.querySelector('[data-widget="thermor"]');
    if (!widget || data.available40Degrees === undefined) throw new Error('État du chauffe-eau indisponible.');
    widget.querySelector('strong').textContent = `${Math.round(data.available40Degrees * 100 / 200)} %`;
    setWidgetState('thermor', data.absenceMode ? 'off' : (data.heatingState ? 'alert' : null));
    const absenceLabel = widget.querySelector('[data-thermor-absence]');
    if (absenceLabel) {
      absenceLabel.hidden = !data.absenceMode;
      absenceLabel.textContent = data.nextHeatingSlot
        ? `Inactif · prochaine chauffe ${data.nextHeatingSlot}`
        : 'Inactif';
    }
    const heatingLabel = widget.querySelector('[data-thermor-heating]');
    if (data.heatingState && !heatingLabel) {
      const label = document.createElement('span');
      label.dataset.thermorHeating = '';
      label.textContent = 'En chauffe';
      widget.appendChild(label);
    } else if (heatingLabel) {
      heatingLabel.hidden = !data.heatingState;
    }
  });
  const refreshAirQuality = () => refreshEndpoint('/api/airQuality', '[data-widget="air-quality"]', (data) => {
    const target = document.querySelector('[data-widget="air-quality"] strong');
    if (!target || data.score === undefined) throw new Error('Qualité de l’air indisponible.');
    target.textContent = `${data.score}/10`;
  });
  const refreshWaterQuality = () => refreshEndpoint('/api/waterQuality', '[data-widget="water-quality"]', (data) => {
    const target = document.querySelector('[data-widget="water-quality"] strong');
    if (!target || data.score === undefined) throw new Error('Qualité de l’eau indisponible.');
    target.textContent = `${data.score}/10`;
  });
  const refreshFuel = () => refreshEndpoint('/api/fuel', '[data-widget="fuel"]', (data) => {
    const target = document.querySelector('[data-widget="fuel"]');
    if (!target || !data || typeof data !== 'object') throw new Error('Données carburant invalides.');
    target.querySelectorAll('.fuel-row').forEach((row) => row.parentNode.removeChild(row));
    Object.entries(data).forEach(([name, item]) => {
      const row = document.createElement('div');
      row.className = 'fuel-row';
      const label = document.createElement('span');
      const price = document.createElement('strong');
      label.textContent = name;
      price.textContent = `${item.price ?? '—'} €`;
      row.appendChild(label);
      row.appendChild(price);
      target.appendChild(row);
    });
  });
  const refreshWaste = () => refreshEndpoint('/api/local/waste', '[data-widget="waste"]', (data) => {
    const target = document.querySelector('[data-waste-list]');
    if (!target || !data || typeof data !== 'object') throw new Error('Calendrier des déchets indisponible.');
    clearChildren(target);
    const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Paris' }).format(new Date());
    [['household', 'Ordures'], ['recycling', 'Tri']].forEach(([key, label]) => {
      const row = document.createElement('div');
      row.className = 'local-row';
      const name = document.createElement('span');
      const date = document.createElement('strong');
      name.textContent = label;
      if (typeof data[key] === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(data[key])) {
        const value = new Date(`${data[key]}T12:00:00+01:00`);
        date.textContent = data[key] === today ? "Aujourd’hui" : value.toLocaleDateString('fr-FR', {
          timeZone: 'Europe/Paris', weekday: 'short', day: 'numeric', month: 'short',
        });
      } else {
        date.textContent = 'Indisponible';
      }
      row.append(name, date);
      target.appendChild(row);
    });
  });
  const refreshTrains = () => refreshEndpoint('/api/local/trains', '[data-widget="trains"]', (data) => {
    const target = document.querySelector('[data-trains-list]');
    const status = document.querySelector('[data-trains-status]');
    if (!target || !status || !data || typeof data.available !== 'boolean') throw new Error('Horaires indisponibles.');
    clearChildren(target);
    if (!data.available) {
      target.textContent = 'Horaires indisponibles.';
      status.textContent = 'Train Nomade · SNCF';
      status.dataset.stale = 'true';
      return;
    }
    if (!Array.isArray(data.departures)) throw new Error('Réponse trains invalide.');
    const collected = new Date(data.collectedAt);
    status.dataset.stale = String(data.stale);
    const time = Number.isFinite(collected.getTime())
      ? collected.toLocaleTimeString('fr-FR', { timeZone: 'Europe/Paris', hour: '2-digit', minute: '2-digit' }) : '—';
    status.textContent = `${data.stale ? 'Direct indisponible · relevé' : 'Relevé'} ${time} · Train Nomade / SNCF`;
    if (data.departures.length === 0) {
      target.textContent = 'Aucun départ connu dans le flux.';
    }
    data.departures.forEach((train) => {
      const row = document.createElement('div');
      row.className = 'local-row';
      const destination = document.createElement('span');
      const departure = document.createElement('strong');
      const scheduled = new Date(train.scheduled);
      const timeLabel = Number.isFinite(scheduled.getTime())
        ? scheduled.toLocaleTimeString('fr-FR', { timeZone: 'Europe/Paris', hour: '2-digit', minute: '2-digit' }) : '—';
      destination.textContent = train.destination;
      departure.textContent = !data.stale && train.cancelled ? `${timeLabel} supprimé`
        : `${timeLabel}${!data.stale && !train.noRealtime && train.delay >= 60 ? ` +${Math.round(train.delay / 60)} min` : ''}${!data.stale && train.platform ? ` · ${train.platform}` : ''}`;
      if (!data.stale && train.noRealtime && !train.cancelled) departure.textContent += ' · horaire';
      row.append(destination, departure);
      target.appendChild(row);
    });
  });
  const refreshWeather = () => refreshEndpoint('/api/weather', '[data-widget="weather"]', (data) => {
    const target = document.querySelector('[data-widget="weather"] [data-weather-current]');
    if (!target || !data.current) throw new Error('Réponse météo invalide.');
    latestWeather = data;
    if (weatherDialog?.open) renderWeatherForecast(data);
    const temperature = document.createElement('strong');
    const description = document.createElement('span');
    const humidity = document.createElement('span');
    temperature.textContent = `${Math.round(data.current.temp)} °C`;
    description.textContent = data.current.weather?.[0]?.description || '';
    humidity.textContent = Number.isFinite(Number(data.current.humidity)) ? `Humidité ${data.current.humidity} %` : '';
    clearChildren(target);
    target.appendChild(temperature);
    target.appendChild(description);
    target.appendChild(humidity);
  });
  // News carousel: only the three latest items, one visible at a time,
  // rotating every NEWS_SLIDE_SECONDS with clickable dots. The widget keeps
  // its height stable by stacking all slides in the same grid cell.
  const NEWS_SLIDE_SECONDS = 6;
  const NEWS_MAX_ITEMS = 3;
  let newsSlides = [];
  let newsIndex = 0;
  let newsTimer = null;

  const showNewsSlide = (index) => {
    const dots = document.querySelectorAll('[data-widget="news"] .news-dot');
    if (newsSlides.length === 0) return;
    newsIndex = (index + newsSlides.length) % newsSlides.length;
    newsSlides.forEach((slide, i) => slide.classList.toggle('active', i === newsIndex));
    dots.forEach((dot, i) => dot.classList.toggle('active', i === newsIndex));
  };

  const startNewsRotation = () => {
    clearInterval(newsTimer);
    if (newsSlides.length > 1) {
      newsTimer = setInterval(() => showNewsSlide(newsIndex + 1), NEWS_SLIDE_SECONDS * 1000);
    }
  };

  const refreshNews = () => refreshEndpoint('/api/news', '[data-widget="news"]', (data) => {
    const widget = document.querySelector('[data-widget="news"]');
    const container = widget?.querySelector('[data-news-carousel]');
    const dots = widget?.querySelector('[data-news-dots]');
    if (!container || !dots || !Array.isArray(data.items)) throw new Error('Réponse actualités invalide.');
    clearInterval(newsTimer);
    clearChildren(container);
    clearChildren(dots);
    newsSlides = [];
    data.items.slice(0, NEWS_MAX_ITEMS).forEach((item) => {
      const link = document.createElement('a');
      link.href = item.link;
      link.dataset.newsArticle = '';
      link.dataset.newsTitle = item.title;
      link.textContent = item.title;
      container.appendChild(link);
      newsSlides.push(link);
    });
    newsSlides.forEach((_, i) => {
      const dot = document.createElement('button');
      dot.type = 'button';
      dot.className = 'news-dot';
      dot.setAttribute('aria-label', `Actualité ${i + 1} sur ${newsSlides.length}`);
      dot.addEventListener('click', () => {
        showNewsSlide(i);
        startNewsRotation();
      });
      dots.appendChild(dot);
    });
    dots.hidden = newsSlides.length < 2;
    if (newsSlides.length === 0) {
      const empty = document.createElement('span');
      empty.textContent = 'Aucune actualité disponible.';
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
  if (latestWeather) {
    renderWeatherForecast(latestWeather);
  } else if (weatherForecast) {
    weatherForecast.textContent = 'Les prévisions ne sont pas encore disponibles.';
  }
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

const clock = document.querySelector('[data-drag-clock]');
if (clock) {
  const storageKey = 'slideshow-datetime-position';
  let position = { x: 50, y: 10 };
  try {
    const rawPosition = getStoredValue(storageKey);
    const stored = rawPosition ? JSON.parse(rawPosition) : null;
    if (stored && !Array.isArray(stored) && Number.isFinite(stored.x) && Number.isFinite(stored.y)) {
      position = stored;
    } else if (rawPosition) {
      console.warn('Invalid slideshow clock position; using the default.');
    }
  } catch (error) {
    logClientFailure('Slideshow clock position parsing', error);
  }

  function applyPosition() {
    position.x = Math.min(90, Math.max(0, position.x));
    position.y = Math.min(90, Math.max(0, position.y));
    clock.style.left = `${position.x}%`;
    clock.style.top = `${position.y}%`;
  }
  applyPosition();

  let dragging = false;
  let moved = false;
  let startX = 0;
  let startY = 0;
  let startPosition = null;

  function getCoordinates(event) {
    const touch = event.touches && event.touches.length
      ? event.touches[0]
      : (event.changedTouches && event.changedTouches.length ? event.changedTouches[0] : event);
    return { x: touch.clientX, y: touch.clientY };
  }

  function startDrag(event) {
    const point = getCoordinates(event);
    dragging = true;
    moved = false;
    startX = point.x;
    startY = point.y;
    startPosition = { ...position };
    if (event.pointerId !== undefined && clock.setPointerCapture) {
      clock.setPointerCapture(event.pointerId);
    }
  }

  function moveDrag(event) {
    if (!dragging) return;
    const point = getCoordinates(event);
    const deltaX = point.x - startX;
    const deltaY = point.y - startY;
    if (Math.abs(deltaX) > 2 || Math.abs(deltaY) > 2) moved = true;
    if (!moved) return;
    if (event.touches && event.preventDefault) event.preventDefault();
    position.x = startPosition.x + deltaX / window.innerWidth * 100;
    position.y = startPosition.y + deltaY / window.innerHeight * 100;
    applyPosition();
  }

  function endDrag() {
    if (!dragging) return;
    dragging = false;
    setStoredValue(storageKey, JSON.stringify(position));
  }

  if ('PointerEvent' in window) {
    clock.addEventListener('pointerdown', startDrag);
    clock.addEventListener('pointermove', moveDrag);
    clock.addEventListener('pointerup', endDrag);
    clock.addEventListener('pointercancel', endDrag);
  } else {
    clock.addEventListener('mousedown', startDrag);
    document.addEventListener('mousemove', moveDrag);
    document.addEventListener('mouseup', endDrag);
    clock.addEventListener('touchstart', startDrag, { passive: true });
    document.addEventListener('touchmove', moveDrag, { passive: false });
    document.addEventListener('touchend', endDrag);
    document.addEventListener('touchcancel', endDrag);
  }

  clock.addEventListener('click', (event) => {
    if (moved) event.preventDefault();
  });
}
