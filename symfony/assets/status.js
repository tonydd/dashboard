const STATUS_POLL_INTERVAL_MS = 2000;
const HISTORY_POLL_INTERVAL_MS = 60000;

const FEED_LABELS = {
  solar: 'Solaire',
  fuel: 'Carburant',
  thermor: 'Chauffe-eau',
  waterQuality: 'Qualité de l\u2019eau',
};

const FEED_CYCLES = {
  solar: 'cycle 1 min',
  fuel: 'cycle 1 h',
  thermor: 'cycle 1 min',
  waterQuality: 'cycle 12 h',
};

const card = (name) => document.querySelector(`[data-status-card="${name}"]`);

function setCard(name, state, value, detail) {
  const element = card(name);
  if (!element) return;
  element.dataset.statusState = state;
  element.querySelector('[data-status-value]').textContent = value;
  element.querySelector('[data-status-detail]').textContent = detail ?? '';
}

function formatAge(ageSeconds) {
  if (ageSeconds === null) return null;
  if (ageSeconds < 90) return `${ageSeconds} s`;
  const minutes = Math.round(ageSeconds / 60);
  if (minutes < 120) return `${minutes} min`;
  return `${Math.round(minutes / 60)} h`;
}

function formatBytes(bytes) {
  const units = ['o', 'Kio', 'Mio', 'Gio', 'Tio'];
  let value = bytes;
  let unit = 0;
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024;
    unit += 1;
  }

  return `${value >= 10 ? Math.round(value) : value.toFixed(1)} ${units[unit]}`;
}

function formatUptime(seconds) {
  const days = Math.floor(seconds / 86400);
  const hours = Math.floor((seconds % 86400) / 3600);
  const minutes = Math.floor((seconds % 3600) / 60);

  return days > 0 ? `${days} j ${hours} h` : `${hours} h ${minutes} min`;
}

function renderServer(server) {
  if (!server) return;

  const load = server.loadAvg?.[0];
  const cores = server.cores ?? 0;
  if (load !== undefined && cores > 0) {
    const ratio = load / cores;
    setCard(
      'cpu',
      ratio > 1 ? 'stale' : 'ok',
      `${load.toFixed(2)} / ${cores} cœurs`,
      `charge 5 min : ${(server.loadAvg[1] ?? 0).toFixed(2)}, 15 min : ${(server.loadAvg[2] ?? 0).toFixed(2)}`,
    );
  }

  if (server.memory) {
    const { totalBytes, availableBytes, usedPercent } = server.memory;
    setCard(
      'memory',
      usedPercent > 90 ? 'stale' : 'ok',
      `${usedPercent} % utilisé`,
      `${formatBytes(totalBytes - availableBytes)} sur ${formatBytes(totalBytes)}`,
    );
  }

  if (server.swap) {
    setCard(
      'swap',
      server.swap.usedPercent > 50 ? 'stale' : 'ok',
      `${server.swap.usedPercent} % utilisé`,
      `${formatBytes(server.swap.totalBytes - server.swap.freeBytes)} sur ${formatBytes(server.swap.totalBytes)}`,
    );
  } else {
    setCard('swap', 'ok', 'Aucun', 'swap désactivé');
  }

  if (server.disk) {
    setCard(
      'disk',
      server.disk.usedPercent > 90 ? 'stale' : 'ok',
      `${server.disk.usedPercent} % utilisé`,
      `${formatBytes(server.disk.freeBytes)} libres sur ${formatBytes(server.disk.totalBytes)}`,
    );
    const media = card('disk')?.querySelector('[data-status-media]');
    if (media) {
      const cameraMedia = server.cameraMedia;
      media.textContent = cameraMedia
        ? `Médias caméra : ${formatBytes(cameraMedia.usedBytes)} / ${formatBytes(cameraMedia.budgetBytes)}`
        : '';
    }
  }

  if (server.uptimeSeconds !== null && server.uptimeSeconds !== undefined) {
    setCard('uptime', 'ok', formatUptime(server.uptimeSeconds), server.hostname ?? '');
  }

  if (server.cpuTempCelsius !== null && server.cpuTempCelsius !== undefined) {
    const temp = Number(server.cpuTempCelsius);
    setCard(
      'cpuTemp',
      temp >= 75 ? 'stale' : 'ok',
      `${temp.toFixed(1)} °C`,
      temp >= 75 ? 'température élevée' : 'sonde thermique CPU',
    );
  } else {
    setCard('cpuTemp', 'ok', 'N/D', 'sonde thermique absente');
  }
}

function renderDocker(docker) {
  const containerList = document.querySelector('[data-docker-container-list]');
  const totalSwapEl = document.querySelector('[data-docker-swap-total]');
  if (!containerList) return;

  if (!docker || docker.available !== true) {
    if (totalSwapEl) totalSwapEl.textContent = '';
    containerList.textContent = docker?.reason ?? 'Statistiques Docker indisponibles.';
    return;
  }

  if (totalSwapEl) {
    totalSwapEl.textContent = docker.totalSwapBytes !== null && docker.totalSwapBytes !== undefined
      ? `Swap Docker total : ${formatBytes(docker.totalSwapBytes)}`
      : 'Swap Docker : N/D';
  }

  const containers = Array.isArray(docker.containers) ? docker.containers : [];
  if (containers.length === 0) {
    containerList.textContent = 'Aucun conteneur détecté.';
    return;
  }

  const table = document.createElement('table');
  table.className = 'docker-stats-table';
  const thead = document.createElement('thead');
  thead.innerHTML = '<tr><th>Conteneur</th><th>État</th><th>CPU</th><th>RAM</th><th>Swap</th></tr>';
  table.appendChild(thead);

  const tbody = document.createElement('tbody');
  for (const item of containers) {
    const tr = document.createElement('tr');
    const isRunning = item.state === 'running';

    const tdName = document.createElement('td');
    const nameStrong = document.createElement('strong');
    nameStrong.textContent = item.name;
    tdName.appendChild(nameStrong);

    const tdState = document.createElement('td');
    const stateBadge = document.createElement('span');
    stateBadge.className = `docker-state ${isRunning ? 'is-running' : 'is-stopped'}`;
    stateBadge.textContent = item.state;
    tdState.appendChild(stateBadge);

    const tdCpu = document.createElement('td');
    tdCpu.textContent = item.cpuPercent !== null && item.cpuPercent !== undefined
      ? `${item.cpuPercent.toFixed(1)} %`
      : '—';

    const tdMem = document.createElement('td');
    if (item.memoryUsedBytes !== null && item.memoryUsedBytes !== undefined) {
      const pct = item.memoryPercent !== null && item.memoryPercent !== undefined
        ? ` (${item.memoryPercent.toFixed(1)} %)`
        : '';
      tdMem.textContent = item.memoryLimitBytes
        ? `${formatBytes(item.memoryUsedBytes)} / ${formatBytes(item.memoryLimitBytes)}${pct}`
        : formatBytes(item.memoryUsedBytes);
    } else {
      tdMem.textContent = '—';
    }

    const tdSwap = document.createElement('td');
    tdSwap.textContent = item.swapBytes !== null && item.swapBytes !== undefined
      ? formatBytes(item.swapBytes)
      : '—';

    tr.append(tdName, tdState, tdCpu, tdMem, tdSwap);
    tbody.appendChild(tr);
  }
  table.appendChild(tbody);
  containerList.replaceChildren(table);
}

function renderStatus(status) {
  const refreshed = document.querySelector('[data-status-refreshed]');
  if (refreshed) {
    refreshed.textContent = `Actualisé à ${new Date().toLocaleTimeString('fr-FR')}`;
  }

  renderServer(status.server);
  renderDocker(status.docker);

  // Messenger: the heartbeat middleware writes on every consumed message
  // (the scheduler emits at least one message per minute).
  const messenger = status.messenger ?? {};
  setCard(
    'messenger',
    messenger.alive === true ? 'ok' : 'stale',
    messenger.alive === true ? 'Vivant' : 'Silencieux',
    messenger.ageSeconds !== null
      ? `dernier message il y a ${formatAge(messenger.ageSeconds)}`
      : 'aucun message enregistré',
  );

  setCard(
    'cameraWs',
    status.cameraWs?.reachable === true ? 'ok' : 'stale',
    status.cameraWs?.reachable === true ? 'Joignable' : 'Injoignable',
    status.cameraWs?.target ?? '',
  );

  setCard(
    'weather',
    status.config?.weather === true ? 'ok' : 'stale',
    status.config?.weather === true ? 'Configurée' : 'Non configurée',
    status.config?.weather === true ? 'clé API et coordonnées présentes' : 'renseigner OPENWEATHERMAP_*',
  );

  for (const [feed, feedStatus] of Object.entries(status.feeds ?? {})) {
    const age = formatAge(feedStatus.ageSeconds);
    const stale = feedStatus.ageSeconds === null || feedStatus.ageSeconds > feedStatus.staleAfterSeconds;
    setCard(
      `feed-${feed}`,
      stale ? 'stale' : 'ok',
      feedStatus.ageSeconds === null ? 'Jamais' : (stale ? `Périmé (${age})` : `Il y a ${age}`),
      FEED_CYCLES[feed] ?? '',
    );
    const label = card(`feed-${feed}`)?.querySelector('[data-feed-label]');
    if (label) label.textContent = FEED_LABELS[feed] ?? feed;
  }
}

async function pollStatus() {
  try {
    const response = await fetch('/api/status', { credentials: 'same-origin', cache: 'no-store' });
    if (!response.ok) {
      setCard('messenger', 'stale', `Erreur ${response.status}`, '');
      return;
    }
    renderStatus(await response.json());
  } catch (error) {
    console.warn('Status polling failed', error);
  }
}

if (document.querySelector('[data-status-cards]')) {
  pollStatus();
  setInterval(pollStatus, STATUS_POLL_INTERVAL_MS);
}

let historyDays = 7;

function renderHistoryChart(data) {
  const summaryEl = document.querySelector('[data-history-summary]');
  const chartEl = document.querySelector('[data-history-chart]');
  if (!chartEl) return;

  const summary = data.summary ?? {};
  if (summaryEl) {
    const fmt = (val) => (val !== null && val !== undefined ? `${Number(val).toFixed(1)} °C` : '—');
    summaryEl.innerHTML = '';
    for (const [label, value] of [
      ['Actuelle', fmt(summary.currentTemp)],
      ['Min', fmt(summary.minTemp)],
      ['Moyenne', fmt(summary.avgTemp)],
      ['Max', fmt(summary.maxTemp)],
    ]) {
      const pill = document.createElement('span');
      pill.className = 'history-stat-pill';
      const l = document.createElement('span');
      l.textContent = `${label} : `;
      const v = document.createElement('strong');
      v.textContent = value;
      pill.append(l, v);
      summaryEl.appendChild(pill);
    }
  }

  const points = (data.points ?? []).filter((p) => p.cpuTempCelsius !== null && p.cpuTempCelsius !== undefined);
  if (points.length === 0) {
    chartEl.textContent = 'Aucune mesure enregistrée pour le moment (collecte automatique toutes les 5 min).';
    return;
  }

  const width = 820;
  const height = 180;
  const padLeft = 42;
  const padRight = 12;
  const padTop = 12;
  const padBottom = 26;
  const plotW = width - padLeft - padRight;
  const plotH = height - padTop - padBottom;

  const temps = points.map((p) => Number(p.cpuTempCelsius));
  let minT = Math.floor(Math.min(...temps) - 1);
  let maxT = Math.ceil(Math.max(...temps) + 1);
  if (maxT - minT < 4) {
    minT -= 2;
    maxT += 2;
  }

  const xAt = (idx) => (points.length === 1 ? padLeft + plotW / 2 : padLeft + (idx / (points.length - 1)) * plotW);
  const yAt = (t) => padTop + (1 - (t - minT) / (maxT - minT)) * plotH;

  const coords = points.map((p, i) => [xAt(i), yAt(Number(p.cpuTempCelsius))]);
  const linePath = coords.map(([x, y], i) => `${i === 0 ? 'M' : 'L'}${x.toFixed(1)},${y.toFixed(1)}`).join(' ');
  const areaPath = `${linePath} L${coords[coords.length - 1][0].toFixed(1)},${(padTop + plotH).toFixed(1)} L${coords[0][0].toFixed(1)},${(padTop + plotH).toFixed(1)} Z`;

  const formatDate = (iso) => new Date(iso).toLocaleString('fr-FR', {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  });

  const midT = ((minT + maxT) / 2).toFixed(0);
  const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
  svg.setAttribute('class', 'history-svg');
  svg.innerHTML = `
    <line x1="${padLeft}" y1="${padTop}" x2="${width - padRight}" y2="${padTop}" class="history-grid" />
    <line x1="${padLeft}" y1="${padTop + plotH / 2}" x2="${width - padRight}" y2="${padTop + plotH / 2}" class="history-grid" />
    <line x1="${padLeft}" y1="${padTop + plotH}" x2="${width - padRight}" y2="${padTop + plotH}" class="history-grid" />
    <text x="4" y="${padTop + 10}" class="history-axis">${maxT}°</text>
    <text x="4" y="${padTop + plotH / 2 + 4}" class="history-axis">${midT}°</text>
    <text x="4" y="${padTop + plotH}" class="history-axis">${minT}°</text>
    <path d="${areaPath}" class="history-area" />
    <path d="${linePath}" class="history-line" />
    <text x="${padLeft}" y="${height - 6}" class="history-axis">${formatDate(points[0].recordedAt)}</text>
    <text x="${width - padRight}" y="${height - 6}" text-anchor="end" class="history-axis">${formatDate(points[points.length - 1].recordedAt)}</text>
  `;
  chartEl.replaceChildren(svg);
}

async function pollHistory() {
  if (!document.querySelector('[data-status-history]')) return;
  try {
    const response = await fetch(`/api/status/history?days=${historyDays}`, {
      credentials: 'same-origin',
      cache: 'no-store',
    });
    if (!response.ok) return;
    renderHistoryChart(await response.json());
  } catch (error) {
    console.warn('Status history polling failed', error);
  }
}

const historyTabs = document.querySelector('[data-history-tabs]');
if (historyTabs) {
  historyTabs.addEventListener('click', (event) => {
    const btn = event.target.closest('button[data-history-days]');
    if (!btn) return;
    historyDays = Number(btn.dataset.historyDays) || 7;
    historyTabs.querySelectorAll('button').forEach((b) => b.classList.toggle('is-active', b === btn));
    pollHistory();
  });
  pollHistory();
  setInterval(pollHistory, HISTORY_POLL_INTERVAL_MS);
}
