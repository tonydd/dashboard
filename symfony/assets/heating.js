import './styles/heating.css';

const SVG_NS = 'http://www.w3.org/2000/svg';

const HVAC_MODE_LABELS = {
  heat: 'Chauffage',
  auto: 'Auto',
  off: 'Arrêt',
  cool: 'Froid',
  dry: 'Déshum.',
  fan_only: 'Ventilation',
  idle: 'Inactif',
};

function formatTemp(value) {
  return value === null || value === undefined ? '—' : `${Number(value).toFixed(1)} °C`;
}

function formatUpdatedAt(iso) {
  if (!iso) return '';
  const seconds = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 1000));
  if (seconds < 90) return `mis à jour il y a ${seconds} s`;
  return `mis à jour il y a ${Math.round(seconds / 60)} min`;
}

function hvacModeLabel(mode) {
  if (!mode) return null;
  return HVAC_MODE_LABELS[mode] ?? mode;
}

/* ---------------------------------------------------------------- *
 * Live room cards (SSE feed, same source as the tablet widget)
 * ---------------------------------------------------------------- */

function renderRooms(data) {
  const container = document.querySelector('[data-heating-rooms]');
  if (!container) return;

  container.replaceChildren();
  for (const room of data.rooms ?? []) {
    const card = document.createElement('article');
    card.className = `heating-room${room.heating ? ' is-heating' : ''}`;

    const title = document.createElement('h3');
    title.textContent = room.name ?? room.entityId;

    const temp = document.createElement('div');
    temp.className = 'heating-room-temp';
    temp.textContent = formatTemp(room.temperature);

    const meta = document.createElement('div');
    meta.className = 'heating-room-meta';
    const action = document.createElement('span');
    action.className = `heating-badge${room.heating ? ' is-heating' : ''}`;
    action.textContent = room.heating ? 'Chauffe' : (hvacModeLabel(room.hvacAction) ?? 'Inactif');
    meta.append(action);
    if (room.setpoint !== null && room.setpoint !== undefined) {
      const setpoint = document.createElement('span');
      setpoint.textContent = `consigne ${formatTemp(room.setpoint)}`;
      meta.append(setpoint);
    }
    const mode = hvacModeLabel(room.hvacMode);
    if (mode) {
      const modeBadge = document.createElement('span');
      modeBadge.textContent = mode;
      meta.append(modeBadge);
    }
    if (room.energyKwh !== null && room.energyKwh !== undefined) {
      const energy = document.createElement('span');
      energy.textContent = `${Number(room.energyKwh).toFixed(1)} kWh`;
      meta.append(energy);
    }

    card.append(title, temp, meta);
    container.append(card);
  }

  const updated = document.querySelector('[data-heating-updated]');
  if (updated) updated.textContent = formatUpdatedAt(data.updatedAt);

  renderActuators(data);
}

function renderActuators(data) {
  const container = document.querySelector('[data-heating-actuators]');
  if (!container) return;

  const actuators = Array.isArray(data.actuators) ? data.actuators : [];
  container.replaceChildren();
  if (actuators.length === 0) {
    const empty = document.createElement('span');
    empty.className = 'heating-empty';
    empty.textContent = 'Aucun compteur d’énergie d’actionneur reçu pour le moment.';
    container.append(empty);
    return;
  }

  // Wiser hardware counters: cumulative kWh delivered by each actuator since
  // commissioning; the total is the sum of all actuators.
  let total = 0;
  for (const actuator of actuators) {
    const energy = Number(actuator.energyKwh);
    if (Number.isFinite(energy)) total += energy;

    const row = document.createElement('div');
    row.className = 'heating-actuator-row';

    const name = document.createElement('span');
    name.textContent = actuator.index > 1 ? `${actuator.room} · ${actuator.index}` : actuator.room;

    const value = document.createElement('strong');
    value.textContent = Number.isFinite(energy) ? `${energy.toFixed(1)} kWh` : '—';

    row.append(name, value);
    container.append(row);
  }

  const totalRow = document.createElement('div');
  totalRow.className = 'heating-actuator-row is-total';
  const label = document.createElement('span');
  label.textContent = 'Total cumulé';
  const value = document.createElement('strong');
  value.textContent = `${total.toFixed(1)} kWh`;
  totalRow.append(label, value);
  container.append(totalRow);
}

async function pollCurrentHeating() {
  try {
    const response = await fetch('/api/heating', { credentials: 'same-origin', cache: 'no-store' });
    if (response.ok) renderRooms(await response.json());
  } catch (error) {
    console.warn('Heating poll failed', error);
  }
}

function startHeatingStream() {
  // Only the /heating page has the live room grid; the tablet widget also
  // carries a [data-heating-rooms] container but is rendered by dashboard.js.
  if (!document.querySelector('main.heating-page [data-heating-rooms]')) return;
  pollCurrentHeating();
  const source = new EventSource('/api/heating/stream');
  source.addEventListener('heating', (event) => {
    try {
      renderRooms(JSON.parse(event.data));
    } catch (error) {
      console.warn('Heating stream payload', error);
    }
  });
}

/* ---------------------------------------------------------------- *
 * History charts
 * ---------------------------------------------------------------- */

let historyDays = 7;
let selectedRoomId = null;
let historyData = null;

function selectedRoom() {
  const rooms = historyData?.rooms ?? [];
  return rooms.find((room) => room.entityId === selectedRoomId) ?? rooms[0] ?? null;
}

function renderRoomTabs() {
  const tabs = document.querySelector('[data-heating-room-tabs]');
  if (!tabs) return;
  tabs.replaceChildren();
  for (const room of historyData?.rooms ?? []) {
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = room.name;
    button.classList.toggle('is-active', room.entityId === selectedRoom()?.entityId);
    button.addEventListener('click', () => {
      selectedRoomId = room.entityId;
      renderRoomTabs();
      renderHistory();
    });
    tabs.append(button);
  }
}

function renderSummary(room) {
  const summaryEl = document.querySelector('[data-heating-summary]');
  if (!summaryEl) return;
  summaryEl.replaceChildren();

  if (!room) {
    const empty = document.createElement('span');
    empty.className = 'heating-empty';
    empty.textContent = 'Aucune donnée enregistrée pour le moment (échantillonnage automatique à chaque changement de pièce, au minimum toutes les 15 min).';
    summaryEl.append(empty);
    return;
  }

  const summary = room.summary;
  for (const [label, value] of [
    ['Actuelle', formatTemp(summary.currentTemp)],
    ['Consigne', formatTemp(summary.currentSetpoint)],
    ['Min', formatTemp(summary.minTemp)],
    ['Moyenne', formatTemp(summary.avgTemp)],
    ['Max', formatTemp(summary.maxTemp)],
    ['En chauffe', summary.heatingPercent === null ? '—' : `${summary.heatingPercent} %`],
    ['Énergie totale', summary.energyKwh === null || summary.energyKwh === undefined ? '—' : `${Number(summary.energyKwh).toFixed(1)} kWh`],
    ['Énergie période', summary.consumedKwh === null || summary.consumedKwh === undefined ? '—' : `${Number(summary.consumedKwh).toFixed(1)} kWh`],
  ]) {
    const pill = document.createElement('span');
    pill.className = 'history-stat-pill';
    const labelEl = document.createElement('span');
    labelEl.textContent = `${label} : `;
    const valueEl = document.createElement('strong');
    valueEl.textContent = value;
    pill.append(labelEl, valueEl);
    summaryEl.append(pill);
  }
}

function heatingBands(points, xAt, padTop, plotH) {
  const bands = [];
  let start = null;
  for (let i = 0; i < points.length; i += 1) {
    if (points[i].heating && start === null) {
      start = points[i];
    } else if (!points[i].heating && start !== null) {
      bands.push([start, points[i]]);
      start = null;
    }
  }
  if (start !== null) bands.push([start, points[points.length - 1]]);
  return bands
    .map(([from, to]) => {
      const x1 = xAt(new Date(from.ts).getTime());
      const x2 = Math.max(x1 + 1, xAt(new Date(to.ts).getTime()));
      return `<rect class="heating-band" x="${x1.toFixed(1)}" y="${padTop}" width="${(x2 - x1).toFixed(1)}" height="${plotH}" />`;
    })
    .join(' ');
}

function linePath(points, valueAt, xAt, yAt) {
  let path = '';
  let started = false;
  for (const point of points) {
    const value = valueAt(point);
    if (value === null || value === undefined) {
      started = false;
      continue;
    }
    const command = started ? 'L' : 'M';
    started = true;
    path += `${command}${xAt(new Date(point.ts).getTime()).toFixed(1)},${yAt(Number(value)).toFixed(1)} `;
  }
  return path.trim();
}

function renderHistoryChart(room) {
  const chartEl = document.querySelector('[data-heating-chart]');
  if (!chartEl) return;

  const points = room?.points ?? [];
  const usable = points.filter((p) => p.temperature !== null || p.setpoint !== null);
  if (usable.length === 0) {
    chartEl.replaceChildren();
    return;
  }

  const width = 860;
  const height = 220;
  const padLeft = 42;
  const padRight = 12;
  const padTop = 12;
  const padBottom = 26;
  const plotW = width - padLeft - padRight;
  const plotH = height - padTop - padBottom;

  const values = usable.flatMap((p) => [p.temperature, p.setpoint]).filter((v) => v !== null);
  let minT = Math.floor(Math.min(...values) - 0.5);
  let maxT = Math.ceil(Math.max(...values) + 0.5);
  if (maxT - minT < 4) {
    minT -= 2;
    maxT += 2;
  }

  const t0 = new Date(usable[0].ts).getTime();
  const t1 = new Date(usable[usable.length - 1].ts).getTime();
  const xAt = (t) => (t1 === t0 ? padLeft + plotW / 2 : padLeft + ((t - t0) / (t1 - t0)) * plotW);
  const yAt = (t) => padTop + (1 - (t - minT) / (maxT - minT)) * plotH;

  const tempCoords = usable
    .filter((p) => p.temperature !== null)
    .map((p) => [xAt(new Date(p.ts).getTime()), yAt(Number(p.temperature))]);
  let areaPath = '';
  if (tempCoords.length > 1) {
    const line = tempCoords.map(([x, y], i) => `${i === 0 ? 'M' : 'L'}${x.toFixed(1)},${y.toFixed(1)}`).join(' ');
    areaPath = `<path d="${line} L${tempCoords[tempCoords.length - 1][0].toFixed(1)},${(padTop + plotH).toFixed(1)} L${tempCoords[0][0].toFixed(1)},${(padTop + plotH).toFixed(1)} Z" class="heating-temp-area" />`;
  }

  const formatDate = (iso) => new Date(iso).toLocaleString('fr-FR', {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  });

  const tickCount = Math.min(5, usable.length);
  const ticks = [];
  for (let i = 0; i < tickCount; i += 1) {
    const index = Math.round((i / Math.max(1, tickCount - 1)) * (usable.length - 1));
    const x = xAt(new Date(usable[index].ts).getTime());
    ticks.push(
      `<text x="${x.toFixed(1)}" y="${height - 6}" text-anchor="${i === 0 ? 'start' : i === tickCount - 1 ? 'end' : 'middle'}" class="history-axis">${formatDate(usable[index].ts)}</text>`,
    );
  }

  const gridLines = [0, 0.5, 1]
    .map((ratio) => {
      const y = padTop + ratio * plotH;
      const label = Math.round(maxT - ratio * (maxT - minT));
      return `<line x1="${padLeft}" y1="${y}" x2="${width - padRight}" y2="${y}" class="history-grid" />
        <text x="4" y="${y + 4}" class="history-axis">${label}°</text>`;
    })
    .join(' ');

  const svg = document.createElementNS(SVG_NS, 'svg');
  svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
  svg.setAttribute('class', 'history-svg');
  svg.innerHTML = `
    ${gridLines}
    ${heatingBands(usable, xAt, padTop, plotH)}
    ${areaPath}
    <path d="${linePath(usable, (p) => p.setpoint, xAt, yAt)}" class="heating-setpoint-line" />
    <path d="${linePath(usable, (p) => p.temperature, xAt, yAt)}" class="heating-temp-line" />
    ${ticks.join('')}
  `;
  chartEl.replaceChildren(svg);
}

function renderLegend() {
  const chartEl = document.querySelector('[data-heating-chart]');
  if (!chartEl || chartEl.querySelector('.heating-legend')) return;
  const legend = document.createElement('div');
  legend.className = 'heating-legend';
  legend.innerHTML = `
    <span class="heating-legend-temp">Température</span>
    <span class="heating-legend-setpoint">Consigne</span>
    <span class="heating-legend-band">Chauffe</span>
  `;
  chartEl.append(legend);
}

function renderDutyBars() {
  const dutyEl = document.querySelector('[data-heating-duty]');
  if (!dutyEl) return;
  dutyEl.replaceChildren();

  const rooms = (historyData?.rooms ?? []).slice().sort(
    (a, b) => (b.summary.heatingPercent ?? -1) - (a.summary.heatingPercent ?? -1),
  );
  if (rooms.length === 0) {
    const empty = document.createElement('span');
    empty.className = 'heating-empty';
    empty.textContent = 'Aucune donnée enregistrée pour le moment.';
    dutyEl.append(empty);
    return;
  }

  for (const room of rooms) {
    const row = document.createElement('div');
    row.className = 'heating-duty-row';

    const name = document.createElement('span');
    name.textContent = room.name;

    const bar = document.createElement('div');
    bar.className = 'heating-duty-bar';
    const fill = document.createElement('span');
    fill.style.width = `${Math.min(100, Math.max(0, room.summary.heatingPercent ?? 0))}%`;
    bar.append(fill);

    const value = document.createElement('strong');
    const percent = room.summary.heatingPercent === null ? '—' : `${room.summary.heatingPercent} %`;
    const consumed = room.summary.consumedKwh;
    value.textContent = consumed === null || consumed === undefined
      ? percent
      : `${percent} · ${Number(consumed).toFixed(1)} kWh`;

    row.append(name, bar, value);
    dutyEl.append(row);
  }
}

function renderHistory() {
  const room = selectedRoom();
  renderSummary(room);
  renderHistoryChart(room);
  renderLegend();
  renderDutyBars();
}

async function pollHistory() {
  try {
    const response = await fetch(`/api/heating/history?days=${historyDays}`, {
      credentials: 'same-origin',
      cache: 'no-store',
    });
    if (!response.ok) return;
    historyData = await response.json();
    renderRoomTabs();
    renderHistory();
  } catch (error) {
    console.warn('Heating history poll failed', error);
  }
}

function startHistory() {
  const ranges = document.querySelector('[data-heating-ranges]');
  if (!ranges) return;

  for (const button of ranges.querySelectorAll('button[data-days]')) {
    button.addEventListener('click', () => {
      historyDays = Number(button.dataset.days);
      for (const other of ranges.querySelectorAll('button')) {
        other.classList.toggle('is-active', other === button);
      }
      pollHistory();
    });
  }

  pollHistory();
  setInterval(pollHistory, 5 * 60 * 1000);
}

startHeatingStream();
startHistory();
