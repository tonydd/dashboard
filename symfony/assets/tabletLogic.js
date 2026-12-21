/**
 * Logique pure du contexte tablette (sans DOM) : testable en Node via
 * require, utilisable dans le navigateur via `globalThis.TabletLogic`
 * (chargé comme module ES). Conventions du plan §4.2.
 */
(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) {
    module.exports = api;
  }
  root.TabletLogic = api;
})(typeof self !== 'undefined' ? self : globalThis, function () {
  'use strict';

  const HOUR_MS = 60 * 60 * 1000;
  const DAY_MS = 24 * HOUR_MS;

  /** Premier weather[id] numérique de `current`, ou NaN si absent/invalide. */
  function weatherId(current) {
    const list = current && current.weather;
    if (!Array.isArray(list) || list.length === 0) return NaN;
    const id = Number(list[0] && list[0].id);
    return Number.isFinite(id) ? id : NaN;
  }

  /**
   * Catégorie OpenWeather à partir de l'id numérique de
   * `current.weather[0].id` (groupes officiels OpenWeather).
   * Renvoie 'unknown' pour toute donnée manquante ou hors plages.
   */
  function weatherCategory(current) {
    const id = weatherId(current);
    if (!Number.isFinite(id)) return 'unknown';
    if (id >= 200 && id <= 299) return 'storm';
    if (id >= 300 && id <= 599) return 'rain'; // bruine et pluie partageant le même traitement
    if (id >= 600 && id <= 699) return 'snow';
    if (id >= 700 && id <= 799) return 'fog'; // groupe « Atmosphere » OpenWeather
    if (id === 800) return 'clear';
    if (id >= 801 && id <= 804) return 'clouds';
    return 'unknown';
  }

  /**
   * Période du jour ('dawn' | 'day' | 'dusk' | 'night') à partir de
   * `nowMs` (millisecondes epoch) et de `current` (réponse OpenWeather,
   * sunrise/sunset en SECONDES upstream, converties en ms ici).
   * Repli : icône weather[0].icon terminant par 'd' -> 'day', 'n' ->
   * 'night', sinon 'night'. Toute donnée invalide renvoie ce repli sans
   * jamais lever d'exception.
   */
  function dayPeriod(nowMs, current) {
    let fallback = 'night';
    const list = current && current.weather;
    if (Array.isArray(list) && list.length > 0) {
      const icon = String((list[0] && list[0].icon) || '');
      if (icon.endsWith('d')) fallback = 'day';
      else if (icon.endsWith('n')) fallback = 'night';
    }

    const now = Number(nowMs);
    const sunriseMs = Number(current && current.sunrise) * 1000;
    const sunsetMs = Number(current && current.sunset) * 1000;

    if (
      !Number.isFinite(now) ||
      !Number.isFinite(sunriseMs) ||
      !Number.isFinite(sunsetMs) ||
      sunriseMs <= 0 ||
      sunsetMs <= sunriseMs
    ) {
      return fallback;
    }

    if (now < sunriseMs || now >= sunsetMs) return 'night';
    if (now < sunriseMs + HOUR_MS) return 'dawn'; // première heure après le lever
    if (now >= sunsetMs - HOUR_MS) return 'dusk'; // dernière heure avant le coucher
    return 'day';
  }

  /** Seuil de vent en m/s (unités OpenWeather « metric ») au-delà duquel des
   * traînées de vent sont animées sur le fond tablette. Si les unités prod
   * passent en « imperial » (mph), convertir le seuil (~22 mph). */
  const WIND_SPEED_THRESHOLD = 10;

  /**
   * Jetons d'effets animés pour le fond tablette, à partir du bloc `current`
   * OpenWeather et de la période du jour ('dawn' | 'day' | 'dusk' | 'night').
   * Renvoie un tableau de jetons parmi 'storm', 'drizzle', 'rain',
   * 'rain-heavy', 'snow', 'fog', 'sun' et 'wind' (composable avec les autres).
   * L'intensité pluie/neige suit les ids OpenWeather ; le soleil n'apparaît
   * que ciel dégagé en aube/jour. Ne lève jamais d'exception.
   */
  function weatherEffects(current, daypart) {
    const effects = [];
    const id = weatherId(current);
    if (Number.isFinite(id)) {
      if (id >= 200 && id <= 299) effects.push('storm');
      else if (id >= 300 && id <= 399) effects.push('drizzle');
      else if (id >= 500 && id <= 531) {
        effects.push(id === 502 || id === 503 || id === 504 || id === 522 ? 'rain-heavy' : 'rain');
      } else if (id >= 600 && id <= 699) effects.push('snow');
      else if (id >= 700 && id <= 799) effects.push('fog');
      else if (id === 800 && (daypart === 'dawn' || daypart === 'day')) effects.push('sun');
    }
    const wind = Number(current && current.wind && current.wind.speed);
    if (Number.isFinite(wind) && wind >= WIND_SPEED_THRESHOLD) effects.push('wind');
    return effects;
  }

  /** Mode de présentation : 'dawn'/'day' -> 'active', sinon 'evening'. */
  function modeForDaypart(period) {
    return period === 'dawn' || period === 'day' ? 'active' : 'evening';
  }

  /** Choisit une couleur de texte lisible pour une luminance moyenne 0–255. */
  function contrastTextColor(luminance) {
    const value = Number(luminance);
    if (!Number.isFinite(value)) return '#fff';
    return value >= 160 ? '#111' : '#fff';
  }

  /**
   * Valide strictement une date calendaire 'YYYY-MM-DD' et renvoie
   * [année, indexMois, jour] ou null si invalide.
   */
  function parseDateOnly(iso) {
    if (typeof iso !== 'string') return null;
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
    if (!m) return null;
    const year = Number(m[1]);
    const month = Number(m[2]);
    const day = Number(m[3]);
    if (month < 1 || month > 12 || day < 1 || day > 31) return null;
    // Rejette les dates impossibles (ex. 2026-02-31) via une vérification aller-retour.
    const utc = new Date(Date.UTC(year, month - 1, day));
    if (
      utc.getUTCFullYear() !== year ||
      utc.getUTCMonth() !== month - 1 ||
      utc.getUTCDate() !== day
    ) {
      return null;
    }
    return [year, month - 1, day];
  }

  /**
   * Différence en jours calendaires entiers (collection - aujourd'hui),
   * calculée en UTC pour être insensible aux changements d'heure (DST).
   * Renvoie NaN si l'une des dates est absente ou invalide.
   */
  function calendarDaysBetween(collectionDateIso, todayDateIso) {
    const a = parseDateOnly(collectionDateIso);
    const b = parseDateOnly(todayDateIso);
    if (!a || !b) return NaN;
    const aUtc = Date.UTC(a[0], a[1], a[2]);
    const bUtc = Date.UTC(b[0], b[1], b[2]);
    return Math.round((aUtc - bUtc) / DAY_MS);
  }

  /** Valeur principale du widget chauffe-eau, avec une décimale française. */
  function thermorValue(waterTemperature) {
    if (waterTemperature === null || waterTemperature === undefined || waterTemperature === '') return '—';
    const number = Number(waterTemperature);
    if (!Number.isFinite(number)) return '—';
    return `${new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(number)} °C`;
  }

  /** État texte et niveau du widget chauffe-eau, sans dépendre du DOM. */
  function thermorStatus(data) {
    const source = data && typeof data === 'object' ? data : {};
    const rawLevel = source.heatPercent;
    const numericLevel = Number(rawLevel);
    const levelPercent = rawLevel !== null && rawLevel !== undefined && rawLevel !== ''
      && typeof rawLevel !== 'boolean' && Number.isFinite(numericLevel)
      ? Math.max(0, Math.min(100, Math.round(numericLevel)))
      : null;
    const status = source.heatingState
      ? 'en chauffe'
      : source.absenceMode
        ? `Inactif${source.nextHeatingSlot ? ` · prochaine chauffe ${source.nextHeatingSlot}` : ''}`
        : source.nextHeatingSlot
          ? `chauffe à ${source.nextHeatingSlot}`
          : '—';

    return { value: thermorValue(source.waterTemperature), status, levelPercent };
  }

  return {
    weatherCategory,
    weatherEffects,
    dayPeriod,
    modeForDaypart,
    contrastTextColor,
    calendarDaysBetween,
    thermorStatus,
  };
});
