const fs = require('node:fs/promises');
const path = require('node:path');
const { request } = require('@playwright/test');

module.exports = async (config) => {
  const baseURL = config.projects[0].use.baseURL;
  const context = await request.newContext({ baseURL });

  try {
    const response = await context.post('/api/login', {
      data: { username: 'e2e-admin', password: 'e2e-test-password' },
    });

    if (!response.ok()) {
      throw new Error(`Unable to create the authenticated E2E session (HTTP ${response.status()}).`);
    }

    const authDirectory = path.join(__dirname, '.auth');
    await fs.mkdir(authDirectory, { recursive: true });
    await context.storageState({ path: path.join(authDirectory, 'admin.json') });
  } finally {
    await context.dispose();
  }
};
