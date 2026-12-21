import { test, expect, type Page } from '@playwright/test';
import { readFileSync, mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
const root = resolve(process.cwd(), '../../..');
const path = process.env.WEBSITE_ASSISTANT_ACCOUNTS;
test.skip(!path, 'Requires separately provisioned website isolation fixtures.');
const data = () => JSON.parse(readFileSync(resolve(root, path!), 'utf8'));
const launcher = (page: Page) => page.getByRole('button', { name: /AI Assistant$/ });
const dialog = (page: Page) => page.getByRole('dialog', { name: /AI Assistant$/ });
async function login(page: Page, role = 'owner') {
  const account = data().accounts.find((item: { email: string }) => item.email === `${role}@cloud.test`);
  await page.goto('/login');
  await page.getByLabel('Email address', { exact: true }).fill(account.login_email);
  await page.getByLabel('Password', { exact: true }).fill(account.password);
  await page.getByRole('button', { name: 'Sign in to your workspace', exact: true }).click();
  await expect(page).toHaveURL(/\/dashboard$/);
}
async function selectOrganization(page: Page, which: 'first' | 'second') {
  const organization = data().records[which];
  await page.getByRole('combobox', { name: 'Organization workspace', exact: true }).click();
  await page.locator('[data-search-select-menu] input').fill(organization.organization_name);
  await page.getByRole('option', { name: organization.organization_name, exact: true }).click();
  await expect(page).toHaveURL(new RegExp(`/organizations/${organization.organization_id}/overview$`));
}
async function ask(page: Page, question: string) {
  const current = dialog(page);
  await current.getByLabel('Your question').fill(question);
  const response = page.waitForResponse(
    (value) => value.url().endsWith('/preview') && value.request().method() === 'POST',
    { timeout: 170000 },
  );
  await current.getByRole('button', { name: 'Send', exact: true }).click();
  const answer = await response;
  expect(answer.status()).toBe(200);
  await expect(current.getByText('From your organization’s website', { exact: true })).toBeVisible();
  return answer;
}

test('default website assistant uses selected organization and clears chat when switching', async ({
  page,
}, info) => {
  test.setTimeout(300000);
  await login(page);
  await expect(launcher(page)).toBeVisible();
  const launcherBox = await launcher(page).boundingBox();
  const viewport = page.viewportSize()!;
  const rightGap = viewport.width - launcherBox!.x - launcherBox!.width;
  const bottomGap = viewport.height - launcherBox!.y - launcherBox!.height;
  expect(rightGap).toBeGreaterThanOrEqual(19);
  expect(rightGap).toBeCloseTo(bottomGap, 1);
  await expect(launcher(page)).toContainText('AI Assistant');
  await launcher(page).click();
  await expect(dialog(page).getByRole('link', { name: 'Choose organization' })).toBeVisible();
  await expect(dialog(page).getByLabel('Your question')).toBeDisabled();
  await selectOrganization(page, 'first');
  await expect(dialog(page)).toHaveCount(0);
  await launcher(page).click();
  expect(await page.locator('body').innerText()).not.toMatch(/\bchatbots?\b/i);
  const evidence = resolve(root, 'deployments/shared/website-only-browser-evidence');
  mkdirSync(evidence, { recursive: true });
  for (const theme of ['light', 'dark']) {
    await page.evaluate((value) => {
      document.documentElement.dataset.theme = value;
      window.scrollTo(0, 0);
    }, theme);
    await expect(dialog(page).getByRole('heading', { name: 'How can I help?' })).toBeVisible();
    await page.screenshot({
      path: resolve(evidence, `${info.project.name}-${theme}-welcome.png`),
      fullPage: true,
      animations: 'disabled',
    });
  }
  const first = await ask(page, 'When is demo support available?');
  expect(first.url()).toContain(`/organizations/${data().records.first.organization_id}/`);
  await expect(dialog(page).getByRole('log')).toContainText('Monday to Friday');
  await expect(dialog(page).getByRole('log')).not.toContainText('invoice approvals');
  for (const theme of ['light', 'dark']) {
    await page.evaluate((value) => {
      document.documentElement.dataset.theme = value;
      window.scrollTo(0, 0);
    }, theme);
    const box = await dialog(page).boundingBox();
    expect(box).not.toBeNull();
    expect(box!.x).toBeGreaterThanOrEqual(0);
    expect(box!.x + box!.width).toBeLessThanOrEqual(page.viewportSize()!.width + 1);
    expect(box!.y).toBeGreaterThanOrEqual(0);
    await page.screenshot({
      path: resolve(evidence, `${info.project.name}-${theme}-assistant.png`),
      fullPage: true,
      animations: 'disabled',
    });
  }
  await selectOrganization(page, 'second');
  await expect(dialog(page)).toHaveCount(0);
  await launcher(page).click();
  await expect(dialog(page).getByRole('log')).not.toContainText('Monday to Friday');
  const second = await ask(page, 'When does the second organization handle invoice approvals?');
  expect(second.url()).toContain(`/organizations/${data().records.second.organization_id}/`);
  await expect(dialog(page).getByRole('log')).toContainText('Tuesday');
  await expect(dialog(page).getByRole('log')).not.toContainText('Monday to Friday');
  await dialog(page).getByRole('button', { name: 'Reset conversation' }).click();
  await expect(dialog(page).getByRole('heading', { name: 'How can I help?' })).toBeVisible();
  await expect(dialog(page).getByRole('log')).not.toContainText('Tuesday');
  await dialog(page).getByRole('button', { name: 'Close assistant' }).click();
  await expect(launcher(page)).toBeFocused();
});

test('late answer from previous organization cannot enter the next organization chat', async ({ page }) => {
  await login(page);
  await selectOrganization(page, 'first');
  let release!: () => void;
  let observed!: () => void;
  const pending = new Promise<void>((resolve) => {
    release = resolve;
  });
  const started = new Promise<void>((resolve) => {
    observed = resolve;
  });
  await page.route(
    `**/organizations/${data().records.first.organization_id}/chatbots/*/preview`,
    async (route) => {
      observed();
      await pending;
      try {
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({ message: 'PREVIOUS_ORGANIZATION_RESPONSE_SENTINEL', evidence: true }),
        });
      } catch {
        /* Navigation intentionally aborts this request. */
      }
    },
  );
  await launcher(page).click();
  await dialog(page).getByLabel('Your question').fill('Delayed request');
  await dialog(page).getByRole('button', { name: 'Send', exact: true }).click();
  await started;
  await selectOrganization(page, 'second');
  release();
  await launcher(page).click();
  await expect(dialog(page).getByRole('log')).not.toContainText('PREVIOUS_ORGANIZATION_RESPONSE_SENTINEL');
  await expect(dialog(page).getByRole('log')).not.toContainText('Delayed request');
});

test('restricted members get setup state without private answers', async ({ page }) => {
  await login(page, 'reader');
  await selectOrganization(page, 'first');
  await launcher(page).click();
  await expect(dialog(page).getByLabel('Your question')).toBeDisabled();
  await expect(dialog(page)).toContainText(
    'Your role or subscription does not currently allow private website answers',
  );
});

test('AI Assistant reference design and launcher position across six widths', async ({ page }, info) => {
  test.skip(
    info.project.name !== 'desktop',
    'This check explicitly resizes across desktop and phone widths.',
  );
  test.setTimeout(120000);
  await login(page);
  await selectOrganization(page, 'first');
  await launcher(page).click();
  const evidence = resolve(root, 'deployments/shared/website-only-browser-evidence');
  mkdirSync(evidence, { recursive: true });
  for (const width of [1920, 1440, 1280, 1024, 768, 390]) {
    await page.setViewportSize({ width, height: 900 });
    for (const theme of ['light', 'dark']) {
      const switcher = page.getByRole('button', { name: `Switch to ${theme} theme`, exact: true });
      if (await switcher.count()) await switcher.click();
      await page.evaluate(() => window.scrollTo(0, 0));
      await expect(dialog(page).getByRole('heading', { name: 'How can I help?', exact: true })).toBeVisible();
      await expect(dialog(page)).toHaveCSS(
        'background-color',
        theme === 'light' ? 'rgb(255, 255, 255)' : 'rgb(24, 35, 53)',
      );
      const toggle = (await launcher(page).boundingBox())!;
      expect(width - toggle.x - toggle.width).toBeGreaterThanOrEqual(19);
      expect(width - toggle.x - toggle.width).toBeCloseTo(900 - toggle.y - toggle.height, 1);
      await page.mouse.move(0, 0);
      await expect(launcher(page)).toHaveCSS(
        'background-color',
        theme === 'light' ? 'rgb(255, 255, 255)' : 'rgb(24, 35, 53)',
      );
      await expect(launcher(page)).toContainText('AI Assistant');
      await expect(dialog(page).locator('.io-brand strong')).toHaveText('AI Assistant');
      await expect(dialog(page).locator('.io-brand small')).toHaveText('iTechOrbit Cloud');
      const panel = (await dialog(page).boundingBox())!;
      expect(panel.x).toBeGreaterThanOrEqual(0);
      expect(panel.x + panel.width).toBeLessThanOrEqual(width + 1);
      expect(panel.y).toBeGreaterThanOrEqual(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
      await page.screenshot({
        path: resolve(evidence, `${width}-${theme}-reference-layout.png`),
        fullPage: true,
        animations: 'disabled',
      });
    }
  }
});

test('AI Assistant title and iTechOrbit Cloud branding stay fixed across organizations', async ({ page }) => {
  await login(page);
  await launcher(page).click();
  await expect(launcher(page)).toHaveText('AI Assistant');
  await expect(dialog(page).locator('.io-brand strong')).toHaveText('AI Assistant');
  await expect(dialog(page).locator('.io-brand small')).toHaveText('iTechOrbit Cloud');
  for (const which of ['first', 'second'] as const) {
    await selectOrganization(page, which);
    await launcher(page).click();
    await expect(launcher(page)).toHaveText('AI Assistant');
    await expect(dialog(page).locator('.io-brand strong')).toHaveText('AI Assistant');
    await expect(dialog(page).locator('.io-brand small')).toHaveText('iTechOrbit Cloud');
  }
});
