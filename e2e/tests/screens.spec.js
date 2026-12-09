const { test, expect } = require('@playwright/test');

test.beforeEach(async ({ page }) => {
  await page.route('https://dendrijver.duckdns.org/**', (route) => route.fulfill({
    status: 200,
    contentType: 'image/svg+xml',
    body: '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>',
  }));
});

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
  await page.route('**/api/local/waste', (route) => route.fulfill({
    json: { household: '2027-01-13', recycling: '2027-01-08' },
  }));
  await page.route('**/api/local/trains', (route) => route.fulfill({
    json: {
      available: true, stale: false, collectedAt: '2026-12-01T17:38:00+01:00',
      departures: [
        { destination: 'Strasbourg', scheduled: '2026-12-01T18:00:00+01:00', delay: 300, platform: 'A', cancelled: false, noRealtime: false },
        { destination: 'Wissembourg', scheduled: '2026-12-01T18:15:00+01:00', delay: 0, platform: null, cancelled: true, noRealtime: false },
        { destination: 'Strasbourg', scheduled: '2026-12-01T18:30:00+01:00', delay: 0, platform: null, cancelled: false, noRealtime: true },
      ],
    },
  }));
  await page.goto('/tablet');
  await expect(page.locator('[data-widget="waste"]')).toContainText('13 janv.');
  await expect(page.locator('[data-widget="trains"]')).toContainText('+5 min');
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
  await page.goto('/tablet');
  await page.locator('[data-widget="weather"]').click();

  const dialog = page.locator('#weather-dialog');
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText('Les prévisions ne sont pas encore disponibles.');
  await dialog.getByRole('button', { name: 'Fermer les prévisions météo' }).click();
  await expect(dialog).not.toBeVisible();
});

test('tablet distinguishes an unavailable inverter from zero production', async ({ page }) => {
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

  const value = page.locator('[data-widget="solar"] strong');
  await page.evaluate(() => window.emitSolar({ available: false, production: null }));
  await expect(value).toHaveText('Indisponible');
  await page.evaluate(() => window.emitSolar({ production: 0 }));
  await expect(value).toHaveText('0 W');
  await page.evaluate(() => window.emitSolar({ production: 123 }));
  await expect(value).toHaveText('123 W');
});

test('tablet news carousel shows the three latest items one at a time', async ({ page }) => {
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

  // Only the three latest items become slides; the first one is visible.
  await expect(widget.locator('.news-carousel a')).toHaveCount(3);
  await expect(widget.locator('.news-carousel a').first()).toContainText('Première actualité');
  await expect(widget.locator('.news-carousel a.active')).toHaveCount(1);
  await expect(widget.locator('.news-dot')).toHaveCount(3);

  // The dots switch slides without waiting for the rotation timer.
  await widget.locator('.news-dot').nth(1).click();
  await expect(widget.locator('.news-carousel a').nth(1)).toContainText('Deuxième actualité');
  await expect(widget.locator('.news-carousel a.active')).toHaveCount(1);
  await expect(widget.locator('.news-dot').nth(1)).toHaveClass(/active/);

  // Clicking the visible slide opens the existing news dialog.
  await widget.locator('.news-carousel a.active').click();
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
