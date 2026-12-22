import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve, sep } from 'node:path';

test('login labels and keyboard password visibility remain accessible', async ({ page }) => {
  const build = resolve(process.cwd(), 'public/build');
  const manifest = JSON.parse(readFileSync(resolve(build, 'manifest.json'), 'utf8'));
  const initial = {
    component: 'auth/Login',
    url: '/login',
    version: null,
    clearHistory: false,
    encryptHistory: false,
    props: {
      auth: { user: null },
      flash: { status: null },
      errors: {},
      navigation: [],
      workspaceContext: { organizations: [], current: null },
      organizationAssistant: null,
    },
  };
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('http://auth.test/**', async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path.startsWith('/build/')) {
      const file = resolve(build, path.slice(7));
      if (!file.startsWith(build + sep)) {
        await route.fulfill({ status: 404 });
        return;
      }
      await route.fulfill({
        contentType: file.endsWith('.css') ? 'text/css' : 'text/javascript',
        body: readFileSync(file),
      });
      return;
    }
    await route.fulfill({
      contentType: 'text/html',
      body: `<html><head><link rel="stylesheet" href="/build/${manifest['resources/css/app.css'].file}"></head><body><div id="app"></div><script type="application/json" data-page="app">${JSON.stringify(initial)}</script><script type="module" src="/build/${manifest['resources/js/app.ts'].file}"></script></body></html>`,
    });
  });
  await page.goto('http://auth.test/login');
  await expect(page.getByLabel('Email address')).toBeVisible();
  const password = page.getByLabel('Password', { exact: true });
  await password.fill('synthetic-test-value');
  await expect(password).toHaveAttribute('type', 'password');
  await page.getByRole('button', { name: 'Show password', exact: true }).focus();
  await page.keyboard.press('Enter');
  await expect(password).toHaveAttribute('type', 'text');
  await expect(page.getByRole('button', { name: 'Hide password' })).toHaveAttribute('aria-pressed', 'true');
  await page.keyboard.press('Space');
  await expect(password).toHaveAttribute('type', 'password');
  await expect(password).toHaveValue('synthetic-test-value');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  expect(errors).toEqual([]);
});
