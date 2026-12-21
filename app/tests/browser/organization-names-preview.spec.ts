import { test, expect } from '@playwright/test';

const origin = 'http://cloud.itechorbit.local:18081';
// Intercepted HTML has no loopback classification; trust only this disposable local test origin.
test.use({ launchOptions: { args: [`--unsafely-treat-insecure-origin-as-secure=${origin}`] } });

for (const theme of ['light', 'dark']) {
  test(`organization name errors preserve input in ${theme} theme`, async ({ page, context }) => {
    await context.grantPermissions(['local-network-access'], { origin });
    await context.addInitScript((theme) => localStorage.setItem('itoc-theme:999999', theme), theme);
    const login = await page.request.get('/login');
    expect(login.ok()).toBe(true);
    const html = await login.text();
    const runtimeErrors: string[] = [];
    page.on('pageerror', (error) => runtimeErrors.push(error.message));
    const shared = {
      auth: {
        user: {
          id: 999999,
          name: 'Preview customer',
          email: 'preview@example.test',
          email_verified_at: '2026-11-05',
          role_label: 'Customer',
        },
      },
      flash: { status: null },
      errors: {},
      navigation: [],
      workspaceContext: { cloudWorkspace: false, organizations: [], current: null, mode: 'cloud' },
      productWorkspace: null,
      organizationAssistant: null,
    };
    const message = 'This owner already has an organization with this name. Choose a different name.';
    for (const [component, extra, target, submit] of [
      ['Organizations', { organizations: [] }, '/organizations', 'Create organization'],
      ['Onboarding', { organization: null, needsMfa: false }, '/organizations', 'Create organization'],
      [
        'OrganizationSettings',
        {
          organization: {
            id: 'preview-org',
            name: 'Original business',
            contact_email: null,
            created_at: '2026-11-05',
          },
          canUpdate: true,
        },
        '/organizations/preview-org/settings',
        'Save changes',
      ],
    ] as [string, Record<string, unknown>, string, string][]) {
      const path = '/__organization-name-preview/' + component;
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
      let submissions = 0;
      await page.route(origin + target, (route) => {
        submissions++;
        expect(route.request().postDataJSON().name).toBe('Existing company');
        return route.fulfill({
          status: 200,
          headers: { 'Content-Type': 'application/json', 'X-Inertia': 'true' },
          body: JSON.stringify({ ...initial, props: { ...initial.props, errors: { name: message } } }),
        });
      });
      await page.goto(path);
      const name = page.getByLabel('Organization name', { exact: true });
      await name.fill('Existing company');
      await page.getByRole('button', { name: submit, exact: true }).click();
      await expect(page.getByText(message, { exact: true })).toBeVisible();
      await expect(name).toHaveValue('Existing company');
      await expect(name).toHaveAttribute('aria-invalid', 'true');
      const error = await page.locator('.field-error').boundingBox();
      const input = await name.boundingBox();
      expect(error!.y).toBeGreaterThanOrEqual(input!.y + input!.height);
      expect(submissions).toBe(1);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
      await page.unroute(origin + target);
    }
    expect(runtimeErrors).toEqual([]);
  });
}
