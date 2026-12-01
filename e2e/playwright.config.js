const path = require('node:path');
const { defineConfig } = require('@playwright/test');

const baseURL = 'http://127.0.0.1:8001';

module.exports = defineConfig({
  testDir: './tests',
  fullyParallel: true,
  forbidOnly: Boolean(process.env.CI),
  retries: process.env.CI ? 1 : 0,
  // The PHP built-in server handles one request at a time.
  workers: 1,
  reporter: process.env.CI
    ? [['list'], ['html', { outputFolder: 'playwright-report', open: 'never' }]]
    : 'list',
  globalSetup: './global-setup.js',
  use: {
    baseURL,
    storageState: path.join(__dirname, '.auth', 'admin.json'),
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
  },
  projects: [
    {
      name: 'chromium',
      use: { browserName: 'chromium', viewport: { width: 1440, height: 900 } },
    },
    {
      name: 'tablet-chromium',
      use: {
        browserName: 'chromium',
        viewport: { width: 1024, height: 768 },
        isMobile: true,
        hasTouch: true,
      },
    },
  ],
  webServer: {
    command: 'docker compose -f compose.yml -f compose.e2e.yml up --build php-e2e',
    cwd: path.resolve(__dirname, '..'),
    url: baseURL,
    timeout: 180_000,
    reuseExistingServer: true,
  },
});
