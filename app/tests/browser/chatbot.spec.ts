import { test, expect, type Page } from '@playwright/test';
import { readFileSync, mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { randomUUID } from 'node:crypto';
const root = resolve(process.cwd(), '../../..');
const fixtureFile = process.env.CHATBOT_BROWSER_ACCOUNTS;
test.skip(!fixtureFile, 'Requires explicitly provisioned synthetic AI Assistant accounts.');
function fixture() {
  return JSON.parse(readFileSync(resolve(root, fixtureFile!), 'utf8'));
}
async function login(page: Page, key = 'owner@cloud.test') {
  const account = fixture().accounts.find((entry: { email: string }) => entry.email === key);
  await page.goto('/login');
  await page.getByLabel('Email address').fill(account.login_email);
  await page.getByLabel('Password', { exact: true }).fill(account.password);
  await page.getByRole('button', { name: 'Sign in to your workspace', exact: true }).click();
  await expect(page).toHaveURL(/\/dashboard$/);
}
const studio = () => `/organizations/${fixture().organization_id}/chatbots/${fixture().chatbot_id}`;
const evidence = resolve(root, 'deployments/shared/chatbot-browser-evidence');

test('customer AI Assistant studio setup, real answer and responsive themes', async ({ page }, testInfo) => {
  test.setTimeout(240000);
  await login(page);
  await page.goto(`/organizations/${fixture().organization_id}/manage/chatbots`);
  await page.getByRole('link', { name: /Open studio/ }).click();
  await expect(page).toHaveURL(new RegExp(`${studio()}(?:\\?.*)?$`));
  await expect(page.getByRole('heading', { name: 'iTechOrbit AI Assistant', exact: true })).toBeVisible();
  await expect(page.getByLabel('Installation code')).toHaveValue(/data-assistant-id=/);
  await expect(page.getByRole('button', { name: 'Publish AI Assistant', exact: true })).toBeDisabled();
  await page.getByLabel('Your test question').fill('When is demo support available?');
  for (let count = 0; count < 30; count++) {
    if (await page.getByRole('button', { name: 'Send question', exact: true }).isEnabled()) break;
    await page.waitForTimeout(2000);
    await page.getByRole('button', { name: 'Refresh status', exact: true }).click();
    await page.waitForLoadState('networkidle');
  }
  await expect(page.getByRole('button', { name: 'Send question', exact: true })).toBeEnabled();
  const answer = page.waitForResponse(
    (response) => response.url().endsWith('/preview') && response.request().method() === 'POST',
    { timeout: 170000 },
  );
  await page.getByRole('button', { name: 'Send question', exact: true }).click();
  expect((await answer).status()).toBe(200);
  await expect(page.getByText('Answer supported by your indexed knowledge', { exact: true })).toBeVisible({
    timeout: 170000,
  });
  await expect(page.getByRole('log').getByText(/Demo support is available Monday to Friday/)).toBeVisible();
  await expect(page.getByRole('log').getByRole('link', { name: 'Demo support hours' })).toHaveAttribute(
    'href',
    new RegExp(`/organizations/${fixture().organization_id}/chatbots/${fixture().chatbot_id}/knowledge`),
  );
  mkdirSync(evidence, { recursive: true });
  for (const theme of ['light', 'dark']) {
    await page.evaluate((value) => {
      document.documentElement.dataset.theme = value;
      localStorage.setItem('theme', value);
    }, theme);
    await expect
      .poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1))
      .toBe(true);
    await page.evaluate(() => {
      window.scrollTo(0, 0);
      (document.activeElement as HTMLElement | null)?.blur();
    });
    await page.screenshot({
      path: resolve(evidence, `${testInfo.project.name}-${theme}-studio.png`),
      fullPage: true,
    });
  }
  await page.getByRole('button', { name: 'Clear chat', exact: true }).click();
  await expect(page.getByText('Answer supported by your indexed knowledge', { exact: true })).toHaveCount(0);
  await page.getByRole('link', { name: 'Settings', exact: true }).click();
  await page.getByRole('link', { name: 'Back to studio', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Test your assistant' })).toBeVisible();
});

test('restricted AI Assistant reader cannot preview or change publication', async ({ page }) => {
  await login(page, 'reader@cloud.test');
  await page.goto(studio());
  await expect(
    page.getByText('Private preview requires an active organization membership', { exact: false }),
  ).toBeVisible();
  await expect(page.getByLabel('Your test question')).toBeDisabled();
  await expect(page.getByRole('link', { name: 'Manage knowledge', exact: true })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Publish AI Assistant', exact: true })).toHaveCount(0);
  const status = await page.evaluate(
    async ({ url, requestId }) => {
      const cookie = document.cookie.split('; ').find((value) => value.startsWith('XSRF-TOKEN='));
      const response = await fetch(`${url}/preview`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-XSRF-TOKEN': cookie ? decodeURIComponent(cookie.slice(11)) : '',
        },
        body: JSON.stringify({ message: 'Support hours?', request_id: requestId }),
      });
      return response.status;
    },
    { url: studio(), requestId: randomUUID() },
  );
  expect(status).toBe(403);
});

test('studio layout across six widths and both themes', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', 'Desktop project explicitly covers phone widths too.');
  test.setTimeout(120000);
  await login(page);
  await page.goto(studio());
  mkdirSync(evidence, { recursive: true });
  for (const width of [1920, 1440, 1280, 1024, 768, 390]) {
    await page.setViewportSize({ width, height: 900 });
    for (const theme of ['light', 'dark']) {
      await page.evaluate((value) => {
        document.documentElement.dataset.theme = value;
        window.scrollTo(0, 0);
        (document.activeElement as HTMLElement | null)?.blur();
      }, theme);
      await expect(page.getByRole('heading', { name: 'iTechOrbit AI Assistant', exact: true })).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(
        true,
      );
      await page.screenshot({ path: resolve(evidence, `${width}-${theme}-layout.png`), fullPage: true });
    }
  }
});
