const { test, expect } = require('@playwright/test');

test('equipment animations and thermor level remain visible in evening mode', async ({ page }) => {
  const sunrise = new Date('2026-12-01T08:00:00+01:00');
  const sunset = new Date('2026-12-01T18:00:00+01:00');
  const night = new Date(sunset.getTime() + 60 * 60 * 1000);

  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.clock.setFixedTime(night);
  await page.route('**/api/weather', (route) => route.fulfill({
    json: {
      current: {
        dt: night.getTime() / 1000,
        sunrise: sunrise.getTime() / 1000,
        sunset: sunset.getTime() / 1000,
        temp: 8,
        humidity: 90,
        weather: [{ id: 800, description: 'clear sky', icon: '01n' }],
      },
      daily: [],
    },
  }));
  await page.route('**/api/thermor', (route) => route.fulfill({
    json: {
      available40Degrees: 100,
      waterTemperature: 38.5,
      targetTemperature: 50,
      heatPercent: 59,
      heatingState: true,
      absenceMode: false,
    },
  }));
  await page.addInitScript(() => {
    const NativeEventSource = window.EventSource;
    window.EventSource = function (url) {
      if (url !== '/api/solar/stream' && url !== '/api/heating/stream') {
        return new NativeEventSource(url);
      }
      return {
        addEventListener(type, handler) {
          if (url === '/api/solar/stream' && type === 'solar') {
            window.emitSolar = (data) => handler({ data: JSON.stringify(data) });
          }
          if (url === '/api/heating/stream' && type === 'heating') {
            window.emitHeating = (data) => handler({ data: JSON.stringify(data) });
          }
        },
      };
    };
  });

  await page.goto('/tablet');
  await page.waitForFunction(() => typeof window.emitSolar === 'function'
    && typeof window.emitHeating === 'function');
  await page.evaluate(() => {
    window.emitSolar({ available: true, production: 1234 });
    window.emitHeating({
      rooms: [{ name: 'Salon', temperature: 20.4, setpoint: 21, humidity: 50, heating: true }],
    });
  });

  const stage = page.locator('.dashboard-stage');
  await expect(stage).toHaveAttribute('data-mode', 'evening');

  const heatingRow = page.locator('[data-widget="heating"] [data-heating="true"]');
  await expect(heatingRow.locator('.heat')).toBeVisible();
  await expect(heatingRow.locator('.heat path').first()).toHaveCSS('animation-name', 'tablet-heat-up');

  const thermor = page.locator('[data-widget="thermor"]');
  await expect(thermor).toHaveAttribute('data-state', 'alert');
  await expect(thermor.locator('[data-thermor-status]')).toHaveText('en chauffe');
  const tank = thermor.locator('.tank');
  await expect(tank).toBeVisible();
  await expect(tank).toHaveAttribute('data-level', 'known');
  expect(await tank.evaluate((element) => element.style.getPropertyValue('--thermor-level'))).toBe('59%');
  await expect(thermor.locator('.tank i')).toHaveCSS('animation-name', 'tablet-tank-heat');

  const solar = page.locator('[data-widget="solar"]');
  await expect(solar).toHaveAttribute('data-state', 'ok');
  await expect(solar.locator('.sun')).toBeVisible();
  await expect(solar.locator('.rays')).toHaveCSS('animation-name', 'tablet-turn');
  await expect(solar.locator('.mode-evening')).toBeVisible();
  await expect(solar.locator('.mode-evening .flow')).toHaveCSS('animation-name', 'tablet-flow-go');
  await expect(solar.locator('.mode-active')).not.toBeVisible();

  await page.unroute('**/api/thermor');
  await page.route('**/api/thermor', (route) => route.fulfill({
    json: {
      available40Degrees: 100,
      waterTemperature: 38.5,
      targetTemperature: 50,
      heatPercent: 59,
      heatingState: false,
      absenceMode: true,
      nextHeatingSlot: 'demain 00:00',
    },
  }));
  await page.reload();
  await expect(thermor.locator('[data-thermor-status]')).toHaveText('Inactif · prochaine chauffe demain 00:00');
  await expect(tank).toHaveAttribute('data-level', 'known');
  expect(await tank.evaluate((element) => element.style.getPropertyValue('--thermor-level'))).toBe('59%');
  await expect(thermor.locator('.tank i')).toHaveCSS('animation-name', 'none');
});
