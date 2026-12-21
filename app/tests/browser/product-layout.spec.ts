import { test, expect, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const root = resolve(process.cwd(), '../../..');
const fixturePath = process.env.LAYOUT_BROWSER_FIXTURE;
test.skip(
  !fixturePath,
  'Requires an explicitly provisioned synthetic organization owner with an active website and assistant.',
);
function fixture() {
  return JSON.parse(readFileSync(resolve(root, fixturePath!), 'utf8'));
}
async function login(page: Page) {
  const account = fixture();
  await page.goto('/login');
  await page.getByLabel('Email address', { exact: true }).fill(account.email);
  await page.getByLabel('Password', { exact: true }).fill(account.password);
  await page.getByRole('button', { name: 'Sign in to your workspace', exact: true }).click();
  await expect(page).toHaveURL(/\/dashboard$/);
  await expect(page.locator('.workspace .topbar')).toBeVisible();
}
async function theme(page: Page, value: 'light' | 'dark') {
  if ((await page.locator('html').getAttribute('data-theme')) !== value) {
    await page.getByRole('button', { name: `Switch to ${value} theme`, exact: true }).click();
  }
}

test('product actions keep visible gaps, equal heights and readable wrapping', async ({ page }, info) => {
  await login(page);
  const account = fixture();
  await page.goto(
    `/organizations/${account.organization_id}/products/ai-assistant?product_website=${account.website_id}`,
  );
  const actions = page.getByRole('group', { name: 'Website actions', exact: true });
  await expect(actions.locator('.button')).toHaveCount(3);
  for (const value of ['light', 'dark'] as const) {
    await theme(page, value);
    const boxes = await actions.locator('.button').evaluateAll((buttons) =>
      buttons.map((button) => {
        const box = button.getBoundingClientRect();
        return { x: box.x, y: box.y, width: box.width, height: box.height };
      }),
    );
    for (let index = 0; index < boxes.length; index++) {
      expect(Math.abs(boxes[index].height - boxes[0].height)).toBeLessThanOrEqual(1);
      if (!index) continue;
      const current = boxes[index],
        previous = boxes[index - 1];
      if (Math.abs(current.y - previous.y) < 1) {
        expect(current.x - previous.x - previous.width).toBeGreaterThanOrEqual(11);
      } else {
        expect(current.y - previous.y - previous.height).toBeGreaterThanOrEqual(11);
      }
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    await page.screenshot({
      path: info.outputPath(`product-actions-${value}.png`),
      fullPage: true,
      animations: 'disabled',
    });
  }
});

test('organization edit glyph stays centered in its button and workspace row', async ({ page }, info) => {
  await login(page);
  const response = await page.goto('/organizations');
  expect(response?.status()).toBe(200);
  const edit = page
    .locator('.organization-row')
    .filter({ has: page.locator(`a[href="/organizations/${fixture().organization_id}/overview"]`) })
    .getByRole('link', { name: /^Edit organization/ });
  await expect(edit).toBeVisible();
  for (const value of ['light', 'dark'] as const) {
    await theme(page, value);
    const offsets = await edit.evaluate((button) => {
      const box = button.getBoundingClientRect();
      const glyph = button.querySelector('svg')!.getBoundingClientRect();
      const row = button.closest('.organization-row')!.getBoundingClientRect();
      return [
        Math.abs(box.x + box.width / 2 - glyph.x - glyph.width / 2),
        Math.abs(box.y + box.height / 2 - glyph.y - glyph.height / 2),
        Math.abs(box.y + box.height / 2 - row.y - row.height / 2),
      ];
    });
    for (const offset of offsets) expect(offset).toBeLessThanOrEqual(1);
    await edit.focus();
    await expect(page.getByRole('tooltip')).toHaveText('Edit organization');
    await edit.blur();
    await page.screenshot({
      path: info.outputPath(`organization-edit-${value}.png`),
      fullPage: true,
      animations: 'disabled',
    });
  }
  await page.goto(`/organizations/${fixture().organization_id}/overview`);
  const overviewEdit = page.getByRole('link', { name: 'Edit organization', exact: true });
  await expect(overviewEdit).toBeVisible();
  expect(await overviewEdit.evaluate((button) => getComputedStyle(button).alignItems)).toBe('center');
});

test.beforeEach(async ({ page }) => {
  page.on('pageerror', (error) => console.error('UI runtime error: ' + error.message));
  page.on('requestfailed', (request) =>
    console.error('Request failed: ' + new URL(request.url()).pathname + ' ' + request.failure()?.errorText),
  );
  page.on('response', (response) => {
    if (response.status() >= 400)
      console.error('HTTP ' + response.status() + ' ' + new URL(response.url()).pathname);
  });
});

test.afterEach(async ({ page }, info) => {
  if (info.status !== info.expectedStatus)
    await page.screenshot({ path: info.outputPath('failure.png'), fullPage: true, animations: 'disabled' });
});
