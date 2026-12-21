import { defineConfig, devices } from '@playwright/test';
import { resolve } from 'node:path';
const root = resolve(process.cwd(), '../../..');
export default defineConfig({
  testDir: './tests/browser',
  fullyParallel: false,
  workers: 1,
  timeout: 60000,
  outputDir: resolve(root, 'deployments/shared/browser-results'),
  reporter: [['json', { outputFile: resolve(root, 'deployments/shared/browser-results/report.json') }]],
  use: {
    baseURL: 'http://cloud.itechorbit.local:18081',
    actionTimeout: 10000,
    trace: 'off',
    screenshot: 'off',
    video: 'off',
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'] } },
    { name: 'mobile', use: { ...devices['iPhone 13'], defaultBrowserType: 'chromium' } },
  ],
});
