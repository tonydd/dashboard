const { test, expect } = require('@playwright/test');

test.beforeEach(async ({ page }) => {
  await page.route('https://dendrijver.duckdns.org/**', (route) => route.fulfill({
    status: 200,
    contentType: 'image/svg+xml',
    body: '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>',
  }));
});

// A tiny valid SVG so the slideshow image always "loads" and decodes.
const SLIDESHOW_IMAGE_SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="1280" height="800"><rect width="1280" height="800" fill="#1c2a44"/></svg>';
const mockSlideshowImage = (route) => route.fulfill({
  status: 200,
  contentType: 'image/svg+xml',
  body: SLIDESHOW_IMAGE_SVG,
});

// Records every data-phase mutation of the shared stage together with the fixed
// header's opacity and the clock position, and marks the document so tests can
// prove that no reload happened during a transition.
async function installStageProbe(page) {
  await page.evaluate(() => {
    window.__stageMarker = 'same-document';
    window.__phases = [];
    const stage = document.querySelector('.dashboard-stage');
    const header = stage.querySelector('.stage-header');
    const clock = stage.querySelector('[data-clock-time]');
    const opacity = (selector) => getComputedStyle(stage.querySelector(selector)).opacity;
    new MutationObserver(() => {
      const phase = stage.dataset.phase;
      if (!phase) return;
      const rect = clock.getBoundingClientRect();
      window.__phases.push({
        phase,
        headerOpacity: getComputedStyle(header).opacity,
        tabletOpacity: opacity('.tablet-fade'),
        weatherOpacity: opacity('.weather-background'),
        slideshowOpacity: opacity('.slideshow-layer'),
        clockRect: { x: rect.x, y: rect.y, width: rect.width, height: rect.height },
      });
    }).observe(stage, { attributes: true, attributeFilter: ['data-phase'] });
  });
}

async function expectRecordedPhases(page, expectedPhases, clockBefore) {
  const phases = await page.evaluate(() => window.__phases);
  expect(phases.map((entry) => entry.phase)).toEqual(expectedPhases);
  const stableLayersByPhase = {
    'content-out': { weatherOpacity: '1', slideshowOpacity: '0' },
    'background-in': { tabletOpacity: '0' },
    'background-out': { tabletOpacity: '0' },
    'content-in': { weatherOpacity: '1', slideshowOpacity: '0' },
  };
  for (const entry of phases) {
    // The header is outside the fading layers: it stays opaque and the clock
    // never moves during either transition direction.
    expect(entry.headerOpacity).toBe('1');
    expect(entry.clockRect).toEqual(clockBefore);
    // Layers not animated by the current phase must keep their endpoint
    // opacity; this catches the old snap between WAAPI phases.
    for (const [property, value] of Object.entries(stableLayersByPhase[entry.phase] || {})) {
      expect(entry[property]).toBe(value);
    }
  }
  // Same document: no reload and no location.replace navigation.
  expect(await page.evaluate(() => window.__stageMarker)).toBe('same-document');
}

const screens = [
  { path: '/tablet', selector: 'main.tablet-page', content: 'Plaque' },
  { path: '/slideshow', selector: 'main.slideshow-page' },
  { path: '/camera', selector: 'main.camera-page', content: 'Caméras — cliquez pour voir le flux' },
  { path: '/camera-node', selector: 'main.camera-node-page', content: 'Caméra' },
  { path: '/status', selector: 'main.status-page', content: 'Statut des services' },
  { path: '/trusted-devices', selector: 'main.tablet-background-page', content: 'Appareils de confiance' },
  { path: '/tablet-background', selector: 'main.tablet-background-page', content: 'Image de fond de la tablette' },
  { path: '/ornithorynque', selector: 'main.admin-page', content: 'Administration' },
  { path: '/heating', selector: 'main.heating-page', content: 'Chauffage' },
  { path: '/notifications', selector: 'main.tablet-background-page', content: 'Notifications' },
];

for (const screen of screens) {
  test(`${screen.path} renders for an authenticated admin`, async ({ page }) => {
    await page.goto(screen.path);

    await expect(page.locator(screen.selector)).toBeVisible();
    if (screen.content) {
      await expect(page.locator('main')).toContainText(screen.content);
    }
  });
}

test('/tablet and /slideshow serve the shared stage with their own initial view', async ({ page }) => {
  const tabletResponse = await page.goto('/tablet');
  expect(tabletResponse.status()).toBe(200);
  const stage = page.locator('main.tablet-page.dashboard-stage');
  await expect(stage).toHaveAttribute('data-view', 'tablet');
  await expect(stage).toHaveAttribute('data-auto-slideshow');
  await expect(stage).toHaveAttribute('data-auto-tablet');

  const slideshowResponse = await page.goto('/slideshow');
  expect(slideshowResponse.status()).toBe(200);
  await expect(stage).toHaveAttribute('data-view', 'slideshow');
  await expect(stage).toHaveClass(/slideshow-page/);
});

test('tablet timer supports selecting and starting a preset', async ({ page }) => {
  await page.goto('/tablet');
  await page.locator('[data-timer="oven"]').click();

  const dialog = page.locator('#timer-dialog');
  await expect(dialog).toBeVisible();
  await dialog.locator('[data-add-seconds="60"]').click();
  await expect(dialog.locator('#timer-seconds')).toHaveValue('60');
  await dialog.locator('#timer-start').click();

  await expect.poll(() => page.evaluate(() => localStorage.getItem('timer-oven'))).toMatch(/^\d+$/);
});

test('local widgets fit the 1280×800 tablet and show collection and train status', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  // Fix the browser clock near the fixture so the estimated-time countdown of
  // the live departure is meaningful: 18:05 - 18:00 = 5 min.
  await page.clock.setFixedTime(new Date('2026-12-01T18:00:00+01:00'));
  await page.route('**/api/local/waste', (route) => route.fulfill({
    json: { household: '2027-01-13', recycling: '2027-01-08' },
  }));
  await page.route('**/api/local/trains', (route) => route.fulfill({
    json: {
      available: true, stale: false, collectedAt: '2026-12-01T17:38:00+01:00',
      departures: [
        { destination: 'Strasbourg', scheduled: '2026-12-01T18:00:00+01:00', estimated: '2026-12-01T18:05:00+01:00', delay: 300, platform: 'A', cancelled: false, noRealtime: false },
        { destination: 'Wissembourg', scheduled: '2026-12-01T18:15:00+01:00', estimated: '2026-12-01T18:15:00+01:00', delay: 0, platform: null, cancelled: true, noRealtime: false },
        { destination: 'Strasbourg', scheduled: '2026-12-01T18:30:00+01:00', estimated: '2026-12-01T18:30:00+01:00', delay: 0, platform: null, cancelled: false, noRealtime: true },
      ],
    },
  }));
  await page.goto('/tablet');
  await expect(page.locator('[data-widget="waste"]')).toContainText('13 janv.');
  await expect(page.locator('[data-widget="trains"]')).toContainText('Relevé');
  await expect(page.locator('[data-widget="trains"]')).toContainText('voie A');
  await expect(page.locator('[data-widget="trains"]')).toContainText('5 min');
  await expect(page.locator('[data-widget="trains"]')).toContainText('supprimé');
  await expect(page.locator('[data-widget="trains"]')).toContainText('horaire');
  for (const name of ['fuel', 'waste', 'trains', 'news']) {
    const widget = page.locator(`[data-widget="${name}"]`);
    const box = await widget.boundingBox();
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.y + box.height).toBeLessThanOrEqual(800);
    expect(await widget.evaluate((element) => element.scrollHeight <= element.clientHeight)).toBe(true);
  }
});

test('tablet opens and closes the weather forecast dialog', async ({ page }) => {
  // Force a weather failure so the dialog shows its deterministic empty state.
  await page.route('**/api/weather', (route) => route.fulfill({
    status: 503,
    contentType: 'application/json',
    body: JSON.stringify({ error: 'weather unavailable' }),
  }));
  await page.goto('/tablet');
  await page.locator('[data-widget="weather"]').click();

  const dialog = page.locator('#weather-dialog');
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText('Les prévisions ne sont pas encore disponibles.');
  await dialog.getByRole('button', { name: 'Fermer les prévisions météo' }).click();
  await expect(dialog).not.toBeVisible();
});

test('tablet distinguishes an unavailable inverter from zero production in kW', async ({ page }) => {
  await page.addInitScript(() => {
    const NativeEventSource = window.EventSource;
    window.EventSource = function (url) {
      if (url !== '/api/solar/stream') return new NativeEventSource(url);
      return {
        addEventListener(type, handler) {
          if (type === 'solar') window.emitSolar = (data) => handler({ data: JSON.stringify(data) });
        },
      };
    };
  });
  await page.goto('/tablet');
  await page.waitForFunction(() => typeof window.emitSolar === 'function');

  const value = page.locator('[data-solar-production]');
  await page.evaluate(() => window.emitSolar({ available: false, production: null }));
  await expect(value).toHaveText('Indisponible');
  await page.evaluate(() => window.emitSolar({ production: 0 }));
  await expect(value).toHaveText('0 kW');
  await page.evaluate(() => window.emitSolar({ production: 123 }));
  await expect(value).toHaveText('0,1 kW');
  await expect(page.locator('[data-solar-production-status]')).toHaveText('en production');
});

test('tablet news footer rotates automatically every six seconds without dots', async ({ page }) => {
  await page.clock.install({ time: new Date('2026-12-01T18:00:00+01:00') });
  await page.route('**/api/news', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({ items: [
      { link: 'https://ssf.example/1', title: 'Première actualité' },
      { link: 'https://ssf.example/2', title: 'Deuxième actualité' },
      { link: 'https://ssf.example/3', title: 'Troisième actualité' },
      { link: 'https://ssf.example/4', title: 'Quatrième actualité (ignorée)' },
    ] }),
  }));

  await page.goto('/tablet');
  const widget = page.locator('[data-widget="news"]');

  // Only the three latest items become slides; the first one is visible and
  // the pagination dots of the old carousel are gone.
  await expect(widget.locator('[data-news-article]')).toHaveCount(3);
  await expect(widget.locator('[data-news-article]').first()).toContainText('Actus SSF — Première actualité');
  await expect(widget.locator('[data-news-article].active')).toHaveCount(1);
  await expect(widget.locator('[data-news-article].active')).toContainText('Première actualité');
  await expect(page.locator('.news-dot')).toHaveCount(0);

  // Automatic rotation driven by the mocked clock, no real sleeps: each
  // runFor(6000) advances exactly one six-second rotation step.
  await page.clock.runFor(6000);
  await expect(widget.locator('[data-news-article]').nth(1)).toHaveClass(/active/);
  await expect(widget.locator('[data-news-article]').nth(1)).toContainText('Deuxième actualité');
  await page.clock.runFor(6000);
  await expect(widget.locator('[data-news-article]').nth(2)).toHaveClass(/active/);
  await expect(widget.locator('[data-news-article]').nth(2)).toContainText('Troisième actualité');

  // Clicking the visible slide still opens the existing news dialog.
  await widget.locator('[data-news-article].active').click();
  await expect(page.locator('#news-dialog')).toBeVisible();
});

test('tablet displays every expected widget and control', async ({ page }) => {
  await page.goto('/tablet');

  for (const name of ['weather', 'solar', 'thermor', 'heating', 'water-quality', 'air-quality', 'fuel', 'waste', 'trains', 'news']) {
    await expect(page.locator(`[data-widget="${name}"]`)).toBeVisible();
  }
  await expect(page.locator('[data-timer="stove"]')).toBeVisible();
  await expect(page.locator('[data-timer="oven"]')).toBeVisible();
  // Le bouton caméra est de retour, mais rien ne doit être branché au chargement
  // et la navigation d'actions ne revient pas.
  await expect(page.locator('[data-camera-toggle]')).toBeVisible();
  await expect(page.locator('[data-camera-label]')).toHaveText('OFF');
  await expect(page.locator('.tablet-nav')).toHaveCount(0);
  await expect(page.locator('[data-clock-time]')).not.toBeEmpty();
});

test('tablet and slideshow never request the stored tablet background image', async ({ page }) => {
  const backgroundRequests = [];
  page.on('request', (request) => {
    if (request.url().includes('/api/tablet-background/image')) backgroundRequests.push(request.url());
  });
  await page.route('**/api/slideshow/image**', mockSlideshowImage);

  await page.goto('/tablet');
  await expect(page.locator('.dashboard-stage')).toHaveAttribute('data-view', 'tablet');
  await page.locator('.stage-header [data-stage-toggle]').click();
  await expect(page.locator('.dashboard-stage')).toHaveAttribute('data-view', 'slideshow');
  await page.goto('/slideshow');
  await expect(page.locator('.dashboard-stage')).toHaveAttribute('data-view', 'slideshow');

  expect(backgroundRequests).toEqual([]);
});

test('tablet to slideshow animates content-out then background-in with a fixed header', async ({ page }) => {
  await page.route('**/api/slideshow/image**', mockSlideshowImage);
  await page.goto('/tablet');
  await installStageProbe(page);
  const clockBefore = await page.locator('[data-clock-time]').boundingBox();

  await page.locator('.stage-header [data-stage-toggle]').click();

  const stage = page.locator('.dashboard-stage');
  await expect(stage).toHaveAttribute('data-view', 'slideshow');
  await expect(page).toHaveURL(/\/slideshow$/);
  await expectRecordedPhases(page, ['content-out', 'background-in'], clockBefore);

  // The fixed header stays without a text border or shadow. The dark test
  // image keeps both header regions white.
  await expect(page.locator('.stage-header')).toHaveCSS('opacity', '1');
  await expect(page.locator('.stage-header .clock-time')).toHaveCSS('text-shadow', 'none');
  await expect(page.locator('.stage-header .clock-time')).toHaveCSS('color', 'rgb(255, 255, 255)');
  await expect(page.locator('.stage-header .stage-weather .weather-current p')).toHaveCSS('text-shadow', 'none');
  await expect(page.locator('.stage-header .stage-weather .weather-current p')).toHaveCSS('color', 'rgb(255, 255, 255)');

  // Content switched: tablet region inert, slideshow layer active.
  await expect(page.locator('.tablet-fade')).toHaveAttribute('aria-hidden', 'true');
  await expect(page.locator('.slideshow-layer')).toHaveAttribute('aria-hidden', 'false');
  await expect(page.locator('.slideshow-image')).toBeVisible();
});

test('slideshow to tablet reverses the phase order and restores white header text', async ({ page }) => {
  await page.route('**/api/slideshow/image**', mockSlideshowImage);
  await page.goto('/slideshow?name=Cuisine');
  await installStageProbe(page);
  const clockBefore = await page.locator('[data-clock-time]').boundingBox();

  await page.locator('.stage-header [data-stage-toggle]').click();

  const stage = page.locator('.dashboard-stage');
  await expect(stage).toHaveAttribute('data-view', 'tablet');
  await expect(page).toHaveURL('/tablet?name=Cuisine');
  await expectRecordedPhases(page, ['background-out', 'content-in'], clockBefore);
  await expect(page.locator('.stage-header .clock-time')).toHaveCSS('text-shadow', 'none');
  await expect(page.locator('.stage-header .clock-time')).toHaveCSS('color', 'rgb(255, 255, 255)');
  await expect(page.locator('.stage-header .stage-weather .weather-current p')).toHaveCSS('text-shadow', 'none');
  await expect(page.locator('.stage-header .stage-weather .weather-current p')).toHaveCSS('color', 'rgb(255, 255, 255)');
  await expect(page.locator('.tablet-fade')).toHaveAttribute('aria-hidden', 'false');
});

test('slideshow header contrast follows the clock and weather background regions', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await page.route('**/api/slideshow/image**', (route) => route.fulfill({
    status: 200,
    contentType: 'image/svg+xml',
    body: '<svg xmlns="http://www.w3.org/2000/svg" width="1280" height="800"><rect width="640" height="800" fill="#111"/><rect x="640" width="640" height="800" fill="#fff"/></svg>',
  }));
  await page.goto('/slideshow');
  const stage = page.locator('.dashboard-stage');
  const clock = page.locator('.stage-header .clock-time');
  const weather = page.locator('.stage-header .stage-weather .weather-current p');
  await expect(stage).toHaveAttribute('data-image-unavailable', 'false');

  // The left half is dark for the clock; the right half is light for weather.
  await expect(clock).toHaveCSS('color', 'rgb(255, 255, 255)');
  await expect(weather).toHaveCSS('color', 'rgb(17, 17, 17)');
  await expect(clock).toHaveCSS('text-shadow', 'none');
  await expect(weather).toHaveCSS('text-shadow', 'none');

  await page.locator('.stage-header [data-stage-toggle]').click();
  await expect(stage).toHaveAttribute('data-view', 'tablet');
  await expect(clock).toHaveCSS('color', 'rgb(255, 255, 255)');
  await expect(weather).toHaveCSS('color', 'rgb(255, 255, 255)');

  await page.locator('.stage-header [data-stage-toggle]').click();
  await expect(stage).toHaveAttribute('data-view', 'slideshow');
  await expect(clock).toHaveCSS('color', 'rgb(255, 255, 255)');
  await expect(weather).toHaveCSS('color', 'rgb(17, 17, 17)');
});

test('manual and popstate transitions preserve the query string', async ({ page }) => {
  await page.route('**/api/slideshow/image**', mockSlideshowImage);
  await page.goto('/tablet?name=Cuisine&facing=user');
  const stage = page.locator('.dashboard-stage');

  // Manual link transition: pushState keeps the query string.
  await page.locator('.stage-header [data-stage-toggle]').click();
  await expect(stage).toHaveAttribute('data-view', 'slideshow');
  await expect(page).toHaveURL('/slideshow?name=Cuisine&facing=user');

  // popstate runs the reverse transition without writing history itself.
  await page.evaluate(() => window.history.back());
  await expect(page).toHaveURL('/tablet?name=Cuisine&facing=user');
  await expect(stage).toHaveAttribute('data-view', 'tablet');

  await page.evaluate(() => window.history.forward());
  await expect(page).toHaveURL('/slideshow?name=Cuisine&facing=user');
  await expect(stage).toHaveAttribute('data-view', 'slideshow');
});

test('reduced motion performs the view change immediately', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.route('**/api/slideshow/image**', mockSlideshowImage);
  await page.goto('/tablet');
  await page.locator('.stage-header [data-stage-toggle]').click();

  const stage = page.locator('.dashboard-stage');
  await expect(stage).toHaveAttribute('data-view', 'slideshow');
  await expect(page).toHaveURL(/\/slideshow$/);
  await expect(stage).not.toHaveAttribute('aria-busy', 'true');
  await expect(stage).not.toHaveAttribute('data-phase');
});

test('tablet to slideshow aborts without fading when both images fail', async ({ page }) => {
  await page.route('**/api/slideshow/image**', (route) => route.abort());
  await page.route('**/api/background', (route) => route.abort());
  await page.goto('/tablet');
  await page.locator('.stage-header [data-stage-toggle]').click();

  const stage = page.locator('.dashboard-stage');
  await expect(stage).toHaveAttribute('data-image-unavailable', 'true');
  await expect(stage).toHaveAttribute('data-view', 'tablet');
  await expect(page).toHaveURL(/\/tablet$/);
  await expect(stage).not.toHaveAttribute('aria-busy', 'true');
  await expect(stage).not.toHaveAttribute('data-phase');
  await expect(page.locator('.tablet-fade')).toHaveAttribute('aria-hidden', 'false');
});

test('direct /slideshow without a usable image degrades to the weather background', async ({ page }) => {
  await page.route('**/api/slideshow/image**', (route) => route.abort());
  await page.route('**/api/background', (route) => route.abort());
  const response = await page.goto('/slideshow');
  expect(response.status()).toBe(200);

  const stage = page.locator('.dashboard-stage');
  await expect(stage).toHaveAttribute('data-view', 'slideshow');
  await expect(stage).toHaveAttribute('data-image-unavailable', 'true');
  await expect(page.locator('.stage-header')).toBeVisible();
  await expect(page.locator('[data-clock-time]')).not.toBeEmpty();
  await expect(page.locator('.weather-background')).toHaveCSS('opacity', '1');
  await expect(page.locator('.slideshow-layer')).toHaveCSS('opacity', '0');
});

test('the dwell timer returns to the previous view automatically with replaceState', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.clock.install({ time: new Date('2026-12-01T18:00:00+01:00') });
  await page.route('**/api/slideshow/image**', mockSlideshowImage);
  await page.goto('/slideshow?name=Cuisine&facing=user');

  // Shorten the tablet dwell so the automatic return is observable without
  // any long sleep; it is read when the dwell timer is (re)scheduled.
  await page.evaluate(() => {
    document.querySelector('.dashboard-stage').dataset.autoSlideshow = '3000';
  });
  const historyBefore = await page.evaluate(() => window.history.length);

  // Manual transition to the tablet pushes a history entry and restarts the dwell.
  await page.locator('.stage-header [data-stage-toggle]').click();
  const stage = page.locator('.dashboard-stage');
  await expect(stage).toHaveAttribute('data-view', 'tablet');
  await expect(page).toHaveURL('/tablet?name=Cuisine&facing=user');
  const historyAfterPush = await page.evaluate(() => window.history.length);
  expect(historyAfterPush).toBe(historyBefore + 1);

  // The shortened dwell fires the automatic return; replaceState adds no entry.
  await page.clock.runFor(5000);
  await expect(stage).toHaveAttribute('data-view', 'slideshow');
  await expect(page).toHaveURL('/slideshow?name=Cuisine&facing=user');
  expect(await page.evaluate(() => window.history.length)).toBe(historyAfterPush);
});

test('weather and daypart drive the dynamic context without a weather refetch', async ({ page }) => {
  const sunrise = new Date('2026-12-01T08:00:00+01:00');
  const sunset = new Date('2026-12-01T18:00:00+01:00');
  const initial = new Date(sunrise.getTime() + 59 * 60 * 1000);
  let weatherRequests = 0;
  await page.clock.install({ time: initial });
  await page.route('**/api/weather', (route) => {
    weatherRequests += 1;
    return route.fulfill({
      json: {
        current: {
          dt: initial.getTime() / 1000,
          sunrise: sunrise.getTime() / 1000,
          sunset: sunset.getTime() / 1000,
          temp: 12.4,
          humidity: 65,
          weather: [{ id: 800, description: 'clear sky', icon: '01d' }],
        },
        daily: [],
      },
    });
  });
  await page.goto('/tablet');
  const stage = page.locator('.dashboard-stage');
  await expect(stage).toHaveAttribute('data-daypart', 'dawn');
  await expect(stage).toHaveAttribute('data-mode', 'active');
  await expect(stage).toHaveAttribute('data-weather', 'clear');

  // Cross sunrise + 60 min: the clock tick changes the context, while the
  // ten-minute weather polling interval is not reached.
  await page.clock.runFor(2 * 60 * 1000);
  await expect(stage).toHaveAttribute('data-daypart', 'day');
  await expect(stage).toHaveAttribute('data-mode', 'active');
  expect(weatherRequests).toBe(1);
});

test('rain at night selects the rain layer and evening presentation', async ({ page }) => {
  const sunrise = new Date('2026-12-01T08:00:00+01:00');
  const sunset = new Date('2026-12-01T18:00:00+01:00');
  const night = new Date(sunset.getTime() + 60 * 60 * 1000);
  await page.clock.setFixedTime(night);
  await page.route('**/api/weather', (route) => route.fulfill({
    json: {
      current: {
        dt: night.getTime() / 1000,
        sunrise: sunrise.getTime() / 1000,
        sunset: sunset.getTime() / 1000,
        temp: 8,
        humidity: 90,
        weather: [{ id: 500, description: 'light rain', icon: '10n' }],
      },
      daily: [],
    },
  }));
  await page.goto('/tablet');
  const stage = page.locator('.dashboard-stage');
  await expect(stage).toHaveAttribute('data-daypart', 'night');
  await expect(stage).toHaveAttribute('data-mode', 'evening');
  await expect(stage).toHaveAttribute('data-weather', 'rain');
});

const overflowScreens = ['/tablet', '/slideshow', '/status', '/ornithorynque', '/tablet-background', '/trusted-devices', '/notifications'];
const overflowViewports = [
  { width: 390, height: 844 },
  { width: 768, height: 1024 },
  { width: 1280, height: 800 },
  { width: 1920, height: 1080 },
];

for (const viewport of overflowViewports) {
  test(`no horizontal overflow at ${viewport.width}x${viewport.height}`, async ({ page }, testInfo) => {
    // The viewport is forced below, so the project viewport is irrelevant:
    // running this in both projects would measure the same thing twice.
    test.skip(testInfo.project.name !== 'chromium', 'viewport is set explicitly by the test');
    await page.setViewportSize(viewport);
    for (const path of overflowScreens) {
      // Only the layout is measured, so waiting for images and widgets is wasted.
      await page.goto(path, { waitUntil: 'domcontentloaded' });
      const overflow = await page.evaluate(() => {
        const doc = document.documentElement;
        return Math.max(doc.scrollWidth, document.body.scrollWidth) - doc.clientWidth;
      });
      expect(overflow, `${path} déborde horizontalement de ${overflow}px`).toBeLessThanOrEqual(0);
    }
  });
}

test('status data and history range load from the authenticated APIs', async ({ page }) => {
  const statusResponse = page.waitForResponse((response) => response.url().endsWith('/api/status'));
  await page.goto('/status');

  expect((await statusResponse).status()).toBe(200);
  await expect(page.locator('[data-status-card="cpu"] [data-status-value]')).not.toHaveText('—');

  const historyResponse = page.waitForResponse((response) => response.url().includes('/api/status/history?days=1'));
  await page.locator('[data-history-days="1"]').click();
  expect((await historyResponse).status()).toBe(200);
});
