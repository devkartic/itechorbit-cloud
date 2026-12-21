import { test, expect } from '@playwright/test';
import { resolve } from 'node:path';

const origin = 'http://cloud.itechorbit.local:18081';
const root = resolve(process.cwd(), '../../..');
// Intercepted HTML has no loopback address classification; this applies only to the test browser.
test.use({
  locale: 'en-GB',
  launchOptions: { args: [`--unsafely-treat-insecure-origin-as-secure=${origin}`] },
});

for (const theme of ['light', 'dark']) {
  test(`product plan catalog and website billing states in ${theme} theme`, async ({
    page,
    context,
  }, info) => {
    await context.grantPermissions(['local-network-access'], { origin });
    await context.addInitScript((theme) => localStorage.setItem('itoc-theme:999999', theme), theme);
    const login = await page.request.get('/login');
    expect(login.ok()).toBe(true);
    const html = await login.text();
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const product = { id: 'assistant-product', code: 'ai-chatbot', name: 'iTechOrbit AI Assistant' };
    const limits = {
      websites: 1,
      chatbots: 1,
      monthly_responses: 1000,
      indexed_pages: 50,
      sync_interval_hours: 6,
      api_access: true,
      widget: true,
      branding: true,
      staff_roles: true,
      conversation_history: true,
    };
    const standard = {
      id: 'standard-plan',
      code: 'standard',
      name: 'Standard',
      billing_cycle: 'monthly',
      product,
      version_id: 'published-standard',
      price_minor: 10050,
      currency: 'USD',
      is_active: true,
      is_public: true,
      is_purchasable: true,
      limits,
    };
    const plans = [
      standard,
      {
        ...standard,
        id: 'business-plan',
        code: 'business',
        name: 'Business',
        price_minor: 13000,
        limits: { ...limits, monthly_responses: 1500, indexed_pages: 100 },
      },
      {
        ...standard,
        id: 'pro-plan',
        code: 'pro',
        name: 'Pro',
        price_minor: null,
        currency: null,
        is_purchasable: false,
        limits: { ...limits, monthly_responses: 2000, indexed_pages: 150 },
      },
    ];
    const organization = { id: 'preview-org', name: 'Customer organization' };
    const first = { id: 'website-a', name: 'First website', origin: 'https://first.example.test' };
    const second = { id: 'website-b', name: 'Second website', origin: 'https://second.example.test' };
    const user = {
      id: 999999,
      name: 'Preview customer',
      email: 'preview@example.test',
      email_verified_at: '2026-11-05' as string | null,
      role_label: 'Customer',
    };
    const shared = {
      auth: { user },
      flash: { status: null },
      errors: {},
      navigation: [],
      workspaceContext: {
        cloudWorkspace: false,
        organizations: [organization],
        current: organization,
        mode: 'organization',
      },
      productWorkspace: null,
      organizationAssistant: null,
    };
    const billing = {
      organization,
      website: null,
      websites: [],
      canRegisterWebsite: true,
      plans,
      purchases: { data: [], prev_page_url: null, next_page_url: null },
      usage: null,
      entitlementHistory: [],
      subscription: null,
      trial: null,
      trialEligible: true,
      trialOffer: { duration_days: 7, responses_total: 100, indexed_pages: 10 },
      setup: { verified: true, canVerify: true, canCreate: true, canView: true, botId: null, approvalPending: false, readiness: null },
      trialStats: null,
      canPurchase: true,
      canManagePlans: false,
      canReview: false,
      canGrant: false,
      organizations: [],
      grantWebsites: [],
    };
    let currentPage: Record<string, unknown>;
    const render = async (mode: string, component: string, extra: Record<string, unknown>) => {
      const path = '/__catalog-preview/' + mode + (component === 'Commerce' ? '?tab=plans' : '');
      currentPage = {
        component,
        props: { ...shared, ...extra },
        url: path,
        version: null,
        clearHistory: false,
        encryptHistory: false,
      };
      const body = html.replace(
        /(<script[^>]*data-page="app"[^>]*>)[\s\S]*?(<\/script>)/,
        (_, open, close) => open + JSON.stringify(currentPage).replaceAll('<', '\\u003c') + close,
      );
      expect(body).not.toBe(html);
      await page.route(origin + path, (route) =>
        route.fulfill({ status: 200, contentType: 'text/html', body }),
      );
      await page.goto(path);
      await expect(page.locator('.plan-card').first()).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    };
    const checkCards = async () => {
      await expect(page.locator('.plan-card')).toHaveCount(3);
      await expect(page.getByRole('heading', { name: product.name, exact: true })).toBeVisible();
      await expect(page.locator('.plan-card').first()).toContainText(product.name);
      await expect(page.locator('.plan-card').first().locator('.plan-price strong')).toHaveText('$100.50');
      await expect(page.locator('.plan-card').last()).toContainText('Pricing unavailable');
      await expect(page.getByText(/minor units/)).toHaveCount(0);
      const heading = page.locator('.product-plan-heading');
      const title = await heading.locator('h2').boundingBox();
      const description = await heading.locator(':scope > p').boundingBox();
      expect(description!.y).toBeGreaterThanOrEqual(title!.y + title!.height);
      expect(Math.abs(description!.x - title!.x)).toBeLessThanOrEqual(1);
      expect(Math.abs(description!.width - (await heading.boundingBox())!.width)).toBeLessThanOrEqual(1);
    };
    await render('catalog', 'Plans', { plans });
    await checkCards();
    await page.screenshot({
      path: resolve(root, `deployments/shared/product-plans-${info.project.name}-${theme}.png`),
      fullPage: true,
    });
    if (info.project.name === 'desktop') {
      const positions = await page
        .locator('.plan-card')
        .evaluateAll((cards) => cards.map((card) => card.getBoundingClientRect().y));
      expect(new Set(positions).size).toBe(1);
      const sizes = await page
        .locator('.plan-card')
        .evaluateAll((cards) => cards.map((card) => card.getBoundingClientRect().height));
      expect(Math.max(...sizes)).toBeLessThan(640);
      const gaps = await page.locator('.plan-card').evaluateAll((cards) =>
        cards.map((card) => {
          const features = card.querySelector('.plan-features')!.getBoundingClientRect();
          const actions = card.querySelector('.plan-card-actions')!.getBoundingClientRect();
          return actions.top - features.bottom;
        }),
      );
      expect(Math.max(...gaps)).toBeLessThanOrEqual(20);
    }

    await render('zero-websites', 'Commerce', billing);
    await checkCards();
    await expect(
      page.getByRole('heading', { name: 'Register a website to purchase', exact: true }),
    ).toBeVisible();
    await expect(page.getByRole('button', { name: 'Request monthly purchase', exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Start my trial', exact: true })).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Purchase requests', exact: true })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Register website', exact: true })).toHaveAttribute(
      'href',
      '/organizations/preview-org/products/ai-assistant',
    );
    await page.screenshot({
      path: resolve(root, `deployments/shared/billing-zero-websites-${info.project.name}-${theme}.png`),
      fullPage: true,
    });

    await render('one-website', 'Commerce', { ...billing, website: first, websites: [first] });
    await expect(page.getByRole('region', { name: 'Website billing context' })).toContainText(first.name);
    await expect(page.getByRole('combobox', { name: 'Billing website', exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Request monthly purchase', exact: true })).toHaveCount(3);
    await expect(
      page
        .locator('.plan-card')
        .last()
        .getByRole('button', { name: 'Request monthly purchase', exact: true }),
    ).toBeDisabled();

    await render('multiple-websites', 'Commerce', { ...billing, websites: [first, second] });
    await expect(page.getByRole('button', { name: 'Request monthly purchase', exact: true })).toHaveCount(0);
    let submitted: Record<string, unknown> | null = null;
    await page.route(origin + '/organizations/preview-org/billing**', async (route) => {
      const request = route.request();
      if (request.method() === 'POST') {
        expect(new URL(request.url()).pathname).toBe('/organizations/preview-org/billing/purchases');
        submitted = request.postDataJSON();
      }
      const next = {
        ...currentPage,
        url: '/organizations/preview-org/billing?product_website=website-b&tab=plans',
        props: {
          ...shared,
          ...billing,
          website: second,
          websites: [first, second],
          flash: {
            status: submitted ? 'Purchase request created; paid access awaits verified approval.' : null,
          },
        },
      };
      await route.fulfill({
        status: 200,
        headers: { 'Content-Type': 'application/json', 'X-Inertia': 'true' },
        body: JSON.stringify(next),
      });
    });
    await page.getByRole('combobox', { name: 'Billing website', exact: true }).click();
    await page.getByPlaceholder('Search options…').fill('Second');
    await expect(page.getByRole('option', { name: first.name, exact: true })).toHaveCount(0);
    await page.getByRole('option', { name: second.name, exact: true }).click();
    await expect(page).toHaveURL(/product_website=website-b/);
    await expect(page.getByRole('region', { name: 'Website billing context' })).toContainText(second.name);
    page.once('dialog', (dialog) => dialog.accept());
    await page
      .locator('.plan-card')
      .first()
      .getByRole('button', { name: 'Request monthly purchase', exact: true })
      .click();
    await expect(page.getByRole('status')).toContainText('Purchase request created');
    expect(submitted).toMatchObject({ website_id: second.id, plan_id: standard.id });
    await page.unroute(origin + '/organizations/preview-org/billing**');

    await render('read-only', 'Commerce', {
      ...billing,
      website: first,
      websites: [first],
      canPurchase: false,
      canRegisterWebsite: false,
    });
    await expect(page.getByRole('button', { name: 'Request monthly purchase', exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Start my trial', exact: true })).toHaveCount(0);

    await render('administration', 'Commerce', { ...billing, organization: null, canManagePlans: true });
    await page.getByRole('button', { name: 'Edit Standard', exact: true }).click();
    await expect(page.getByLabel('Monthly price', { exact: true })).toHaveValue('100.50');

    await render('current-plan', 'Commerce', {
      ...billing,
      website: first,
      websites: [first],
      subscription: {
        plan_id: standard.id,
        plan_version_id: standard.version_id,
        plan_name: standard.name,
        status: 'active',
        access_kind: 'paid',
        period_end: '2099-01-01',
        limits,
      },
    });
    await expect(page.locator('.plan-card--current')).toHaveCount(1);
    await expect(page.locator('.plan-card--current')).toContainText('Current plan');

    await render('unverified-catalog', 'Plans', {
      plans,
      auth: { user: { ...user, email_verified_at: null } },
    });
    await expect(page.getByRole('region', { name: 'Email verification', exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Verify email to continue', exact: true })).toHaveCount(3);

    const extraProduct = { id: 'other-product', code: 'another-product', name: 'Another product' };
    await render('multiple-products', 'Plans', {
      plans: [
        ...plans,
        {
          ...standard,
          id: 'other-plan',
          product: extraProduct,
          name: 'A plan with a longer descriptive name for teams',
          limits: { monthly_responses: 500, indexed_pages: 10 },
        },
      ],
    });
    await expect(page.getByRole('region', { name: 'Another product plans', exact: true })).toBeVisible();
    await expect(page.getByRole('region', { name: product.name + ' plans', exact: true })).toBeVisible();
    expect(errors).toEqual([]);
  });
}
