const { test, expect } = require('@playwright/test');

test.describe('dashboard authentication', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('signs in and returns to the requested screen', async ({ page }) => {
    await page.goto('/tablet');

    await page.getByLabel('Identifiant').fill('e2e-viewer');
    await page.getByLabel('Mot de passe').fill('e2e-test-password');
    const loginResponse = page.waitForResponse((response) => response.url().endsWith('/api/login'));
    await page.getByRole('button', { name: 'Se connecter' }).click();

    expect((await loginResponse).status()).toBe(200);
    await expect(page.locator('main.tablet-page')).toBeVisible();
    await expect(page).toHaveURL(/\/tablet$/);
  });

  test('shows a useful error when credentials are rejected', async ({ page }, testInfo) => {
    await page.goto('/status');

    await page.getByLabel('Identifiant').fill(`e2e-unknown-${testInfo.project.name}`);
    await page.getByLabel('Mot de passe').fill('incorrect-password');
    const loginResponse = page.waitForResponse((response) => response.url().endsWith('/api/login'));
    await page.getByRole('button', { name: 'Se connecter' }).click();

    expect((await loginResponse).status()).toBe(401);
    await expect(page.getByRole('alert')).toContainText('Identifiant ou mot de passe incorrect.');
  });

  test('viewer is denied access to administrator screens', async ({ browser }) => {
    const context = await browser.newContext({ baseURL: 'http://127.0.0.1:8001' });

    try {
      const login = await context.request.post('/api/login', {
        data: { username: 'e2e-viewer', password: 'e2e-test-password' },
      });
      expect(login.status()).toBe(200);

      const page = await context.newPage();
      const response = await page.goto('/trusted-devices');

      expect(response.status()).toBe(403);
    } finally {
      await context.close();
    }
  });
});
