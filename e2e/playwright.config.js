const path = require('node:path');
const { defineConfig } = require('@playwright/test');

const baseURL = 'http://127.0.0.1:8001';

module.exports = defineConfig({
  testDir: './tests',
  // Tests inside one spec file stay sequential: they share the same seeded
  // database and session, so only whole files are distributed across workers.
  fullyParallel: false,
  forbidOnly: Boolean(process.env.CI),
  retries: process.env.CI ? 1 : 0,
  // The E2E tests share one seeded user: the server allows a single generation
  // per user and the chat page selects the most recent conversation on load, so
  // two projects running chat.spec.js at once steal each other's conversation
  // and see each other's running generation. CI therefore runs one worker; the
  // second one only helps locally, where the PHP built-in server is the only
  // queue (PHP_CLI_SERVER_WORKERS).
  workers: process.env.CI ? 1 : 2,
  // chat.spec.js waits up to 40 s for a streamed answer, which the 30 s default
  // per-test budget cannot honour.
  timeout: 90_000,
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
