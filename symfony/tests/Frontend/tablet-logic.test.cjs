const { test } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');

const logic = require(path.join(__dirname, '..', '..', 'assets', 'tabletLogic.js'));

const HOUR_MS = 60 * 60 * 1000;

function currentWith(id, extra = {}) {
  return { weather: [{ id, icon: '01d' }], ...extra };
}

test('weatherCategory couvre toutes les plages OpenWeather et leurs bornes', () => {
  // Orage : 200–299
  assert.equal(logic.weatherCategory(currentWith(200)), 'storm');
  assert.equal(logic.weatherCategory(currentWith(211)), 'storm');
  assert.equal(logic.weatherCategory(currentWith(299)), 'storm');
  // Pluie et bruine : 300–599
  assert.equal(logic.weatherCategory(currentWith(300)), 'rain');
  assert.equal(logic.weatherCategory(currentWith(321)), 'rain');
  assert.equal(logic.weatherCategory(currentWith(500)), 'rain');
  assert.equal(logic.weatherCategory(currentWith(599)), 'rain');
  // Neige : 600–699
  assert.equal(logic.weatherCategory(currentWith(600)), 'snow');
  assert.equal(logic.weatherCategory(currentWith(622)), 'snow');
  assert.equal(logic.weatherCategory(currentWith(699)), 'snow');
  // Brume / atmosphère : 700–799
  assert.equal(logic.weatherCategory(currentWith(700)), 'fog');
  assert.equal(logic.weatherCategory(currentWith(741)), 'fog');
  assert.equal(logic.weatherCategory(currentWith(799)), 'fog');
  // Ciel dégagé : 800
  assert.equal(logic.weatherCategory(currentWith(800)), 'clear');
  // Nuages : 801–804
  assert.equal(logic.weatherCategory(currentWith(801)), 'clouds');
  assert.equal(logic.weatherCategory(currentWith(802)), 'clouds');
  assert.equal(logic.weatherCategory(currentWith(803)), 'clouds');
  assert.equal(logic.weatherCategory(currentWith(804)), 'clouds');
});

test('weatherCategory renvoie unknown hors plages et pour données manquantes ou malformées', () => {
  assert.equal(logic.weatherCategory(currentWith(199)), 'unknown');
  assert.equal(logic.weatherCategory(currentWith(0)), 'unknown');
  assert.equal(logic.weatherCategory(currentWith(805)), 'unknown');
  assert.equal(logic.weatherCategory(currentWith(900)), 'unknown');
  assert.equal(logic.weatherCategory(currentWith(-1)), 'unknown');
  assert.equal(logic.weatherCategory(currentWith(800.5)), 'unknown', 'id non entier hors 800 exact');
  // Données manquantes / malformées
  assert.equal(logic.weatherCategory(null), 'unknown');
  assert.equal(logic.weatherCategory(undefined), 'unknown');
  assert.equal(logic.weatherCategory({}), 'unknown');
  assert.equal(logic.weatherCategory({ weather: [] }), 'unknown');
  assert.equal(logic.weatherCategory({ weather: 'clear' }), 'unknown');
  assert.equal(logic.weatherCategory({ weather: [{}] }), 'unknown');
  assert.equal(logic.weatherCategory({ weather: [{ id: 'abc' }] }), 'unknown');
  assert.equal(logic.weatherCategory({ weather: [{ id: null }] }), 'unknown');
  assert.equal(logic.weatherCategory({ weather: [{ id: NaN }] }), 'unknown');
  assert.equal(logic.weatherCategory({ weather: [{ id: Infinity }] }), 'unknown');
});

test('weatherEffects mappe les ids OpenWeather aux jetons d’effets et leurs bornes', () => {
  // Orage : 200–299
  assert.deepEqual(logic.weatherEffects(currentWith(200), 'day'), ['storm']);
  assert.deepEqual(logic.weatherEffects(currentWith(299), 'night'), ['storm']);
  // Bruine : 300–399
  assert.deepEqual(logic.weatherEffects(currentWith(300), 'day'), ['drizzle']);
  assert.deepEqual(logic.weatherEffects(currentWith(321), 'day'), ['drizzle']);
  assert.deepEqual(logic.weatherEffects(currentWith(399), 'day'), ['drizzle']);
  // Pluie modérée
  for (const id of [500, 501, 510, 511, 520, 521, 530, 531]) {
    assert.deepEqual(logic.weatherEffects(currentWith(id), 'day'), ['rain'], `id ${id}`);
  }
  // Grosse pluie
  for (const id of [502, 503, 504, 522]) {
    assert.deepEqual(logic.weatherEffects(currentWith(id), 'day'), ['rain-heavy'], `id ${id}`);
  }
  // Neige : 600–699
  assert.deepEqual(logic.weatherEffects(currentWith(600), 'day'), ['snow']);
  assert.deepEqual(logic.weatherEffects(currentWith(622), 'day'), ['snow']);
  assert.deepEqual(logic.weatherEffects(currentWith(699), 'day'), ['snow']);
  // Brume / atmosphère : 700–799
  assert.deepEqual(logic.weatherEffects(currentWith(700), 'day'), ['fog']);
  assert.deepEqual(logic.weatherEffects(currentWith(799), 'day'), ['fog']);
});

test('weatherEffects n’affiche le soleil que ciel dégagé en aube ou en journée', () => {
  assert.deepEqual(logic.weatherEffects(currentWith(800), 'dawn'), ['sun']);
  assert.deepEqual(logic.weatherEffects(currentWith(800), 'day'), ['sun']);
  assert.deepEqual(logic.weatherEffects(currentWith(800), 'dusk'), []);
  assert.deepEqual(logic.weatherEffects(currentWith(800), 'night'), []);
  // Nuages et ids hors plages : aucun effet
  for (const id of [801, 802, 803, 804, 199, 900]) {
    assert.deepEqual(logic.weatherEffects(currentWith(id), 'day'), [], `id ${id}`);
  }
});

test('weatherEffects renvoie [] pour données manquantes ou malformées sans lever d’exception', () => {
  assert.deepEqual(logic.weatherEffects(null, 'day'), []);
  assert.deepEqual(logic.weatherEffects(undefined, 'day'), []);
  assert.deepEqual(logic.weatherEffects({}, 'day'), []);
  assert.deepEqual(logic.weatherEffects({ weather: [] }, 'day'), []);
  assert.deepEqual(logic.weatherEffects({ weather: [{ id: 'abc' }] }, 'day'), []);
  assert.doesNotThrow(() => logic.weatherEffects(undefined, undefined));
});

test('weatherEffects ajoute le jeton vent au-delà du seuil et se compose avec les autres', () => {
  const windy = (speed) => currentWith(500, { wind: { speed } });
  assert.deepEqual(logic.weatherEffects(windy(9.9), 'day'), ['rain'], 'sous le seuil');
  assert.deepEqual(logic.weatherEffects(windy(10), 'day'), ['rain', 'wind'], 'au seuil exact');
  assert.deepEqual(logic.weatherEffects(windy(25), 'day'), ['rain', 'wind']);
  assert.deepEqual(logic.weatherEffects(currentWith(800, { wind: { speed: 12 } }), 'day'), ['sun', 'wind']);
  assert.deepEqual(logic.weatherEffects(currentWith(800, { wind: { speed: 12 } }), 'night'), ['wind']);
  // Vent absent ou non numérique : pas de jeton, pas d’exception
  assert.deepEqual(logic.weatherEffects(currentWith(500), 'day'), ['rain']);
  assert.deepEqual(logic.weatherEffects(currentWith(500, { wind: {} }), 'day'), ['rain']);
  assert.deepEqual(logic.weatherEffects(currentWith(500, { wind: { speed: 'abc' } }), 'day'), ['rain']);
  assert.deepEqual(logic.weatherEffects(null, 'day'), []);
});

test('weatherCategory accepte un id numérique sous forme de chaîne', () => {
  assert.equal(logic.weatherCategory({ weather: [{ id: '800' }] }), 'clear');
  assert.equal(logic.weatherCategory({ weather: [{ id: '521' }] }), 'rain');
});

test('dayPeriod convertit sunrise/sunset de secondes upstream en millisecondes', () => {
  // sunrise = 1 700 000 000 s, sunset 12 h plus tard (en secondes epoch)
  const sunriseSec = 1_700_000_000;
  const sunsetSec = sunriseSec + 12 * 3600;
  const current = {
    weather: [{ id: 800, icon: '01d' }],
    sunrise: sunriseSec,
    sunset: sunsetSec,
  };
  const sunriseMs = sunriseSec * 1000;
  const sunsetMs = sunsetSec * 1000;

  // Juste après le lever : aube. Si la conversion secondes→ms était oubliée,
  // nowMs (≈1,7e12) serait >= sunsetMs brut (≈1,7e9) et renverrait 'night'.
  assert.equal(logic.dayPeriod(sunriseMs + 60_000, current), 'dawn');
  assert.equal(logic.dayPeriod(sunsetMs - 60_000, current), 'dusk');
  assert.equal(logic.dayPeriod(sunriseMs + 6 * 3600 * 1000, current), 'day');
});

test('dayPeriod respecte les bornes exactes lever/coucher ± 1 heure', () => {
  const sunriseSec = 1_700_000_000;
  const sunsetSec = sunriseSec + 12 * 3600;
  const current = {
    weather: [{ id: 800, icon: '01d' }],
    sunrise: sunriseSec,
    sunset: sunsetSec,
  };
  const sunriseMs = sunriseSec * 1000;
  const sunsetMs = sunsetSec * 1000;

  assert.equal(logic.dayPeriod(sunriseMs - 1, current), 'night', 'avant le lever');
  assert.equal(logic.dayPeriod(sunriseMs, current), 'dawn', 'exactement au lever');
  assert.equal(logic.dayPeriod(sunriseMs + HOUR_MS - 1, current), 'dawn', 'fin de la première heure');
  assert.equal(logic.dayPeriod(sunriseMs + HOUR_MS, current), 'day', 'après la première heure');
  assert.equal(logic.dayPeriod(sunsetMs - HOUR_MS - 1, current), 'day', 'avant la dernière heure');
  assert.equal(logic.dayPeriod(sunsetMs - HOUR_MS, current), 'dusk', 'exactement une heure avant le coucher');
  assert.equal(logic.dayPeriod(sunsetMs - 1, current), 'dusk', 'juste avant le coucher');
  assert.equal(logic.dayPeriod(sunsetMs, current), 'night', 'exactement au coucher');
  assert.equal(logic.dayPeriod(sunsetMs + 1, current), 'night', 'après le coucher');
});

test('dayPeriod utilise le repli icône quand sunrise/sunset sont invalides', () => {
  const base = { sunrise: 1_700_000_000, sunset: 1_700_043_200 };
  const nowMs = 1_700_000_000 * 1000 + 60_000; // dans la journée valide

  // Lever absent/nul/non fini
  assert.equal(logic.dayPeriod(nowMs, { ...base, sunrise: undefined, weather: [{ icon: '01d' }] }), 'day');
  assert.equal(logic.dayPeriod(nowMs, { ...base, sunrise: 0, weather: [{ icon: '01d' }] }), 'day');
  assert.equal(logic.dayPeriod(nowMs, { ...base, sunrise: NaN, weather: [{ icon: '01d' }] }), 'day');
  assert.equal(logic.dayPeriod(nowMs, { ...base, sunrise: 'abc', weather: [{ icon: '01d' }] }), 'day');
  // Coucher absent/non fini
  assert.equal(logic.dayPeriod(nowMs, { sunrise: base.sunrise, weather: [{ icon: '01d' }] }), 'day');
  assert.equal(logic.dayPeriod(nowMs, { ...base, sunset: NaN, weather: [{ icon: '01d' }] }), 'day');
  assert.equal(logic.dayPeriod(nowMs, { ...base, sunset: Infinity, weather: [{ icon: '01d' }] }), 'day');
  // Coucher <= lever
  assert.equal(
    logic.dayPeriod(nowMs, { sunrise: 1_700_000_000, sunset: 1_700_000_000, weather: [{ icon: '01d' }] }),
    'day',
  );
  assert.equal(
    logic.dayPeriod(nowMs, { sunrise: 1_700_043_200, sunset: 1_700_000_000, weather: [{ icon: '01d' }] }),
    'day',
  );
  // nowMs invalide
  assert.equal(logic.dayPeriod(NaN, { ...base, weather: [{ icon: '01d' }] }), 'day');
  assert.equal(logic.dayPeriod(Infinity, { ...base, weather: [{ icon: '01d' }] }), 'day');

  // Repli selon la suffixe de l'icône
  assert.equal(logic.dayPeriod(nowMs, { sunrise: 0, weather: [{ icon: '01d' }] }), 'day', "icône 'd' -> jour");
  assert.equal(logic.dayPeriod(nowMs, { sunrise: 0, weather: [{ icon: '01n' }] }), 'night', "icône 'n' -> nuit");
  assert.equal(logic.dayPeriod(nowMs, { sunrise: 0, weather: [{ icon: '10d' }] }), 'day');
  assert.equal(logic.dayPeriod(nowMs, { sunrise: 0, weather: [{ icon: '50n' }] }), 'night');
  assert.equal(logic.dayPeriod(nowMs, { sunrise: 0, weather: [{ icon: '01' }] }), 'night', 'sans suffixe -> nuit');
  assert.equal(logic.dayPeriod(nowMs, { sunrise: 0, weather: [{}] }), 'night', 'icône absente -> nuit');
  assert.equal(logic.dayPeriod(nowMs, { sunrise: 0, weather: [] }), 'night');
  assert.equal(logic.dayPeriod(nowMs, null), 'night');
  assert.equal(logic.dayPeriod(nowMs, undefined), 'night');
});

test('dayPeriod ne lève jamais d’exception sur entrée malformée', () => {
  assert.doesNotThrow(() => logic.dayPeriod(undefined, undefined));
  assert.doesNotThrow(() => logic.dayPeriod('maintenant', { weather: 'nul' }));
  assert.doesNotThrow(() => logic.dayPeriod(null, { sunrise: {}, sunset: [] }));
});

test('modeForDaypart mappe aube/jour vers active et crépuscule/nuit vers evening', () => {
  assert.equal(logic.modeForDaypart('dawn'), 'active');
  assert.equal(logic.modeForDaypart('day'), 'active');
  assert.equal(logic.modeForDaypart('dusk'), 'evening');
  assert.equal(logic.modeForDaypart('night'), 'evening');
  // Toute autre valeur retombe sur 'evening' (présentation du soir par défaut)
  assert.equal(logic.modeForDaypart('unknown'), 'evening');
  assert.equal(logic.modeForDaypart(undefined), 'evening');
  assert.equal(logic.modeForDaypart(null), 'evening');
});

test('calendarDaysBetween calcule la différence en jours calendaires', () => {
  assert.equal(logic.calendarDaysBetween('2026-12-22', '2026-12-22'), 0, "aujourd'hui = 0 j");
  assert.equal(logic.calendarDaysBetween('2026-12-23', '2026-12-22'), 1, 'jour suivant');
  assert.equal(logic.calendarDaysBetween('2026-12-21', '2026-12-22'), -1, 'jour précédent');
  assert.equal(logic.calendarDaysBetween('2026-12-25', '2026-12-22'), 3);
  assert.equal(logic.calendarDaysBetween('2026-12-19', '2026-12-22'), -3);
  // Changements de mois et d'année
  assert.equal(logic.calendarDaysBetween('2027-01-01', '2026-12-31'), 1);
  assert.equal(logic.calendarDaysBetween('2026-03-01', '2026-02-28'), 1, 'fin février non bissextile');
  assert.equal(logic.calendarDaysBetween('2028-03-01', '2028-02-28'), 2, 'février bissextile');
});

test('calendarDaysBetween est insensible aux changements d’heure (DST)', () => {
  // Europe/Paris : passage à l’heure d’été le 2026-03-29, retour le 2026-10-25.
  // L’arithmétique calendaire UTC ne doit pas être affectée par ces jours de 23/25 h.
  assert.equal(logic.calendarDaysBetween('2026-03-30', '2026-03-28'), 2, 'semaine du passage à l’heure d’été');
  assert.equal(logic.calendarDaysBetween('2026-03-29', '2026-03-28'), 1, 'jour du changement d’heure');
  assert.equal(logic.calendarDaysBetween('2026-10-26', '2026-10-24'), 2, 'semaine du retour à l’heure d’hiver');
  assert.equal(logic.calendarDaysBetween('2026-10-25', '2026-10-24'), 1, 'jour du retour');
  assert.equal(logic.calendarDaysBetween('2026-10-25', '2026-10-25'), 0);
});

test('calendarDaysBetween rejette strictement les dates malformées (NaN)', () => {
  const valid = '2026-12-22';
  const malformed = [
    '2026-2-3', // non complété par des zéros
    '26-12-22',
    '2026/12/22',
    '2026-12-22T10:00:00Z', // date-heure, pas une date calendaire
    '2026-12-22 10:00',
    'not-a-date',
    '',
    '2026-13-01', // mois 13
    '2026-00-10', // mois 0
    '2026-12-00', // jour 0
    '2026-12-32', // jour 32
    '2026-02-30', // date impossible
    '2026-02-31',
    '2026-04-31',
    '2026-1-1',
    ' 2026-12-22', // espace parasite
    '2026-12-22 ',
  ];
  for (const bad of malformed) {
    assert.ok(Number.isNaN(logic.calendarDaysBetween(bad, valid)), `date collectée invalide : ${JSON.stringify(bad)}`);
    assert.ok(Number.isNaN(logic.calendarDaysBetween(valid, bad)), `date du jour invalide : ${JSON.stringify(bad)}`);
  }
  // Types non-chaînes
  assert.ok(Number.isNaN(logic.calendarDaysBetween(null, valid)));
  assert.ok(Number.isNaN(logic.calendarDaysBetween(undefined, valid)));
  assert.ok(Number.isNaN(logic.calendarDaysBetween(20261222, valid)));
  assert.ok(Number.isNaN(logic.calendarDaysBetween({}, valid)));
  assert.ok(Number.isNaN(logic.calendarDaysBetween(valid, null)));
  assert.ok(Number.isNaN(logic.calendarDaysBetween(valid, undefined)));
});

test('contrastTextColor choisit le texte sombre sur fond clair et blanc sur fond sombre', () => {
  assert.equal(logic.contrastTextColor(0), '#fff');
  assert.equal(logic.contrastTextColor(159), '#fff');
  assert.equal(logic.contrastTextColor(160), '#111');
  assert.equal(logic.contrastTextColor(255), '#111');
  assert.equal(logic.contrastTextColor('200'), '#111');
  assert.equal(logic.contrastTextColor(NaN), '#fff');
  assert.equal(logic.contrastTextColor(undefined), '#fff');
  assert.equal(logic.contrastTextColor('lisible'), '#fff');
});

test('thermorStatus garde seulement l’état hors chauffe et expose le niveau', () => {
  assert.deepEqual(logic.thermorStatus({
    waterTemperature: 38.5,
    targetTemperature: 50,
    heatPercent: 43,
    heatingState: false,
    absenceMode: false,
  }), {
    value: '38,5 °C',
    status: '—',
    levelPercent: 43,
  });

  assert.deepEqual(logic.thermorStatus({
    waterTemperature: 38.5,
    targetTemperature: 50,
    heatPercent: 43,
    heatingState: false,
    absenceMode: true,
    nextHeatingSlot: 'demain 00:00',
  }), {
    value: '38,5 °C',
    status: 'Inactif · prochaine chauffe demain 00:00',
    levelPercent: 43,
  });
});

test('thermorStatus garde seulement l’état pendant la chauffe', () => {
  assert.deepEqual(logic.thermorStatus({
    waterTemperature: 50,
    targetTemperature: 50,
    heatPercent: 100,
    heatingState: true,
  }), {
    value: '50,0 °C',
    status: 'en chauffe',
    levelPercent: 100,
  });
});

test('thermorStatus borne le niveau et gère les valeurs absentes ou invalides', () => {
  assert.deepEqual(logic.thermorStatus({ waterTemperature: null, absenceMode: false }), {
    value: '—',
    status: '—',
    levelPercent: null,
  });
  assert.deepEqual(logic.thermorStatus({ waterTemperature: '38.5', heatPercent: null, nextHeatingSlot: 'demain 01:00' }), {
    value: '38,5 °C',
    status: 'chauffe à demain 01:00',
    levelPercent: null,
  });
  assert.equal(logic.thermorStatus({ heatPercent: 'invalid' }).status, '—');
  assert.equal(logic.thermorStatus({ heatPercent: 'invalid' }).levelPercent, null);
  assert.equal(logic.thermorStatus({ heatPercent: 120 }).levelPercent, 100);
  assert.equal(logic.thermorStatus({ heatPercent: -10 }).levelPercent, 0);
});
