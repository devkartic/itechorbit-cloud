import { test, expect } from '@playwright/test';
import { resolve } from 'node:path';

const origin = 'http://cloud.itechorbit.local:18081';
const root = resolve(process.cwd(), '../../..');
// Intercepted HTML has no loopback address classification. Trust only this local test origin.
test.use({ launchOptions: { args: [`--unsafely-treat-insecure-origin-as-secure=${origin}`] } });

for (const theme of ['light', 'dark']) {
  test(`unverified accounts browse without workspace actions in ${theme} theme`, async ({
    page,
    context,
  }, info) => {
    await context.grantPermissions(['local-network-access'], { origin });
    await context.addInitScript((theme) => localStorage.setItem('itoc-theme:999999', theme), theme);
    const response = await page.request.get('/login');
    expect(response.ok()).toBe(true);
    const html = await response.text();
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const navigation = [
      {
        key: 'overview',
        label: 'Dashboard',
        href: '/dashboard',
        icon: 'LayoutDashboard',
        section: 'Workspace',
      },
      {
        key: 'security',
        label: 'Security',
        href: '/settings/security',
        icon: 'ShieldCheck',
        section: 'Workspace',
      },
      {
        key: 'my-organizations',
        label: 'My organizations',
        href: '/organizations',
        icon: 'Globe',
        section: 'Organizations',
      },
      {
        key: 'browse-plans',
        label: 'Browse plans',
        href: '/plans',
        icon: 'CreditCard',
        section: 'Resources',
      },
    ];
    const user = {
      id: 999999,
      name: 'Preview customer',
      email: 'preview@example.test',
      email_verified_at: null as string | null,
      role_label: 'Customer',
      created_at: '2026-11-05',
    };
    const shared = {
      auth: { user },
      flash: { status: null },
      errors: {},
      navigation,
      workspaceContext: { cloudWorkspace: false, organizations: [], current: null, mode: 'cloud' },
      productWorkspace: null,
      organizationAssistant: {
        enabled: true,
        canChat: false,
        organization: null,
        chatbot: null,
        setupUrl: '/organizations',
        notice: 'Select an organization.',
      },
    };
    const render = async (component: string, extra: Record<string, unknown> = {}) => {
      const path = '/__verification-preview/' + component.replaceAll('/', '-');
      const initial = {
        component,
        props: { ...shared, ...extra },
        url: path,
        version: null,
        clearHistory: false,
        encryptHistory: false,
      };
      const body = html.replace(
        /(<script[^>]*data-page="app"[^>]*>)[\s\S]*?(<\/script>)/,
        (_, open, close) => open + JSON.stringify(initial).replaceAll('<', '\\u003c') + close,
      );
      expect(body).not.toBe(html);
      await page.route(origin + path, (route) =>
        route.fulfill({ status: 200, contentType: 'text/html', body }),
      );
      await page.goto(path);
      await expect(page.locator('#main')).toBeVisible();
    };
    const checkReadOnly = async () => {
      const banner = page.getByRole('region', { name: 'Email verification', exact: true });
      await expect(banner).toHaveCount(1);
      await expect(banner).toContainText('Verify your email to unlock your workspace.');
      expect(
        await page
          .locator('main')
          .evaluate((main) => main.firstElementChild?.classList.contains('verification-banner')),
      ).toBe(true);
      const header = await page.locator('header').boundingBox();
      const bounds = await banner.boundingBox();
      expect(bounds!.y).toBeGreaterThanOrEqual(header!.y + header!.height);
      await expect(page.getByRole('link', { name: 'Create organization', exact: true })).toHaveCount(0);
      await expect(
        page.getByRole('button', { name: /^(Create organization|Create draft organization|Save draft)$/ }),
      ).toHaveCount(0);
      await expect(page.getByLabel('Organization name', { exact: true })).toHaveCount(0);
      await expect(page.getByRole('button', { name: 'AI Assistant', exact: true })).toHaveCount(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    };

    await render('Onboarding', { organization: null, needsMfa: false });
    await checkReadOnly();
    await expect(
      page.getByRole('heading', { name: 'Complete your email verification', exact: true }),
    ).toBeVisible();
    let requests = 0;
    await page.route(origin + '/email/verification-notification', (route) => {
      requests++;
      return route.fulfill({
        status: requests === 1 ? 202 : requests === 2 ? 429 : 500,
        contentType: 'application/json',
        body: JSON.stringify({ message: requests === 1 ? 'Verification link sent.' : 'Request failed.' }),
      });
    });
    const resend = page.getByRole('button', { name: 'Resend verification email', exact: true });
    await resend.click();
    await expect(page.getByRole('status')).toContainText('Verification email requested.');
    await resend.click();
    await expect(page.getByRole('alert')).toContainText('Please wait a minute');
    await resend.click();
    await expect(page.getByRole('alert')).toContainText('Unable to request a verification email.');
    await page.screenshot({
      path: resolve(root, `deployments/shared/email-verification-${info.project.name}-${theme}.png`),
      fullPage: true,
    });

    for (const [component, extra] of [
      ['Organizations', { organizations: [] }],
      ['Plans', { plans: [] }],
      ['GettingStarted', {}],
      ['settings/Profile', {}],
    ] as [string, Record<string, unknown>][]) {
      await render(component, extra);
      await checkReadOnly();
      if (component === 'settings/Profile') {
        await expect(page.getByLabel('Name', { exact: true })).toBeDisabled();
        await expect(page.getByLabel('Email address', { exact: true })).toBeEditable();
        await expect(page.getByRole('button', { name: 'Update email address', exact: true })).toBeVisible();
      }
    }
    await page.unroute(origin + '/__verification-preview/Onboarding');
    await render('Onboarding', {
      organization: { id: 'legacy-preview', name: 'Existing organization draft' },
      needsMfa: false,
    });
    await checkReadOnly();

    await page.unroute(origin + '/__verification-preview/Organizations');
    await render('Organizations', {
      organizations: [],
      auth: { user: { ...user, email_verified_at: '2026-11-05' } },
    });
    await expect(page.getByRole('region', { name: 'Email verification' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Create organization', exact: true })).toBeVisible();
    expect(errors).toEqual([]);
  });
}
