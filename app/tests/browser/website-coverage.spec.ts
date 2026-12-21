import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
const fixtureFile = process.env.COVERAGE_BROWSER_FIXTURE;
const root = resolve(process.cwd(), '../../..');
test.skip(
  !fixtureFile,
  'Requires a private owner fixture with three ready pages and a limited crawl with two unchecked URLs.',
);

test('incomplete website coverage is explained in studio and product overview', async ({ page }, info) => {
  const fixture = JSON.parse(readFileSync(resolve(root, fixtureFile!), 'utf8'));
  await page.goto('/login');
  await page.getByLabel('Email address', { exact: true }).fill(fixture.email);
  await page.getByLabel('Password', { exact: true }).fill(fixture.password);
  await page.getByRole('button', { name: 'Sign in to your workspace', exact: true }).click();
  await expect(page.locator('.workspace .topbar')).toBeVisible();
  for (const path of [
    `/organizations/${fixture.organization_id}/chatbots/${fixture.bot_id}`,
    `/organizations/${fixture.organization_id}/products/ai-assistant?product_website=${fixture.website_id}`,
  ]) {
    await page.goto(path);
    const notice = page.getByRole('status', { name: 'Website coverage incomplete', exact: true });
    await expect(notice).toBeVisible();
    await expect(notice.getByRole('heading', { name: 'Website coverage incomplete' })).toBeVisible();
    await expect(notice.getByText('3 of 5', { exact: true })).toBeVisible();
    await expect(notice.getByText('2', { exact: true })).toBeVisible();
    await expect(notice.getByText('3 of 3', { exact: true })).toBeVisible();
    await expect(notice).toContainText(
      'Contact your Cloud administrator to upgrade this website’s subscription plan.',
    );
    await expect(notice).toContainText('After the upgrade is active, synchronize the website again.');
    await expect(notice.getByRole('link', { name: 'View subscription & billing' })).toHaveAttribute(
      'href',
      `/organizations/${fixture.organization_id}/billing?product_website=${fixture.website_id}`,
    );
    if (path.includes('/chatbots/')) {
      await expect(page.locator('.sync-progress-percent')).toHaveText('Incomplete');
      await expect(page.locator('.sync-progress-bar')).toHaveCount(0);
    }
    for (const theme of ['light', 'dark']) {
      if ((await page.locator('html').getAttribute('data-theme')) !== theme) {
        await page.getByRole('button', { name: `Switch to ${theme} theme`, exact: true }).click();
      }
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
      await page.screenshot({
        path: info.outputPath(`${path.includes('/chatbots/') ? 'studio' : 'overview'}-${theme}.png`),
        fullPage: true,
        animations: 'disabled',
      });
    }
  }
});
