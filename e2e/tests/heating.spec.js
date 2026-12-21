const { test, expect } = require('@playwright/test');

// The php-e2e container runs with APP_ENV=test, which also configures the
// ingestion token through compose.e2e.yml (HOME_PUSH_TOKEN).
const HOME_PUSH_TOKEN = 'e2e-home-push-token';

const STATES = {
  states: [
    {
      entity_id: 'climate.salon',
      state: 'heat',
      attributes: {
        friendly_name: 'Salon',
        current_temperature: 20.4,
        temperature: 21.0,
        hvac_mode: 'heat',
        hvac_action: 'heating',
      },
      last_updated: '2026-12-02T10:00:00+00:00',
    },
    {
      entity_id: 'climate.chambre',
      state: 'idle',
      attributes: { friendly_name: 'Chambre', current_temperature: 19.0, hvac_action: 'idle' },
      last_updated: '2026-12-02T10:00:00+00:00',
    },
  ],
};

test('home ingestion rejects pushes without a valid token', async ({ request }) => {
  const response = await request.post('/api/home/states', { data: STATES });
  expect(response.status()).toBe(401);

  const wrongToken = await request.post('/api/home/states', {
    headers: { Authorization: 'Bearer wrong-token' },
    data: STATES,
  });
  expect(wrongToken.status()).toBe(401);
});

test('tablet heating widget is fed by the collector push through SSE', async ({ page }) => {
  // Nothing recorded yet: the widget renders its empty state.
  await page.goto('/tablet');
  const widget = page.locator('[data-widget="heating"]');
  await expect(widget).toBeVisible();
  await expect(widget).toContainText('Chauffage');

  // Push through the same authenticated endpoint the local collector uses.
  const push = await page.request.post('/api/home/states', {
    headers: { Authorization: `Bearer ${HOME_PUSH_TOKEN}` },
    data: STATES,
  });
  expect(push.status()).toBe(202);

  // The heating stream pushes the new summary; EventSource reconnects after
  // the test-environment stream closes, so the widget updates on its own.
  await expect(widget).toContainText('Salon', { timeout: 15_000 });
  await expect(widget).toContainText('20,4°');
  await expect(widget.locator('[data-heating="true"]')).toHaveCount(1);
  await expect(widget).toContainText('Chambre');
  // At least one actuator is heating: the widget gets the animated alert border.
  await expect(widget).toHaveAttribute('data-state', 'alert');

  // The SSE endpoint speaks text/event-stream under the viewer session.
  const event = await page.evaluate(
    () =>
      new Promise((resolve, reject) => {
        const source = new EventSource('/api/heating/stream');
        source.addEventListener('heating', (e) => {
          source.close();
          resolve({ payload: JSON.parse(e.data), contentType: 'ok' });
        });
        source.onerror = () => {
          // The stream closes after one event in the test environment; the
          // browser reconnects on its own, which delivers the event.
        };
        setTimeout(() => reject(new Error('no heating event received')), 10_000);
      }),
  );
  expect(event.payload.rooms).toHaveLength(2);
  expect(event.payload.heatingRooms).toBe(1);
});
