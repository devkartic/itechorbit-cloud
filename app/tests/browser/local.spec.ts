import { test, expect, Page } from '@playwright/test';
import { readFileSync, writeFileSync, chmodSync, mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { createHmac, randomBytes } from 'node:crypto';
const root = resolve(process.cwd(), '../../..');
const path = resolve(
  root,
  process.env.CLOUD_BROWSER_ACCOUNTS || 'deployments/shared/local-demo-accounts.json',
);
const loginTimePath = resolve(root, 'deployments/shared/browser-login-time');
interface Account {
  email: string;
  password: string;
  login_email?: string;
  authenticator_secret?: string;
  recovery_codes?: string[];
}
interface Demo {
  organization_id: string;
  organization_name?: string;
  foreign_organization_id?: string;
  purchase_organization_id?: string;
  test_plan_id?: string;
  test_plan_name?: string;
  accounts: Account[];
}
function demo(): Demo {
  return JSON.parse(readFileSync(path, 'utf8'));
}
function otp(secret: string): string {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const char of secret.toUpperCase().replaceAll('=', ''))
    bits += alphabet.indexOf(char).toString(2).padStart(5, '0');
  const key = Buffer.from((bits.match(/.{8}/g) || []).map((v) => parseInt(v, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const hash = createHmac('sha1', key).update(counter).digest();
  const offset = hash[hash.length - 1] & 15;
  return ((hash.readUInt32BE(offset) & 0x7fffffff) % 1000000).toString().padStart(6, '0');
}
const pageLoadState = new WeakMap<
  Page,
  { assetLimited: boolean; roleRedirect?: string; confirmationRedirect?: string; rateLimitedGet?: string }
>();
test.beforeEach(async ({ page }) => {
  const state = {
    assetLimited: false,
    roleRedirect: undefined as string | undefined,
    confirmationRedirect: undefined as string | undefined,
    authenticationRedirect: undefined as string | undefined,
    rateLimitedGet: undefined as string | undefined,
  };
  pageLoadState.set(page, state);
  page.on('response', (response) => {
    const url = new URL(response.url());
    const path = url.pathname;
    if (
      response.request().method() === 'POST' &&
      ['/login', '/two-factor-challenge'].includes(path) &&
      [302, 303].includes(response.status())
    )
      state.authenticationRedirect = response.headers()['location'];
    if (response.request().method() === 'GET' && response.status() === 429 && !path.startsWith('/build/'))
      state.rateLimitedGet = url.pathname + url.search;
    if (
      response.request().method() === 'POST' &&
      path === '/user/confirm-password' &&
      [302, 303].includes(response.status())
    )
      state.confirmationRedirect = response.headers()['location'];
    if (response.status() === 429 && path.startsWith('/build/')) state.assetLimited = true;
    if (
      response.request().method() === 'POST' &&
      path.endsWith('/access/role-details') &&
      [302, 303].includes(response.status())
    )
      state.roleRedirect = response.headers()['location'];
  });
});
async function recoverAuthenticationGet(page: Page) {
  const state = pageLoadState.get(page);
  if (!state?.authenticationRedirect) return false;
  const target = new URL(state.authenticationRedirect, page.url());
  if (
    target.origin !== new URL(page.url()).origin ||
    !['/dashboard', '/two-factor-challenge'].includes(target.pathname) ||
    state.rateLimitedGet !== target.pathname + target.search
  )
    return false;
  // Authentication POST succeeded; only retry its confirmed, observed 429 GET destination.
  state.rateLimitedGet = undefined;
  await navigate(page, target.pathname + target.search);
  return true;
}
async function expectConfirmedRoleEditor(page: Page) {
  const heading = page.getByRole('heading', { name: 'Create · Roles', exact: true });
  try {
    await expect(heading).toBeVisible();
  } catch (error) {
    const state = pageLoadState.get(page);
    if (!state?.confirmationRedirect) throw error;
    const target = new URL(state.confirmationRedirect, page.url());
    if (
      target.origin !== new URL(page.url()).origin ||
      !/^\/organizations\/[a-z0-9]+\/manage\/roles\/create$/i.test(target.pathname) ||
      state.rateLimitedGet !== target.pathname + target.search
    )
      throw error;
    // Password confirmation already succeeded. Reload only its observed rate-limited GET destination.
    await navigate(page, target.pathname + target.search);
    await expect(heading).toBeVisible();
  }
}
async function expectRolesList(page: Page) {
  try {
    await expect(page).toHaveURL(/\/manage\/roles(?:\?|$)/);
  } catch (error) {
    const state = pageLoadState.get(page);
    if (!state?.assetLimited || !state.roleRedirect) throw error;
    const target = new URL(state.roleRedirect, page.url());
    if (target.origin !== new URL(page.url()).origin || !target.pathname.endsWith('/manage/roles'))
      throw error;
    state.assetLimited = false;
    // The POST already succeeded. Recover the rendered destination using a GET, never a repeated save.
    await navigate(page, target.pathname + target.search);
    await expect(page).toHaveURL(/\/manage\/roles(?:\?|$)/);
  }
}
async function navigate(page: Page, url: string) {
  for (let attempt = 0; attempt < 5; attempt++) {
    let assetLimited = false;
    let retryDelay = 1100;
    const observe = (response: import('@playwright/test').Response) => {
      if (response.status() === 429 && new URL(response.url()).pathname.startsWith('/build/'))
        assetLimited = true;
    };
    page.on('response', observe);
    try {
      const response = await page.goto(url);
      if (response?.status() === 429) {
        const seconds = Number(response.headers()['retry-after']);
        if (Number.isFinite(seconds) && seconds > 0) retryDelay = Math.min(60000, seconds * 1000 + 250);
      }
      if (response?.status() !== 429) {
        if (response?.status() === 200 && (await page.locator('#app').count())) {
          try {
            await page.waitForFunction(
              () => (document.getElementById('app')?.childElementCount || 0) > 0,
              undefined,
              { timeout: 5000 },
            );
          } catch (error) {
            // Rapid fixture navigation can exhaust the shared ingress burst on a JS asset.
            // Retry only a read-only GET with an observed asset 429, never a mutation or an unknown failure.
            if (!assetLimited) throw error;
          }
        }
        if (!assetLimited) return response;
      }
    } finally {
      page.off('response', observe);
    }
    await page.waitForTimeout(retryDelay);
  }
  throw new Error('Local request rate limit remained active during browser verification');
}
async function ensureAuthenticationBudget(page: Page, needed = 15) {
  const response = await page.request.get('/user/confirmed-password-status', {
    headers: { Accept: 'application/json' },
  });
  const remaining = Number(response.headers()['x-ratelimit-remaining']);
  if (response.status() === 429) {
    const seconds = Number(response.headers()['retry-after']);
    await page.waitForTimeout(
      Number.isFinite(seconds) && seconds > 0 ? Math.min(60000, seconds * 1000 + 250) : 60000,
    );
  } else if (response.ok() && Number.isFinite(remaining) && remaining < needed) {
    // Keep the real server limit intact; wait for a fresh window before a rapid synthetic MFA lifecycle.
    await page.waitForTimeout(60000);
  }
}
async function passwordLogin(page: Page, account: Account) {
  // All browser projects share the local authentication IP limit. Workers are serial,
  // but project changes start a fresh worker, so retain only the last login timestamp.
  let lastLogin = 0;
  try {
    lastLogin = Number(readFileSync(loginTimePath, 'utf8'));
  } catch {
    // The first browser run has no pacing record.
  }
  const remaining = Math.min(20000, Math.max(0, 20000 - (Date.now() - lastLogin)));
  if (remaining > 0) await page.waitForTimeout(remaining);
  writeFileSync(loginTimePath, String(Date.now()), { mode: 0o600 });
  const response = await navigate(page, '/login');
  expect(response?.status()).toBe(200);
  const remainingBudget = Number(response?.headers()['x-ratelimit-remaining']);
  if (Number.isFinite(remainingBudget) && remainingBudget < 6) await page.waitForTimeout(60000);
  await expect(page.getByLabel('Email address', { exact: true })).toBeVisible({ timeout: 20000 });
  await page.getByLabel('Email address', { exact: true }).fill(account.login_email || account.email);
  await page.getByLabel('Password', { exact: true }).fill(account.password);
  await page.getByRole('button', { name: 'Sign in to your workspace' }).click();
  try {
    await page.waitForURL(/dashboard|two-factor-challenge/, { timeout: 10000 });
  } catch (error) {
    if (!(await recoverAuthenticationGet(page))) throw error;
  }
}
async function login(page: Page, account: Account) {
  await passwordLogin(page, account);
  await verifyChallenge(page, account);
}
async function verifyChallenge(page: Page, account: Account) {
  if (page.url().includes('two-factor-challenge')) {
    if (!account.authenticator_secret) throw new Error('Demo authenticator setup is missing');
    for (let attempt = 0; attempt < 2; attempt++) {
      await page.getByLabel('Authenticator code').fill(otp(account.authenticator_secret));
      await page.getByRole('button', { name: 'Verify', exact: true }).click();
      await expect
        .poll(
          async () =>
            page.url().endsWith('/dashboard') ||
            (await page
              .getByLabel('Authenticator code')
              .inputValue()
              .catch(() => null)) === '',
        )
        .toBeTruthy();
      if (!page.url().endsWith('/dashboard')) await recoverAuthenticationGet(page);
      if (page.url().endsWith('/dashboard')) return;
      // Fortify rejects reuse within a TOTP window, including across browser projects.
      if (attempt === 0) await page.waitForTimeout(30000 - (Date.now() % 30000) + 1000);
    }
    throw new Error('Synthetic authenticator challenge failed with a fresh code.');
  }
}
test('two-factor challenge layout, recovery errors and keyboard switching', async ({ page }, info) => {
  test.setTimeout(120000);
  const account = demo().accounts.find((a) => a.email === 'super-admin@cloud.test')!;
  await passwordLogin(page, account);
  await expect(page).toHaveURL(/two-factor-challenge/);
  await expect(page.getByLabel('Authenticator code')).toBeFocused();
  const dir = resolve(root, 'deployments/shared/browser-results');
  mkdirSync(dir, { recursive: true });
  for (const recovery of [false, true]) {
    if (recovery) {
      const toggle = page.getByRole('button', { name: 'Use recovery code', exact: true });
      await toggle.focus();
      await page.keyboard.press('Enter');
      await expect(page.getByLabel('Recovery code', { exact: true })).toBeFocused();
    }
    const widths = info.project.name === 'desktop' ? [390, 768, 1024, 1280, 1440, 2560] : [390];
    for (const width of widths) {
      await page.setViewportSize({ width, height: 900 });
      await noOverflow(page);
      const verify = page.getByRole('button', { name: 'Verify', exact: true });
      const toggle = page.getByRole('button', {
        name: recovery ? 'Use authenticator' : 'Use recovery code',
        exact: true,
      });
      const primary = await verify.boundingBox();
      const secondary = await toggle.boundingBox();
      expect(secondary!.y - (primary!.y + primary!.height)).toBeGreaterThanOrEqual(24);
      await page.screenshot({
        path: resolve(
          dir,
          `challenge-${info.project.name}-${recovery ? 'recovery' : 'authenticator'}-${width}.png`,
        ),
        fullPage: true,
      });
    }
  }
  const recoveryInput = page.getByLabel('Recovery code', { exact: true });
  await recoveryInput.fill('invalid-synthetic-recovery-code');
  await page.getByRole('button', { name: 'Verify', exact: true }).click();
  await expect(page.getByRole('alert')).toContainText('recovery code was invalid');
  await expect(recoveryInput).toHaveAttribute('aria-invalid', 'true');
  await expect(recoveryInput).toBeFocused();
  const toggle = page.getByRole('button', { name: 'Use authenticator', exact: true });
  await toggle.focus();
  await page.keyboard.press('Enter');
  const authenticator = page.getByLabel('Authenticator code');
  await expect(authenticator).toBeFocused();
  await expect(authenticator).toHaveValue('');
  await expect(authenticator).toHaveAttribute('aria-invalid', 'false');
  await expect(page.getByRole('alert')).toHaveCount(0);
  await verifyChallenge(page, account);
  await expect(page).toHaveURL(/dashboard/);
});
async function confirm(page: Page, account: Account) {
  await navigate(page, '/user/confirm-password');
  await page.getByLabel('Current password').fill(account.password);
  await page.getByRole('button', { name: 'Confirm password', exact: true }).click();
  await page.waitForURL((url) => !url.pathname.includes('confirm-password'));
}
async function noOverflow(page: Page) {
  const width = page.viewportSize()!.width;
  const measured = await page.evaluate(() => document.documentElement.scrollWidth);
  const details =
    measured > width + 2
      ? await page.evaluate(() =>
          [...document.querySelectorAll<HTMLElement>('*')]
            .filter((element) => element.getBoundingClientRect().right > window.innerWidth + 2)
            .slice(0, 25)
            .map((element) => ({
              tag: element.tagName,
              class: element.className,
              right: element.getBoundingClientRect().right,
              width: element.getBoundingClientRect().width,
              position: getComputedStyle(element).position,
              clip: getComputedStyle(element).clipPath,
              overflow: getComputedStyle(element).overflow,
              parent: element.parentElement?.className,
            })),
        )
      : [];
  expect(measured, `${page.url()} at ${width}px ${JSON.stringify(details)}`).toBeLessThanOrEqual(width + 2);
}
async function responsiveScreens(page: Page, screens: string[], name: string) {
  const dir = resolve(root, 'deployments/shared/browser-results');
  mkdirSync(dir, { recursive: true });
  for (const [index, url] of screens.entries()) {
    const response = await navigate(page, url);
    expect(response?.status(), url).toBe(200);
    await expect(page.locator('h1')).toBeVisible();
    for (const width of [390, 768, 1024, 1280, 1440, 2560]) {
      await page.setViewportSize({ width, height: 900 });
      await noOverflow(page);
      const geometry = await page.evaluate(() => {
        const main = document.querySelector<HTMLElement>('main')!;
        const footer = document.querySelector<HTMLElement>('.workspace-footer-inner')!;
        const gutter = parseFloat(getComputedStyle(main).paddingLeft);
        return {
          gutter,
          headerHeight: document.querySelector('.topbar')!.getBoundingClientRect().height,
          switchRight: document.querySelector('.topbar .workspace-switch')!.getBoundingClientRect().right,
          themeRight: document.querySelector('.theme-button')!.getBoundingClientRect().right,
          switchLeft: document.querySelector('.topbar .workspace-switch')!.getBoundingClientRect().left,
          panelGaps: [...main.querySelectorAll<HTMLElement>(':scope > .panel + .panel')].map(
            (panel) =>
              panel.getBoundingClientRect().top -
              panel.previousElementSibling!.getBoundingClientRect().bottom,
          ),
          footerOffset:
            main.getBoundingClientRect().left +
            gutter -
            (footer.getBoundingClientRect().left + parseFloat(getComputedStyle(footer).paddingLeft)),
        };
      });
      expect(geometry.headerHeight, `${url} header height at ${width}px`).toBe(width <= 850 ? 68 : 76);
      expect(geometry.switchLeft).toBeGreaterThanOrEqual(geometry.themeRight);
      expect(geometry.switchRight).toBeLessThanOrEqual(width);
      expect(geometry.gutter, `${url} at ${width}px`).toBe(width >= 1024 ? 25 : width > 540 ? 24 : 16);
      expect(Math.abs(geometry.footerOffset), `${url} footer at ${width}px`).toBeLessThan(1);
      for (const gap of geometry.panelGaps)
        expect(gap, `${url} panel gap at ${width}px`).toBeGreaterThanOrEqual(24);
      await page.screenshot({ path: resolve(dir, `${name}-${index}-${width}.png`), fullPage: true });
    }
  }
}
test('customer billing, branding, role matrix and responsive navigation', async ({ page }, info) => {
  const data = demo();
  const owner = data.accounts.find((a) => a.email === 'owner@cloud.test')!;
  await login(page, owner);
  await navigate(page, `/organizations/${data.organization_id}/billing`);
  await expect(page.getByRole('heading', { name: 'Your subscription. Clear terms.' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Response usage' })).toBeVisible();
  await noOverflow(page);
  await navigate(page, `/organizations/${data.organization_id}/branding`);
  await page.getByRole('button', { name: 'Save branding' }).click();
  await expect(page.getByText('Organization branding updated.', { exact: true })).toBeVisible();
  await confirm(page, owner);
  await navigate(page, `/organizations/${data.organization_id}/access`);
  await page.getByRole('button', { name: 'Roles', exact: true }).click();
  await page.getByRole('link', { name: 'Create new', exact: true }).click();
  await noOverflow(page);
  const key = 'browser_' + randomBytes(3).toString('hex');
  await page.getByLabel('Role name', { exact: true }).fill('Local browser acceptance');
  await page.getByLabel('Stable key').fill(key);
  await page
    .getByLabel('Description', { exact: true })
    .fill('Synthetic role created by local browser acceptance.');
  await expect(page.getByRole('checkbox')).toHaveCount(0);
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(
    page.getByText('Role details saved. Configure permissions on the Access page.', { exact: true }),
  ).toBeVisible();
  await navigate(page, `/organizations/${data.organization_id}/ownership`);
  await expect(page.getByRole('heading', { name: 'Transfer ownership', exact: true })).toBeVisible();
  await navigate(page, '/notifications');
  await expect(page.getByRole('heading', { name: 'Notifications', exact: true })).toBeVisible();
  await noOverflow(page);
  if (info.project.name === 'mobile') {
    const toggle = page.getByRole('button', { name: 'Toggle navigation' });
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(page.getByRole('searchbox', { name: 'Find a page' })).toBeFocused();
    await expect(page.locator('.workspace-content')).toHaveAttribute('inert', '');
    const close = page.getByRole('dialog').getByRole('button', { name: 'Close navigation' });
    await close.focus();
    await page.keyboard.press('Shift+Tab');
    await expect(page.getByRole('dialog').getByRole('link').last()).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(close).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(toggle).toBeFocused();
  }
  const response = await navigate(page, '/administration/product-access');
  expect(response?.status()).toBe(403);
});
test('customer screens preserve gutters and footer alignment at six widths', async ({ page }, info) => {
  test.skip(info.project.name !== 'desktop', 'Widths are explicitly exercised in the desktop project.');
  test.setTimeout(180000);
  const data = demo();
  await login(
    page,
    data.accounts.find((a) => a.email === 'owner@cloud.test')!,
  );
  await responsiveScreens(
    page,
    [
      `/organizations/${data.organization_id}/billing`,
      `/organizations/${data.organization_id}/branding`,
      `/organizations/${data.organization_id}/access`,
      `/organizations/${data.organization_id}/ownership`,
      '/notifications',
    ],
    'customer',
  );
});
test('administrator screens preserve gutters and footer alignment at six widths', async ({ page }, info) => {
  test.skip(info.project.name !== 'desktop', 'Widths are explicitly exercised in the desktop project.');
  test.setTimeout(180000);
  const data = demo();
  await login(
    page,
    data.accounts.find((a) => a.email === 'super-admin@cloud.test')!,
  );
  await responsiveScreens(
    page,
    [
      '/administration',
      '/administration/access',
      '/administration/commerce',
      '/administration/product-access',
      '/administration/promotions',
      '/administration/registration-requests',
      '/administration/usage',
      '/administration/notifications',
    ],
    'administrator',
  );
});
test('super admin MFA and complete management screens', async ({ page }, info) => {
  const data = demo();
  const admin = data.accounts.find((a) => a.email === 'super-admin@cloud.test')!;
  await login(page, admin);
  await navigate(page, '/administration');
  if (page.url().includes('/settings/security')) {
    await confirm(page, admin);
    await navigate(page, '/settings/security');
    await page.getByRole('button', { name: 'Set up authenticator' }).click();
    await expect(page.getByAltText('Authenticator enrollment QR code')).toBeVisible();
    const response = await page.request.get('/user/two-factor-secret-key', {
      headers: { Accept: 'application/json' },
    });
    if (!response.ok()) throw new Error('Demo authenticator enrollment failed');
    const payload = await response.json();
    if (typeof payload.secretKey !== 'string') throw new Error('Missing demo authenticator secret');
    admin.authenticator_secret = payload.secretKey;
    await page.getByLabel('Authenticator code').fill(otp(payload.secretKey));
    await page.getByRole('button', { name: 'Confirm enrollment' }).click();
    await expect(page.getByRole('heading', { name: 'Save your recovery codes privately' })).toBeVisible();
    admin.recovery_codes = await page.locator('li code').allTextContents();
    writeFileSync(path, JSON.stringify(data, null, 2) + '\n', { mode: 0o600 });
    chmodSync(path, 0o600);
  }
  for (const [url, title] of [
    ['/administration', 'Cloud administration'],
    ['/administration/access', 'Roles'],
    ['/administration/commerce', 'Plans, purchases & approvals.'],
    ['/administration/product-access', 'Trials & entitlements'],
    ['/administration/promotions', 'Promotions'],
    ['/administration/registration-requests', 'Organization registration'],
    ['/administration/usage', 'Usage'],
    ['/administration/notifications', 'Notifications'],
  ]) {
    const response = await navigate(page, url);
    expect(response?.status(), url).toBe(200);
    await expect(page.locator('h1')).toBeVisible();
    expect(await page.locator('main').innerText()).not.toContain('Internal Server Error');
    await noOverflow(page);
  }
  await navigate(page, '/dashboard');
  const dir = resolve(root, 'deployments/shared/browser-results');
  mkdirSync(dir, { recursive: true });
  await page.screenshot({ path: resolve(dir, `cloud-${info.project.name}.png`), fullPage: true });
});

test('organized customer navigation, filters and focused role editor', async ({ page }, info) => {
  test.setTimeout(240000);
  const data = demo();
  const owner = data.accounts.find((a) => a.email === 'owner@cloud.test')!;
  await login(page, owner);
  const base = `/organizations/${data.organization_id}/manage`;
  await navigate(page, `${base}/users?search=owner`);
  await expect(page.getByRole('heading', { name: 'Users', exact: true, level: 1 })).toBeVisible();
  await expect(page.getByLabel('Search', { exact: true })).toHaveValue('owner');
  await page.getByLabel('Search', { exact: true }).fill('staff');
  await page.getByRole('button', { name: 'Apply filters', exact: true }).click();
  await expect(page).toHaveURL(/search=staff/);
  await expect(page.locator('tbody')).toContainText(
    data.accounts.find((account) => account.email === 'staff@cloud.test')?.login_email || 'staff@cloud.test',
  );
  await expect(page.locator('tbody')).not.toContainText(
    data.accounts.find((account) => account.email === 'owner@cloud.test')?.login_email || 'owner@cloud.test',
  );
  await page.reload();
  await expect(page.getByLabel('Search', { exact: true })).toHaveValue('staff');
  await page.goBack();
  await expect(page.getByLabel('Search', { exact: true })).toHaveValue('owner');
  await navigate(page, `${base}/roles?search=Managed`);
  await page.getByRole('link', { name: 'Create new', exact: true }).click();
  await expect(page).toHaveURL(/user\/confirm-password/);
  await page.getByLabel('Current password').fill(owner.password);
  await page.getByRole('button', { name: 'Confirm password', exact: true }).click();
  await expectConfirmedRoleEditor(page);
  const key = 'managed_' + randomBytes(3).toString('hex');
  await page.getByLabel('Role name', { exact: true }).fill('Managed browser acceptance');
  await page.getByLabel('Stable key', { exact: true }).fill(key);
  await expect(page.getByRole('checkbox')).toHaveCount(0);
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(page).toHaveURL(new RegExp(`/manage/roles\\?search=Managed`));
  await expect(page.locator('tbody')).toContainText(key);
  await navigate(page, '/manage/organizations');
  await page.getByRole('combobox', { name: 'Organization workspace', exact: true }).click();
  await page.locator('[data-search-select-menu] input').fill(data.organization_name || 'Local Demo');
  await page
    .getByRole('option', { name: data.organization_name || 'Local Demo Organization', exact: true })
    .click();
  await expect(page).toHaveURL(new RegExp(`/organizations/${data.organization_id}/overview`));
  if (info.project.name === 'mobile') await page.getByRole('button', { name: 'Toggle navigation' }).click();
  await page.getByRole('searchbox', { name: 'Find a page' }).fill('Security');
  await expect(page.getByRole('link', { name: 'Security', exact: true })).toBeVisible();
  await page.getByRole('link', { name: 'Security', exact: true }).click();
  await expect(page).toHaveURL(/settings\/security/);
  const denied = await navigate(page, '/administration/manage/users');
  expect(denied?.status()).toBe(403);
  if (info.project.name === 'desktop')
    await responsiveScreens(
      page,
      [
        `/organizations/${data.organization_id}/overview`,
        ...[
          'users',
          'roles',
          'invitations',
          'websites',
          'chatbots',
          'knowledge',
          'conversations',
          'keys',
          'purchases',
          'usage',
          'ownership',
          'support',
        ].map((resource) => `${base}/${resource}`),
        `${base}/roles/create`,
        `${base}/access`,
        `${base}/knowledge/create`,
      ],
      'organized-customer',
    );
});

test('organized administrator lists, sorting and plan editor return context', async ({ page }, info) => {
  test.setTimeout(240000);
  const data = demo();
  await login(
    page,
    data.accounts.find((a) => a.email === 'super-admin@cloud.test')!,
  );
  const base = '/administration/manage';
  await navigate(page, `${base}/plans?search=Standard`);
  await expect(page.locator('nav[aria-label="Workspace navigation"] a[aria-current="page"]')).toHaveAttribute(
    'href',
    `${base}/plans`,
  );
  const row = page.getByRole('row').filter({ hasText: 'Standard' });
  await row.getByRole('link', { name: /^Edit ·/ }).click();
  await expect(page).toHaveURL(/user\/confirm-password/);
  await page
    .getByLabel('Current password')
    .fill(data.accounts.find((a) => a.email === 'super-admin@cloud.test')!.password);
  await page.getByRole('button', { name: 'Confirm password', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Edit plan · Standard', exact: true })).toBeVisible();
  await expect(page.getByLabel('Record details')).toContainText('AI Assistant');
  await expect(page.getByLabel('Record details')).toContainText('standard');
  await expect(page.getByRole('link', { name: 'Back to plans', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Publish updated terms', exact: true })).toBeVisible();
  const price = page.getByLabel('Monthly price', { exact: true });
  await expect(price).toHaveAttribute('step', '0.01');
  await price.fill('100.5');
  await page.getByLabel('Currency', { exact: true }).focus();
  await expect(price).toHaveValue('100.50');
  await expect(page.getByLabel('Monthly responses', { exact: true })).toHaveValue('1000');
  await page.getByRole('link', { name: 'Cancel', exact: true }).click();
  await expect(page).toHaveURL(/manage\/plans\?search=Standard/);
  await page.getByRole('button', { name: 'Plan', exact: true }).click();
  await expect(page).toHaveURL(/sort=name/);
  await navigate(page, `${base}/roles/create`);
  await expectConfirmedRoleEditor(page);
  if (info.project.name === 'desktop')
    await responsiveScreens(
      page,
      [
        ...[
          'organizations',
          'users',
          'roles',
          'invitations',
          'audit',
          'registration',
          'plans',
          'purchases',
          'subscriptions',
          'grants',
          'trials',
          'overrides',
          'promotions',
          'usage',
          'notifications',
        ].map((resource) => `${base}/${resource}`),
        `${base}/promotions/create`,
        `${base}/grants/create`,
        `${base}/roles/create`,
      ],
      'organized-administrator',
    );
});

test('professional controls, customer themes, visible icons and security spacing', async ({ page }, info) => {
  test.setTimeout(240000);
  const data = demo();
  const owner = data.accounts.find((a) => a.email === 'owner@cloud.test')!;
  await login(page, owner);
  const base = `/organizations/${data.organization_id}/manage`;
  await navigate(page, `${base}/users`);
  await expect(page.locator('.sidebar .workspace-switch')).toHaveCount(0);
  const compactAction = page.locator('tbody .action-icon').first();
  const actionSize = await compactAction.boundingBox();
  expect(actionSize!.width).toBe(info.project.name === 'mobile' ? 32 : 28);
  expect(actionSize!.height).toBe(info.project.name === 'mobile' ? 32 : 28);
  const role = page.getByRole('combobox', { name: 'Role', exact: true });
  await role.focus();
  await page.keyboard.press('ArrowDown');
  await expect(page.locator('[data-search-select-menu] input')).toBeFocused();
  await page.locator('[data-search-select-menu] input').fill('no-such-role');
  await expect(page.getByText('No matching options', { exact: true })).toBeVisible();
  await page.screenshot({
    path: resolve(root, 'deployments/shared/browser-results', `searchable-select-${info.project.name}.png`),
    fullPage: true,
  });
  await page.keyboard.press('Escape');
  await expect(role).toBeFocused();
  await role.click();
  await page.locator('[data-search-select-menu] input').fill('Organization owner');
  await page.keyboard.press('Enter');
  await page.getByRole('button', { name: 'Apply filters', exact: true }).click();
  await expect(page.locator('tbody')).toContainText(
    data.accounts.find((account) => account.email === 'owner@cloud.test')?.login_email || 'owner@cloud.test',
  );
  await expect(page.locator('tbody')).not.toContainText(
    data.accounts.find((account) => account.email === 'staff@cloud.test')?.login_email || 'staff@cloud.test',
  );
  const size = page.getByRole('combobox', { name: 'Rows per page', exact: true });
  await size.click();
  await page.getByRole('option', { name: '50', exact: true }).click();
  await page.getByRole('button', { name: 'Apply filters', exact: true }).click();
  await expect(page).toHaveURL(/per_page=50/);
  await expect(page.locator('tbody details')).toHaveCount(0);
  await expect(page.locator('tbody').getByRole('link', { name: /^View ·/ })).toBeVisible();
  await confirm(page, owner);
  await navigate(page, `${base}/roles/create`);
  const roleKey = 'refined_' + randomBytes(3).toString('hex');
  const acceptanceName = `Refined ${roleKey}`;
  await page.getByLabel('Role name', { exact: true }).fill(acceptanceName);
  await page.getByLabel('Stable key', { exact: true }).fill(roleKey);
  await expect(page.getByRole('checkbox')).toHaveCount(0);
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expectRolesList(page);
  await navigate(page, `${base}/roles?search=${encodeURIComponent(acceptanceName)}&state=active`);
  const first = page.locator('tbody tr').first();
  await expect(first.getByRole('link', { name: /^Edit ·/ })).toBeVisible();
  const archive = first.getByRole('button', { name: /^Archive role ·/ });
  await expect(archive).toBeVisible();
  page.once('dialog', (dialog) => dialog.dismiss());
  await archive.click();
  await expect(archive).toBeVisible();
  await navigate(page, `${base}/roles?search=${encodeURIComponent(acceptanceName)}&state=active`);
  const archiveTarget = page.locator('tbody tr').first();
  page.once('dialog', (dialog) => dialog.accept());
  await archiveTarget.getByRole('button', { name: /^Archive role ·/ }).click();
  await expect(page.getByText('Role archived; history retained.', { exact: true })).toBeVisible();
  await expect(page).toHaveURL(/search=Refined/);
  await navigate(page, `${base}/roles?search=Organization owner`);
  await page
    .locator('tbody tr')
    .first()
    .getByRole('link', { name: /^Manage permissions ·/ })
    .click();
  for (const name of ['Feature', 'View', 'Create', 'Edit', 'Delete', 'Additional permissions', 'All'])
    await expect(page.getByRole('columnheader', { name, exact: true })).toBeVisible();
  await expect(page.getByRole('checkbox', { name: 'Invite team members', exact: true })).toBeDisabled();
  await navigate(page, `/organizations/${data.organization_id}/branding`);
  await expect(page.getByRole('combobox', { name: 'Theme', exact: true })).toBeEnabled();
  for (const mode of ['light', 'dark']) {
    const target = page.getByRole('button', { name: `Switch to ${mode} theme`, exact: true });
    if (await target.count()) await target.click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', mode);
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', mode);
    await navigate(page, `${base}/users`);
    await expect(page.locator('html')).toHaveAttribute('data-theme', mode);
    if (info.project.name === 'desktop')
      await responsiveScreens(
        page,
        [
          `${base}/users`,
          `${base}/roles/create`,
          '/settings/security',
          `/organizations/${data.organization_id}/branding`,
        ],
        `refined-${mode}`,
      );
  }
  await navigate(page, `${base}/invitations/create`);
  await page.getByLabel('Email address', { exact: true }).fill('validation-only@cloud.test');
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(page.getByText('Choose an option.', { exact: true })).toBeVisible();
  await expect(page.getByRole('combobox', { name: 'Role', exact: true })).toHaveAttribute(
    'aria-invalid',
    'true',
  );
  await page.keyboard.press('Escape');
  await navigate(page, '/settings/security');
  const password = await page.getByRole('link', { name: 'Confirm password', exact: true }).boundingBox();
  const setup = await page.getByRole('button', { name: 'Set up authenticator', exact: true }).boundingBox();
  expect(password && setup).toBeTruthy();
  expect(
    setup!.y >= password!.y + password!.height + 12 || setup!.x >= password!.x + password!.width + 12,
  ).toBeTruthy();
  await expect(page.locator('link[rel="icon"]')).toHaveAttribute('href', '/favicon.svg?v=orbit-transparent');
});

for (const kind of ['customer', 'administrator'] as const) {
  test(`separate ${kind} roles and full-width Access permission management`, async ({ page }, info) => {
    test.setTimeout(240000);
    const data = demo();
    const account = data.accounts.find(
      (a) => a.email === (kind === 'customer' ? 'owner@cloud.test' : 'super-admin@cloud.test'),
    )!;
    const base =
      kind === 'customer' ? `/organizations/${data.organization_id}/manage` : '/administration/manage';
    await login(page, account);
    await navigate(page, `${base}/access`);
    await expect(
      page.getByText('Select a role to view or manage its permissions.', { exact: true }),
    ).toBeVisible();
    await navigate(page, `${base}/roles/create`);
    await expect(page).toHaveURL(/user\/confirm-password/);
    await page.getByLabel('Current password').fill(account.password);
    await page.getByRole('button', { name: 'Confirm password', exact: true }).click();
    await expectConfirmedRoleEditor(page);
    await expect(page.getByRole('checkbox')).toHaveCount(0);
    const key = 'access_' + randomBytes(3).toString('hex');
    const name = `Access fixture ${key}`;
    await page.getByLabel('Role name', { exact: true }).fill(name);
    await page.getByLabel('Stable key', { exact: true }).fill(key);
    await page.getByLabel('Description', { exact: true }).fill('LongDescription'.repeat(12));
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expectRolesList(page);
    await navigate(page, `${base}/roles?search=${encodeURIComponent(name)}`);
    await page
      .locator('tbody tr')
      .getByRole('link', { name: /^Manage permissions ·/ })
      .click();
    await expect(page).toHaveURL(/manage\/access\?.*role_id=/);
    const selectedUrl = new URL(page.url()).pathname + new URL(page.url()).search;
    const permission = kind === 'customer' ? 'View knowledge' : 'View accounts';
    await page.getByRole('checkbox', { name: permission, exact: true }).check();
    await expect(page.getByText('Unsaved changes', { exact: true })).toBeVisible();
    if (kind === 'administrator') {
      await page.getByRole('tab', { name: 'Delegable permissions', exact: true }).click();
      await page.getByRole('checkbox', { name: permission, exact: true }).check();
      await page.getByRole('tab', { name: 'Role permissions', exact: true }).click();
    }
    await page.getByLabel('Find feature', { exact: true }).fill(kind === 'customer' ? 'knowledge' : 'users');
    await expect(page.locator('.permission-matrix tbody tr')).toHaveCount(1);
    await page.getByLabel('Find feature', { exact: true }).fill('no matching feature');
    await expect(page.getByText('No matching features. Try another search.', { exact: true })).toBeVisible();
    await page.getByLabel('Find feature', { exact: true }).fill('');
    await page.route(
      '**/access/roles/*/permissions',
      async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 600));
        await route.continue();
      },
      { times: 1 },
    );
    await page.getByRole('button', { name: 'Save permissions', exact: true }).click();
    await expect(page.getByRole('combobox', { name: 'Select role', exact: true })).toBeDisabled();
    await expect(page.getByRole('checkbox', { name: permission, exact: true })).toBeDisabled();
    await expect(
      page.getByText('Permissions saved. Authorization changes take effect immediately.', { exact: true }),
    ).toBeVisible();
    await expect(page.getByRole('button', { name: 'Save permissions', exact: true })).toBeDisabled();
    await page.reload();
    await expect(page.getByRole('checkbox', { name: permission, exact: true })).toBeChecked();
    await page.getByRole('checkbox', { name: permission, exact: true }).uncheck();
    const selector = page.getByRole('combobox', { name: 'Select role', exact: true });
    await selector.click();
    await page
      .locator('[data-search-select-menu] input')
      .fill(kind === 'customer' ? 'Organization owner' : 'Super admin');
    page.once('dialog', (dialog) => dialog.dismiss());
    await page
      .getByRole('option', { name: /protected/ })
      .first()
      .click();
    await expect(page.getByRole('checkbox', { name: permission, exact: true })).not.toBeChecked();
    await expect(page).toHaveURL(
      new RegExp(`role_id=${new URL(selectedUrl, 'http://fixture.local').searchParams.get('role_id')}`),
    );
    page.once('dialog', (dialog) => dialog.dismiss());
    await page.getByRole('link', { name: 'Manage roles', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Access', exact: true, level: 1 })).toBeVisible();
    await page.getByRole('button', { name: 'Discard changes', exact: true }).click();
    await expect(page.getByRole('checkbox', { name: permission, exact: true })).toBeChecked();
    if (kind === 'administrator') {
      await page.getByRole('tab', { name: 'Delegable permissions', exact: true }).click();
      await expect(page.getByRole('checkbox', { name: permission, exact: true })).toBeChecked();
      await page.getByRole('tab', { name: 'Role permissions', exact: true }).click();
    }
    await page.getByRole('link', { name: 'Manage roles', exact: true }).click();
    await navigate(page, `${base}/roles?search=${encodeURIComponent(name)}`);
    await page
      .locator('tbody tr')
      .getByRole('link', { name: /^Edit ·/ })
      .click();
    await expect(page.getByRole('checkbox')).toHaveCount(0);
    await page.getByLabel('Role name', { exact: true }).fill(`${name} renamed`);
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(
      page.getByText('Role details saved. Configure permissions on the Access page.', { exact: true }),
    ).toBeVisible();
    await navigate(page, selectedUrl);
    await expect(page.getByRole('checkbox', { name: permission, exact: true })).toBeChecked();
    if (info.project.name === 'desktop') {
      for (const mode of ['light', 'dark']) {
        const theme = page.getByRole('button', { name: `Switch to ${mode} theme`, exact: true });
        if (await theme.count()) await theme.click();
        await responsiveScreens(page, [selectedUrl], `separate-access-${kind}-${mode}`);
        const geometry = await page.evaluate(() => {
          const main = document.querySelector<HTMLElement>('main')!;
          const panel = document.querySelector<HTMLElement>('.access-permissions-panel')!;
          const padding = parseFloat(getComputedStyle(main).paddingLeft);
          return {
            cap: getComputedStyle(main).maxWidth,
            available: main.clientWidth - padding * 2,
            panel: panel.getBoundingClientRect().width,
          };
        });
        expect(geometry.cap).toBe('none');
        expect(Math.abs(geometry.panel - geometry.available)).toBeLessThan(1);
      }
    }
    await selector.click();
    await page
      .locator('[data-search-select-menu] input')
      .fill(kind === 'customer' ? 'Organization owner' : 'Super admin');
    await page
      .getByRole('option', { name: /protected/ })
      .first()
      .click();
    await expect(page.getByText('Protected system roles are read-only.', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Save permissions', exact: true })).toHaveCount(0);
    expect(await page.getByRole('checkbox').count()).toBeGreaterThan(0);
    await expect(page.getByRole('checkbox').first()).toBeDisabled();
  });
}

test('platform controls, understandable features and organized navigation', async ({ page }, info) => {
  test.setTimeout(240000);
  const data = demo();
  const admin = data.accounts.find((a) => a.email === 'super-admin@cloud.test')!;
  const base = '/administration/manage/platform-controls';
  await login(page, admin);
  await navigate(page, base);
  await expect(page.getByRole('heading', { name: 'Platform controls', exact: true, level: 1 })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Save', exact: true }).first()).toBeDisabled();
  await page.getByRole('link', { name: 'Confirm password', exact: true }).click();
  await page.getByLabel('Current password', { exact: true }).fill(admin.password);
  await page.getByRole('button', { name: 'Confirm password', exact: true }).click();
  await expect(page).toHaveURL(/manage\/platform-controls/);
  const nav = page.locator('nav[aria-label="Workspace navigation"]');
  if (info.project.name === 'mobile') await page.getByRole('button', { name: 'Toggle navigation' }).click();
  const names = await nav.getByRole('link').allTextContents();
  const position = (name: string) => names.findIndex((value) => value.trim() === name);
  expect(position('Roles')).toBeLessThan(position('Access'));
  expect(position('Audit activity')).toBeLessThan(position('Platform controls'));
  if (info.project.name === 'mobile')
    await page.getByRole('dialog').getByRole('button', { name: 'Close navigation', exact: true }).click();
  await page.getByRole('combobox', { name: 'Select module', exact: true }).click();
  await page.locator('[data-search-select-menu] input').fill('Getting started');
  await page.getByRole('option', { name: 'Getting started', exact: true }).click();
  const row = page.locator('tbody tr');
  await expect(row).toHaveCount(1);
  const label = row.locator('input.navigation-label');
  const original = await label.inputValue();
  const originalPosition = Number(await row.locator('input.navigation-position').inputValue());
  const originalEnabled = await row.getByRole('checkbox').isChecked();
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
  try {
    await label.fill(original + ' preview');
    page.once('dialog', (dialog) => dialog.dismiss());
    await page.getByRole('link', { name: 'Organization access', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Sidebar navigation', exact: true })).toBeVisible();
    await row.getByRole('button', { name: 'Discard', exact: true }).click();
    await expect(label).toHaveValue(original);
    await label.fill('');
    await row.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(row.getByRole('alert')).toBeVisible();
    await row.getByRole('button', { name: 'Discard', exact: true }).click();
    await label.fill(original + ' preview');
    await row.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByText('Navigation updated.', { exact: true })).toBeVisible();
    await expect(label).toHaveValue(original + ' preview');
    await expect(row).toHaveAttribute('aria-busy', 'false');
    await label.fill(original);
    await row.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(row.getByRole('button', { name: 'Save', exact: true })).toBeDisabled();
  } finally {
    if (
      (await label.inputValue()) !== original ||
      (await row.getByRole('button', { name: 'Save', exact: true }).isEnabled())
    ) {
      const xsrf = (await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')?.value;
      const response = await page.request.patch('/administration/access/menus/getting-started', {
        data: { label: original, position: originalPosition, enabled: originalEnabled },
        maxRedirects: 0,
        headers: xsrf
          ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf), Accept: 'application/json' }
          : { 'X-CSRF-TOKEN': csrf!, Accept: 'application/json' },
      });
      expect(response.status(), 'Menu restoration response').toBeLessThan(400);
    }
  }
  await navigate(page, `${base}?tab=navigation&module=security`);
  await expect(page.locator('tbody tr').getByRole('checkbox')).toBeDisabled();
  await page.getByRole('link', { name: 'Organization access', exact: true }).click();
  await page.getByRole('combobox', { name: 'Select organization', exact: true }).click();
  await page.locator('[data-search-select-menu] input').fill(data.organization_name || 'Local Demo');
  await page
    .getByRole('option', { name: data.organization_name || 'Local Demo Organization', exact: true })
    .click();
  await expect(page).toHaveURL(/organization_id=/);
  await expect(
    page.getByText(/They do not grant role permissions or override subscription requirements/),
  ).toBeVisible();
  await expect(page.getByRole('rowheader', { name: /^API keys/ })).toBeVisible();
  const permission = page.getByRole('checkbox', { name: 'Export conversation history', exact: true });
  const originalPermission = await permission.isChecked();
  try {
    await permission.setChecked(!originalPermission);
    await page.getByRole('button', { name: 'Save access limits', exact: true }).click();
    await expect(page.getByText('Organization access ceiling updated.', { exact: true })).toBeVisible();
    await expect(permission).toBeChecked({ checked: !originalPermission });
    await permission.setChecked(originalPermission);
    await page.getByRole('button', { name: 'Save access limits', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Save access limits', exact: true })).toBeDisabled();
    await page.getByRole('checkbox', { name: 'Organization active', exact: true }).uncheck();
    page.once('dialog', (dialog) => dialog.dismiss());
    await page.getByRole('button', { name: 'Save access limits', exact: true }).click();
    await expect(page.getByRole('checkbox', { name: 'Organization active', exact: true })).not.toBeChecked();
    await page.getByRole('button', { name: 'Discard changes', exact: true }).click();
    await expect(page.getByRole('checkbox', { name: 'Organization active', exact: true })).toBeChecked();
  } finally {
    // UI cleanup retains the synthetic organization's original limits; no real organization is edited.
    if ((await permission.count()) && (await permission.isChecked()) !== originalPermission) {
      await permission.setChecked(originalPermission);
      await page.getByRole('checkbox', { name: 'Organization active', exact: true }).check();
      await page.getByRole('button', { name: 'Save access limits', exact: true }).click();
      await expect(page.getByRole('button', { name: 'Save access limits', exact: true })).toBeDisabled();
    }
  }
  await navigate(page, '/administration/manage/roles');
  await expect(page.getByRole('columnheader', { name: 'Description', exact: true })).toHaveCount(0);
  if (info.project.name === 'desktop') {
    for (const mode of ['light', 'dark']) {
      const toggle = page.getByRole('button', { name: `Switch to ${mode} theme`, exact: true });
      if (await toggle.count()) await toggle.click();
      await responsiveScreens(
        page,
        [base + '?tab=navigation', `${base}?tab=organization&organization_id=${data.organization_id}`],
        `platform-controls-${mode}`,
      );
      expect(await page.locator('main').evaluate((element) => getComputedStyle(element).maxWidth)).toBe(
        'none',
      );
    }
  }
});

test('Cloud Administration parent and individual purchase approval pages', async ({ page }, info) => {
  test.setTimeout(180000);
  const data = demo();
  await login(
    page,
    data.accounts.find((account) => account.email === 'super-admin@cloud.test')!,
  );
  if (info.project.name === 'mobile') await page.getByRole('button', { name: 'Toggle navigation' }).click();
  const parent = page.locator('.nav-parent');
  await expect(parent.locator(':scope > summary')).toContainText('Cloud Administration');
  await expect(parent.getByRole('link', { name: 'Security', exact: true })).toHaveCount(0);
  await expect(parent.getByRole('link', { name: 'Roles', exact: true })).toBeVisible();
  await parent.locator(':scope > summary').click();
  await expect(parent.getByRole('link', { name: 'Roles', exact: true })).not.toBeVisible();
  await page.reload();
  if (info.project.name === 'mobile') await page.getByRole('button', { name: 'Toggle navigation' }).click();
  await expect(parent).not.toHaveAttribute('open', '');
  await navigate(page, '/administration/manage/approvals');
  if (info.project.name === 'mobile') await page.getByRole('button', { name: 'Toggle navigation' }).click();
  await expect(parent).toHaveAttribute('open', '');
  await expect(parent.getByRole('link', { name: 'Approvals', exact: true })).toBeVisible();
  await parent.locator(':scope > summary').click();
  await expect(parent.getByRole('link', { name: 'Approvals', exact: true })).not.toBeVisible();
  await page.getByRole('searchbox', { name: 'Find a page', exact: true }).fill('Approvals');
  await expect(parent.getByRole('link', { name: 'Approvals', exact: true })).toBeVisible();
  await parent.getByRole('link', { name: 'Approvals', exact: true }).click();
  await expect(page).toHaveURL(/administration\/manage\/approvals/);
  await expect(page.getByRole('heading', { name: 'Approvals', exact: true, level: 1 })).toBeVisible();
  await expect(
    page.getByText('Submitted payments awaiting review. Completed reviews remain available in Purchases.', {
      exact: true,
    }),
  ).toBeVisible();
  await page.getByRole('link', { name: 'All purchases', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Purchases', exact: true, level: 1 })).toBeVisible();
  await page.getByRole('link', { name: 'Awaiting approval', exact: true }).click();
  await expect(page).toHaveURL(/administration\/manage\/approvals/);
  if (info.project.name === 'desktop') {
    await page.getByRole('searchbox', { name: 'Find a page', exact: true }).fill('');
    await responsiveScreens(
      page,
      ['/administration/manage/purchases', '/administration/manage/approvals'],
      'cloud-administration-children',
    );
  }
});

test('customer verification gate and optional MFA lifecycle', async ({ page }, info) => {
  test.setTimeout(180000);
  const suffix = `${info.project.name}-${randomBytes(5).toString('hex')}`;
  const email = `onboarding-${suffix}@cloud.test`;
  const password = `Synthetic!${randomBytes(12).toString('hex')}Aa1`;
  const dir = resolve(root, 'deployments/shared/browser-results');
  mkdirSync(dir, { recursive: true });
  await navigate(page, '/register');
  await page.getByLabel('Your name', { exact: true }).fill('Onboarding browser fixture');
  await page.getByLabel('Email address', { exact: true }).fill(email);
  await page.getByLabel('Password', { exact: true }).fill(password);
  await page.getByLabel('Confirm password', { exact: true }).fill(password);
  await page.getByRole('button', { name: 'Create your account', exact: true }).click();
  await expect(page).toHaveURL(/dashboard$/);
  await expect(page.getByRole('region', { name: 'Email verification' })).toBeVisible();
  await expect(
    page.getByRole('heading', { name: 'Complete your email verification', exact: true }),
  ).toBeVisible();
  await expect(page.getByLabel('Organization name', { exact: true })).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'Create organization', exact: true })).toHaveCount(0);
  const xsrf = (await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')?.value;
  const denied = await page.request.post('/organizations', {
    headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(xsrf || '') },
    data: { name: `Blocked organization ${suffix}` },
  });
  expect(denied.status()).toBe(403);
  await page.screenshot({
    path: resolve(dir, `onboarding-verification-${info.project.name}.png`),
    fullPage: true,
  });
  await navigate(page, '/plans');
  await expect(page.getByRole('heading', { name: 'Available plans', exact: true })).toBeVisible();
  await noOverflow(page);
  await navigate(page, '/settings/security');
  await ensureAuthenticationBudget(page);
  await expect(page.getByText('Authenticator: Disabled', { exact: true })).toBeVisible();
  await page.getByRole('link', { name: 'Confirm password', exact: true }).click();
  await page.getByLabel('Current password', { exact: true }).fill(password);
  await page.getByRole('button', { name: 'Confirm password', exact: true }).click();
  await expect(page).toHaveURL(/settings\/security$/);
  await page.getByRole('button', { name: 'Set up authenticator', exact: true }).click();
  await expect(page.getByAltText('Authenticator enrollment QR code')).toBeVisible();
  const secretResponse = await page.request.get('/user/two-factor-secret-key', {
    headers: { Accept: 'application/json' },
  });
  expect(secretResponse.ok()).toBe(true);
  const secret = (await secretResponse.json()).secretKey;
  await page.getByLabel('Authenticator code', { exact: true }).fill(otp(secret));
  await page.getByRole('button', { name: 'Confirm enrollment', exact: true }).click();
  await expect(page.getByText('Authenticator: Enabled', { exact: true })).toBeVisible();
  await expect(page.locator('li code')).toHaveCount(8);
  const originalCodes = await page.locator('li code').allTextContents();
  page.once('dialog', (dialog) => dialog.accept());
  await page.getByRole('button', { name: 'Regenerate recovery codes', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'New recovery codes generated.' })).toBeVisible();
  expect(await page.locator('li code').allTextContents()).not.toEqual(originalCodes);
  await page.getByRole('button', { name: 'Hide recovery codes', exact: true }).click();
  await page.getByRole('button', { name: 'Show recovery codes', exact: true }).click();
  await expect(page.locator('li code')).toHaveCount(8);
  page.once('dialog', (dialog) => dialog.accept());
  await page.getByRole('button', { name: 'Disable authenticator', exact: true }).click();
  await expect(page.getByText('Authenticator: Disabled', { exact: true })).toBeVisible();
  await expect(page.locator('li code')).toHaveCount(0);
  await noOverflow(page);
  await page.screenshot({
    path: resolve(dir, `onboarding-security-${info.project.name}.png`),
    fullPage: true,
  });
  if (info.project.name === 'desktop') {
    for (const theme of ['light', 'dark']) {
      if ((await page.locator('html').getAttribute('data-theme')) !== theme)
        await page.getByRole('button', { name: `Switch to ${theme} theme`, exact: true }).click();
      await responsiveScreens(
        page,
        ['/dashboard', '/organizations', '/plans', '/settings/security'],
        `onboarding-${theme}`,
      );
    }
  }
});

test('workspace aggregate selection and cloud MFA policy', async ({ page }, info) => {
  test.setTimeout(180000);
  const data = demo();
  const admin = data.accounts.find((account) => account.email === 'super-admin@cloud.test')!;
  await login(page, admin);
  await expect(page).toHaveURL(/dashboard$/);
  const selector = page.getByRole('combobox', { name: 'Organization workspace', exact: true });
  await expect(selector).toContainText('All organizations');
  await selector.click();
  await page.locator('[data-search-select-menu] input').fill(data.organization_name || 'Local Demo');
  await page
    .getByRole('option', { name: data.organization_name || 'Local Demo Organization', exact: true })
    .click();
  await expect(page).toHaveURL(new RegExp(`/organizations/${data.organization_id}/overview$`));
  if (info.project.name === 'mobile') await page.getByRole('button', { name: 'Toggle navigation' }).click();
  await expect(page.locator('.nav-parent')).toHaveCount(0);
  const sidebar = page.locator('nav[aria-label="Workspace navigation"]');
  await expect(sidebar.getByRole('link', { name: 'Dashboard', exact: true })).toHaveAttribute(
    'href',
    `/organizations/${data.organization_id}/overview`,
  );
  if (info.project.name === 'mobile')
    await page.getByRole('dialog').getByRole('button', { name: 'Close navigation', exact: true }).click();
  await selector.click();
  await page.getByRole('option', { name: 'All organizations', exact: true }).click();
  await expect(page).toHaveURL(/dashboard$/);
  await expect(selector).toContainText('All organizations');
  const secondTab = await page.context().newPage();
  try {
    await navigate(secondTab, `/organizations/${data.organization_id}/overview`);
    await expect(page).toHaveURL(/dashboard$/);
    await expect(secondTab).toHaveURL(new RegExp(`/organizations/${data.organization_id}/overview$`));
  } finally {
    await secondTab.close();
  }
  await navigate(page, '/settings/security');
  await expect(page.getByText('Authenticator: Enabled', { exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Disable authenticator', exact: true })).toHaveCount(0);
  await expect(page.getByText('Your Cloud role requires an authenticator', { exact: false })).toBeVisible();
  await noOverflow(page);
});

test('feature named sidebar destinations and flat platform summary', async ({ page }, info) => {
  test.setTimeout(180000);
  const data = demo();
  const owner = data.accounts.find((account) => account.email === 'owner@cloud.test')!;
  const admin = data.accounts.find((account) => account.email === 'super-admin@cloud.test')!;
  const nav = page.locator('nav[aria-label="Workspace navigation"]');
  async function openNavigation() {
    if (
      info.project.name === 'mobile' &&
      !(await page.getByRole('dialog', { name: 'Cloud workspace sidebar' }).count())
    )
      await page.getByRole('button', { name: 'Toggle navigation', exact: true }).click();
  }
  async function closeNavigation() {
    if (info.project.name === 'mobile')
      await page.getByRole('dialog').getByRole('button', { name: 'Close navigation', exact: true }).click();
  }
  await login(page, owner);
  await openNavigation();
  await expect(nav.getByRole('link', { name: 'Dashboard', exact: true })).toHaveCount(1);
  await expect(nav.getByRole('link', { name: 'Dashboard', exact: true })).toHaveAttribute(
    'href',
    '/dashboard',
  );
  expect(await nav.innerText()).not.toMatch(/overview/i);
  const workspace = nav
    .locator('details.nav-group')
    .filter({ has: page.locator('summary', { hasText: /^Workspace$/ }) });
  await expect(workspace.getByRole('link').first()).toHaveText('Dashboard');
  await expect(workspace.getByRole('link').nth(1)).toHaveText('Security');
  await closeNavigation();
  await navigate(page, '/dashboard');
  const userId = await page.evaluate(() => {
    const state =
      document.querySelector('script[data-page="app"]')?.textContent ||
      document.getElementById('app')?.getAttribute('data-page');
    return JSON.parse(state || '{}').props.auth.user.id;
  });
  await page.evaluate(
    (id) => localStorage.setItem(`itoc-nav-groups:${id}`, JSON.stringify({ Overview: false })),
    userId,
  );
  await navigate(page, '/dashboard');
  await openNavigation();
  await expect(workspace).not.toHaveAttribute('open', '');
  await workspace.locator(':scope > summary').click();
  await expect(workspace.getByRole('link', { name: 'Dashboard', exact: true })).toBeVisible();
  await closeNavigation();
  await navigate(page, `/organizations/${data.organization_id}/overview`);
  await expect(page.getByRole('heading', { name: 'Dashboard', exact: true, level: 1 })).toBeVisible();
  await openNavigation();
  await expect(nav.getByRole('link', { name: 'Dashboard', exact: true })).toHaveCount(1);
  await expect(nav.getByRole('link', { name: 'Dashboard', exact: true })).toHaveAttribute(
    'href',
    `/organizations/${data.organization_id}/overview`,
  );
  expect(await nav.innerText()).not.toMatch(/overview/i);
  await closeNavigation();
  await page.context().clearCookies();
  await login(page, admin);
  await openNavigation();
  const parent = nav.locator('details.nav-parent');
  const summary = parent.locator(':scope > a[href="/administration"]');
  await expect(summary).toHaveText('Platform summary');
  await expect(
    parent.locator('.nav-group > summary').filter({ hasText: /^Overview$|^Platform$/ }),
  ).toHaveCount(0);
  await summary.click();
  await expect(page.getByRole('heading', { name: 'Platform summary', exact: true, level: 1 })).toBeVisible();
  await openNavigation();
  await expect(nav.locator('a[aria-current="page"]')).toHaveCount(1);
  await parent.locator(':scope > summary').click();
  await expect(summary).not.toBeVisible();
  await page.getByRole('searchbox', { name: 'Find a page', exact: true }).fill('Platform summary');
  await expect(summary).toBeVisible();
  const dir = resolve(root, 'deployments/shared/browser-results');
  await page.getByRole('searchbox', { name: 'Find a page', exact: true }).fill('');
  await page.screenshot({
    path: resolve(dir, `sidebar-destinations-${info.project.name}.png`),
    fullPage: true,
  });
  await closeNavigation();
  await noOverflow(page);
});

async function actionHeaders(page: Page) {
  const xsrf = (await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')?.value;
  return { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(xsrf || '') };
}

test('authenticator Back to login securely cancels sign-in and enrollment can sign out', async ({
  page,
}, info) => {
  test.setTimeout(180000);
  const admin = demo().accounts.find((account) => account.email === 'super-admin@cloud.test')!;
  await passwordLogin(page, admin);
  await expect(page).toHaveURL(/two-factor-challenge$/);
  await page.getByRole('button', { name: 'Use recovery code', exact: true }).click();
  await expect(page.getByLabel('Recovery code', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Back to login', exact: true }).click();
  await expect(page).toHaveURL(/login$/);
  await navigate(page, '/two-factor-challenge');
  await expect(page).toHaveURL(/login$/);
  const stale = await page.request.post('/two-factor-challenge', {
    headers: await actionHeaders(page),
    data: { code: otp(admin.authenticator_secret!) },
  });
  expect(stale.status()).toBe(422);
  await navigate(page, '/dashboard');
  await expect(page).toHaveURL(/login$/);
  await login(page, admin);
  await navigate(page, '/settings/security');
  await page.getByRole('button', { name: 'Sign out and return to login', exact: true }).click();
  await expect(page).toHaveURL(/login$/);
  await noOverflow(page);
  await page.screenshot({
    path: resolve(root, 'deployments/shared/browser-results', `cancel-sign-in-${info.project.name}.png`),
    fullPage: true,
  });
});

test('Super Admin Cloud Admin and Owner boundaries with sticky workspace header', async ({ page }, info) => {
  test.setTimeout(300000);
  const data = demo();
  if (!data.foreign_organization_id)
    throw new Error('Three-role acceptance requires the dedicated fixture file.');
  for (const key of ['super-admin', 'cloud-admin', 'owner']) {
    const account = data.accounts.find((candidate) => candidate.email === `${key}@cloud.test`);
    if (!account) throw new Error(`Missing ${key} acceptance fixture`);
    await page.context().clearCookies();
    await login(page, account);
    await expect(page).toHaveURL(/dashboard$/);
    const response = await navigate(page, `/organizations/${data.organization_id}/branding`);
    expect(response?.status()).toBe(200);
    await expect(page.locator('main h1')).toBeVisible();
    const distance = await page.evaluate(() =>
      Math.min(600, document.documentElement.scrollHeight - window.innerHeight),
    );
    expect(distance).toBeGreaterThan(100);
    await page.evaluate((y) => window.scrollTo(0, y), distance);
    await expect.poll(async () => Math.round((await page.locator('.topbar').boundingBox())!.y)).toBe(0);
    const header = await page.locator('.topbar').boundingBox();
    expect(header!.height).toBe(info.project.name === 'mobile' ? 68 : 76);
    await expect(page.locator('.topbar .account-link')).toBeVisible();
    const selector = page.getByRole('combobox', { name: 'Organization workspace', exact: true });
    await selector.click();
    await expect(page.locator('[data-search-select-menu] input')).toBeVisible();
    const popup = await page.locator('[data-search-select-menu]').boundingBox();
    expect(popup!.y).toBeGreaterThanOrEqual(0);
    expect(popup!.y + popup!.height).toBeLessThanOrEqual(page.viewportSize()!.height + 1);
    await page.keyboard.press('Escape');
    await page.locator('.theme-button').click();
    await expect.poll(async () => Math.round((await page.locator('.topbar').boundingBox())!.y)).toBe(0);
    await noOverflow(page);
    await page.screenshot({
      path: resolve(root, 'deployments/shared/browser-results', `sticky-${key}-${info.project.name}.png`),
    });
    const platformUsers = await navigate(page, '/administration/manage/users');
    expect(platformUsers?.status()).toBe(key === 'super-admin' ? 200 : 403);
    const knowledge = await navigate(page, `/organizations/${data.organization_id}/manage/knowledge`);
    expect(knowledge?.status()).toBe(key === 'owner' ? 200 : 403);
    const foreign = await navigate(page, `/organizations/${data.foreign_organization_id}/overview`);
    expect(foreign?.status()).toBe(key === 'owner' ? 404 : 200);
    if (key === 'cloud-admin') {
      const plans = await navigate(page, '/administration/manage/plans');
      expect(plans?.status()).toBe(200);
      await confirm(page, account);
      await navigate(page, '/administration/manage/plans');
      const csrf = await actionHeaders(page);
      const review = await page.request.post(
        '/administration/commerce/purchases/00000000000000000000000000/review',
        { headers: csrf, data: { decision: 'approved' } },
      );
      expect(review.status()).toBe(403);
      const grant = await page.request.post('/administration/commerce/complimentary', {
        headers: csrf,
        data: {},
      });
      expect(grant.status()).toBe(403);
      const roles = await navigate(page, '/administration/manage/roles');
      expect(roles?.status()).toBe(403);
    }
  }
});

test('full commercial browser cycle Cloud pricing Owner evidence Super Admin approval', async ({
  page,
}, info) => {
  test.skip(
    info.project.name !== 'desktop',
    'Commercial transition runs once; mobile controls are covered by role and responsive checks.',
  );
  test.setTimeout(360000);
  const data = demo();
  if (!data.test_plan_id || !data.test_plan_name)
    throw new Error('Missing isolated commercial acceptance fixture.');
  const cloud = data.accounts.find((account) => account.email === 'cloud-admin@cloud.test')!;
  const owner = data.accounts.find((account) => account.email === 'owner@cloud.test')!;
  const superAdmin = data.accounts.find((account) => account.email === 'super-admin@cloud.test')!;
  await login(page, cloud);
  await confirm(page, cloud);
  await navigate(page, `/administration/manage/plans/${data.test_plan_id}/edit`);
  await page.getByLabel('Monthly responses', { exact: true }).fill('1550');
  const planSaved = page.waitForResponse(
    (response) =>
      response.request().method() === 'PATCH' &&
      new URL(response.url()).pathname === `/administration/commerce/plans/${data.test_plan_id}` &&
      [302, 303].includes(response.status()),
  );
  await page.getByRole('button', { name: 'Publish updated terms', exact: true }).click();
  await planSaved;
  await navigate(page, `/administration/manage/plans/${data.test_plan_id}/edit`);
  await expect(page.getByLabel('Monthly responses', { exact: true })).toHaveValue('1550');
  await page.context().clearCookies();
  await login(page, owner);
  await navigate(page, '/organizations');
  await page
    .getByLabel('Organization name', { exact: true })
    .fill(`Acceptance Commerce ${randomBytes(5).toString('hex')}`);
  const organizationCreated = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' &&
      new URL(response.url()).pathname === '/organizations' &&
      [302, 303].includes(response.status()),
  );
  await page.getByRole('button', { name: 'Create organization', exact: true }).click();
  const creation = await organizationCreated;
  const destination = new URL(creation.headers()['location'], page.url());
  expect(destination.origin).toBe(new URL(page.url()).origin);
  const organizationId = destination.pathname.match(/^\/organizations\/([a-z0-9]+)\/overview$/i)?.[1];
  if (!organizationId) throw new Error('Verified organization creation did not succeed.');
  const base = `/organizations/${organizationId}`;
  await navigate(page, `${base}/billing`);
  await expect(
    page.getByRole('heading', { name: 'Register a website to purchase', exact: true }),
  ).toBeVisible();
  await expect(page.getByRole('button', { name: 'Request monthly purchase', exact: true })).toHaveCount(0);
  await navigate(page, `${base}/products/ai-assistant`);
  await page.getByLabel('Website name', { exact: true }).fill('Commercial acceptance website');
  await page
    .getByLabel('Website URL', { exact: true })
    .fill(`https://commerce-${randomBytes(5).toString('hex')}.example.com`);
  const websiteCreated = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' &&
      new URL(response.url()).pathname === `${base}/websites` &&
      [302, 303].includes(response.status()),
  );
  await page.getByRole('button', { name: 'Register website', exact: true }).click();
  await websiteCreated;
  await navigate(page, `${base}/billing`);
  const card = page
    .locator('article')
    .filter({ has: page.getByRole('heading', { name: data.test_plan_name, exact: true }) });
  const purchased = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' &&
      new URL(response.url()).pathname === `${base}/billing/purchases` &&
      [302, 303].includes(response.status()),
  );
  await card.getByRole('button', { name: 'Request monthly purchase', exact: true }).click();
  await purchased;
  await navigate(page, `${base}/manage/purchases`);
  const href = await page.locator(`tbody a[href*="${base}/manage/purchases/"]`).first().getAttribute('href');
  const purchaseId = href?.match(/\/manage\/purchases\/([a-z0-9]+)/i)?.[1];
  if (!purchaseId) throw new Error('Synthetic purchase was not created.');
  await navigate(page, `${base}/manage/purchases/${purchaseId}/edit`);
  await page.getByLabel('Payment method', { exact: true }).fill('bank');
  await page.getByLabel('Payment reference', { exact: true }).fill('SYNTHETIC-ACCEPTANCE-EVIDENCE');
  await page.getByLabel('Evidence image', { exact: true }).setInputFiles({
    name: 'synthetic.png',
    mimeType: 'image/png',
    buffer: Buffer.from(
      'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXioAAAAASUVORK5CYII=',
      'base64',
    ),
  });
  const submitted = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' &&
      new URL(response.url()).pathname === `${base}/billing/purchases/${purchaseId}/payment` &&
      [302, 303].includes(response.status()),
  );
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await submitted;
  await navigate(page, `${base}/manage/purchases`);
  await expect(page.locator('tbody [data-status="pending_verification"]')).toBeVisible();
  await page.context().clearCookies();
  await login(page, superAdmin);
  await expect
    .poll(
      async () => {
        await navigate(page, '/manage/notifications?search=payment.submitted');
        return page
          .locator('tbody tr')
          .filter({ hasText: 'payment.submitted' })
          .locator('[data-status="sent"]')
          .count();
      },
      { timeout: 90000, intervals: [5000, 10000, 10000] },
    )
    .toBeGreaterThan(0);
  await confirm(page, superAdmin);
  await navigate(page, `/administration/manage/approvals/${purchaseId}/edit`);
  await page.getByRole('combobox', { name: 'Decision', exact: true }).click();
  await page.getByRole('option', { name: 'Approved', exact: true }).click();
  await page
    .getByLabel('Review reason', { exact: true })
    .fill('Synthetic trusted payment fixture; no real financial transaction.');
  await page.getByLabel('Verified method', { exact: true }).fill('bank');
  await page
    .getByLabel('Trusted transaction identity', { exact: true })
    .fill(`ACCEPTANCE-${randomBytes(6).toString('hex')}`);
  await page.getByLabel('Verified amount in minor units', { exact: true }).fill('1234');
  await page.getByLabel('Currency', { exact: true }).fill('USD');
  await page.getByLabel('I independently verified payment with the trusted source', { exact: true }).check();
  const approved = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' &&
      new URL(response.url()).pathname === `/administration/commerce/purchases/${purchaseId}/review` &&
      [302, 303].includes(response.status()),
  );
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await approved;
  await navigate(page, `/administration/manage/approvals?search=${purchaseId}`);
  await expect(page.locator('tbody')).not.toContainText(purchaseId);
  await page.context().clearCookies();
  await login(page, owner);
  await navigate(page, `${base}/billing`);
  await expect(page.locator('main')).toContainText('paid · active');
  await expect(page.locator('main')).toContainText('1550');
  const duplicate = await page.request.post(`${base}/billing/purchases`, {
    headers: await actionHeaders(page),
    data: { plan_id: data.test_plan_id, idempotency_key: `duplicate-${randomBytes(6).toString('hex')}` },
  });
  expect(duplicate.status()).toBe(422);
  await page.screenshot({
    path: resolve(root, 'deployments/shared/browser-results', 'commercial-cycle-active.png'),
    fullPage: true,
  });
});
