import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve, basename } from 'node:path';

const build = resolve(process.cwd(), 'public/build');
const manifest = JSON.parse(readFileSync(resolve(build, 'manifest.json'), 'utf8'));
const organization = { id: 'preview-org', name: 'Upgrade customer' };
const website = { id: 'preview-site', name: 'Customer website', origin: 'https://customer.example.test' };
const limits = {
  websites: 1,
  chatbots: 1,
  monthly_responses: 1000,
  indexed_pages: 50,
  sync_interval_hours: 6,
  api_access: true,
  widget: true,
  conversation_history: true,
  branding: true,
  staff_roles: true,
};
const product = { id: 'product', code: 'ai-chatbot', name: 'AI Assistant' };
const standard = {
  id: 'standard',
  code: 'standard',
  name: 'Standard',
  product,
  billing_cycle: 'monthly',
  version_id: 'standard-version',
  price_minor: 500,
  currency: 'USD',
  is_active: true,
  is_public: true,
  is_purchasable: true,
  limits,
};
const business = {
  ...standard,
  id: 'business',
  code: 'business',
  name: 'Business',
  price_minor: 800,
  limits: { ...limits, monthly_responses: 1500, indexed_pages: 100 },
};
const snapshot = {
  source_plan: 'Standard',
  target_plan: 'Business',
  charge_minor: 150,
  new_price_minor: 800,
  additional_responses: 250,
  renewal_at: '2099-01-01T00:00:00Z',
  old_limits: limits,
  limits: { ...limits, monthly_responses: 1250, indexed_pages: 100 },
};

for (const theme of ['light', 'dark']) {
  test(`upgrade quote and review workflow in ${theme}`, async ({ page, context }, info) => {
    await context.addInitScript((value) => localStorage.setItem('itoc-theme:999999', value), theme);
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const purchase = {
      id: 'quote',
      organization_id: organization.id,
      state: 'quoted',
      total_minor: 150,
      currency: 'USD',
      expires_at: '2098-12-31T00:00:00Z',
      intent: 'change',
      billing_snapshot: { monthly_upgrade: true, plan_name: 'Business', additional_responses: 250 },
      submissions: [],
      review_reason: null,
    };
    const shared = {
      auth: {
        user: {
          id: 999999,
          name: 'Preview user',
          email: 'preview@example.test',
          email_verified_at: '2026-11-13',
          role_label: 'Organization owner',
        },
      },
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
    let props: Record<string, unknown> = {
      ...shared,
      organization,
      website,
      websites: [website],
      canRegisterWebsite: true,
      plans: [standard, business],
      upgradePlans: ['business'],
      purchases: { data: [], prev_page_url: null, next_page_url: null },
      usage: { used: 100, reserved: 1, response_limit: 1000 },
      entitlementHistory: [],
      subscription: {
        id: 'preview-subscription',
        billing_interval: 'monthly',
        price_minor: 500,
        currency: 'USD',
        plan_id: 'standard',
        plan_version_id: 'standard-version',
        plan_name: 'Standard',
        status: 'active',
        access_kind: 'paid',
        period_end: snapshot.renewal_at,
        limits,
      },
      trial: null,
      trialEligible: true,
      trialOffer: { duration_days: 7, responses_total: 100, indexed_pages: 10 },
      setup: { verified: true, canVerify: true, canCreate: true, canView: true, botId: null, approvalPending: false, readiness: null },
      canPurchase: true,
      canManagePlans: false,
      canReview: false,
      canGrant: false,
      organizations: [],
      grantWebsites: [],
      trialStats: null,
    };
    const customerProps = { ...props };
    let component = 'Commerce';
    const payloads: Record<string, unknown>[] = [];
    let mode = 'upgrade';
    let releaseLoading: (() => void) | undefined;
    let paymentError = false;
    const secondWebsite = {
      id: 'second-site',
      name: 'Second website',
      origin: 'https://second.example.test',
    };
    const posts: string[] = [];
    await page.route('**/*', async (route) => {
      const request = route.request();
      const url = new URL(request.url());
      if (url.pathname.startsWith('/build/')) {
        const file = basename(url.pathname);
        await route.fulfill({
          body: readFileSync(resolve(build, 'assets', file)),
          contentType: file.endsWith('.css') ? 'text/css' : 'application/javascript',
        });
        return;
      }
      if (url.pathname.endsWith('/billing/preview')) {
        if (mode === 'error') {
          await route.fulfill({ status: 503, body: 'Unavailable' });
          return;
        }
        if (mode === 'loading')
          await new Promise<void>((resolve) => {
            releaseLoading = resolve;
          });
        const scheduled = mode === 'scheduled';
        const zero = mode === 'zero';
        await route.fulfill({
          contentType: 'application/json',
          body: JSON.stringify({
            monthly_upgrade: !scheduled && mode !== 'yearly',
            scheduled,
            additional_responses: zero ? 0 : 250,
            expires_at: mode === 'expired' ? '2020-01-01T00:00:00Z' : purchase.expires_at,
            quote_token: 'q'.repeat(64),
            subtotal_minor: zero ? 0 : scheduled ? 500 : mode === 'yearly' ? 8250 : 400,
            credit_minor: zero || scheduled ? 0 : 250,
            discount_minor: 0,
            tax_minor: 0,
            total_minor: zero ? 0 : scheduled ? 500 : mode === 'yearly' ? 8000 : 150,
            recurring_minor: scheduled ? 500 : mode === 'yearly' ? 8000 : 800,
            currency: 'USD',
            coverage_start: '2098-12-01',
            coverage_end: snapshot.renewal_at,
            limits: scheduled
              ? limits
              : zero
                ? { ...snapshot.limits, monthly_responses: 1000 }
                : snapshot.limits,
          }),
        });
        return;
      }
      if (url.pathname === '/organizations/preview-org/billing' && request.method() === 'GET') {
        props = {
          ...props,
          website: secondWebsite,
          subscription: null,
          usage: null,
          invoices: [],
          purchases: { data: [], prev_page_url: null, next_page_url: null },
        };
        await route.fulfill({
          status: 200,
          headers: { 'X-Inertia': 'true' },
          contentType: 'application/json',
          body: JSON.stringify({
            component,
            props,
            url: url.pathname + url.search,
            version: null,
            clearHistory: false,
            encryptHistory: false,
          }),
        });
        return;
      }
      if (request.method() === 'POST') {
        posts.push(url.pathname);
        if (url.pathname === '/administration/promotions') payloads.push(request.postDataJSON());
        props = {
          ...props,
          errors:
            paymentError && url.pathname.endsWith('/payment')
              ? { reference: 'Use the reference shown on your payment receipt.' }
              : {},
          purchases: {
            data: [{ ...purchase, state: 'pending_payment' }],
            prev_page_url: null,
            next_page_url: null,
          },
        };
        await route.fulfill({
          status: 200,
          headers: { 'X-Inertia': 'true' },
          contentType: 'application/json',
          body: JSON.stringify({
            component,
            props,
            url: new URL(page.url()).pathname + new URL(page.url()).search,
            version: null,
            clearHistory: false,
            encryptHistory: false,
          }),
        });
        return;
      }
      if (url.pathname === '/preview') {
        const data = JSON.stringify({
          component,
          props,
          url: url.pathname + url.search,
          version: null,
          clearHistory: false,
          encryptHistory: false,
        }).replaceAll('<', '\\u003c');
        await route.fulfill({
          contentType: 'text/html',
          body: `<!doctype html><html data-theme="${theme}"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/build/${manifest['resources/css/app.css'].file}"><script type="module" src="/build/${manifest['resources/js/app.ts'].file}"></script></head><body><div id="app"></div><script data-page="app" type="application/json">${data}</script></body></html>`,
        });
        return;
      }
      await route.fulfill({ status: 404, body: '' });
    });
    await page.goto('/preview');
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await expect(page.getByRole('tab', { name: 'Overview', exact: true })).toHaveAttribute(
      'aria-selected',
      'true',
    );
    await page.getByRole('tab', { name: 'Overview', exact: true }).focus();
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.screenshot({
      path: resolve(
        process.cwd(),
        `../../../deployments/shared/billing-overview-${theme}-${info.project.name}.png`,
      ),
      fullPage: true,
    });
    await page.keyboard.press('ArrowRight');
    await expect(page.getByRole('tab', { name: 'Plans', exact: true })).toBeFocused();
    await expect(page).toHaveURL(/tab=plans/);
    await page.reload();
    await expect(page.getByRole('tab', { name: 'Plans', exact: true })).toHaveAttribute(
      'aria-selected',
      'true',
    );
    await expect(page.getByRole('button', { name: 'Upgrade plan', exact: true })).toHaveCount(1);
    await expect(page.getByRole('button', { name: 'Request monthly purchase', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Upgrade plan', exact: true }).click();
    const comparison = page.getByRole('region', { name: 'Review your change' });
    await expect(comparison.getByText('250 additional responses', { exact: false })).toBeVisible();
    await expect(comparison.locator('.quote-total')).toHaveText('$1.50');
    await expect(comparison.getByRole('row', { name: 'Responses this cycle 1,000 1,250' })).toBeVisible();
    await expect(comparison.getByText('Tax', { exact: true })).toHaveCount(0);
    await expect(comparison.getByText('Discount', { exact: true })).toHaveCount(0);
    await page.locator('.plan-change-panel').screenshot({
      path: resolve(
        process.cwd(),
        `../../../deployments/shared/modern-preview-${theme}-${info.project.name}.png`,
      ),
    });
    await page.getByRole('button', { name: 'Confirm upgrade request', exact: true }).click();
    const evidence = page.getByRole('button', { name: 'Submit evidence', exact: true });
    await expect(page.getByRole('tab', { name: 'Billing history', exact: true })).toHaveAttribute(
      'aria-selected',
      'true',
    );
    await expect(evidence).toBeVisible();
    await expect(evidence).toHaveClass(/button-primary/);
    expect((await evidence.boundingBox())!.height).toBeLessThan(50);
    await evidence.click();
    await expect(page.getByRole('heading', { name: 'Submit payment information' })).toBeVisible();
    expect(posts).toEqual(['/organizations/preview-org/billing/purchases']);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    await page.screenshot({
      path: resolve(process.cwd(), `../../../deployments/shared/upgrade-${theme}-${info.project.name}.png`),
      fullPage: true,
    });

    const choosePlan = async (name: string) => {
      await page.getByRole('combobox', { name: 'New plan', exact: true }).click();
      await page.getByRole('option', { name, exact: true }).click();
    };
    props = {
      ...customerProps,
      subscription: {
        ...(customerProps.subscription as object),
        plan_id: 'business',
        plan_name: 'Business',
        price_minor: 800,
        limits: business.limits,
      },
      indexedUsage: 100,
      usage: { used: 1600, reserved: 0, response_limit: 1500 },
    };
    mode = 'scheduled';
    await page.goto('/preview?tab=overview');
    await choosePlan('Standard');
    await page.getByRole('button', { name: 'Preview change', exact: true }).click();
    await expect(comparison.getByText('At next renewal', { exact: true })).toBeVisible();
    await expect(comparison.getByText('Due at next renewal', { exact: true })).toBeVisible();
    await expect(comparison.getByText('Your 100 indexed pages exceed', { exact: false })).toBeVisible();
    await expect(comparison.getByText('Current response usage exceeds', { exact: false })).toBeVisible();
    await page.getByRole('button', { name: 'Confirm scheduled change', exact: true }).click();
    expect(posts.at(-1)).toBe('/organizations/preview-org/billing/plan-change');

    props = { ...customerProps };
    mode = 'expired';
    await page.goto('/preview?tab=plans');
    await page.getByRole('button', { name: 'Upgrade plan', exact: true }).click();
    await expect(comparison.getByRole('alert')).toContainText('This quote has expired');
    await expect(comparison.getByRole('button', { name: 'Confirm upgrade request' })).toHaveCount(0);
    mode = 'zero';
    await comparison.getByRole('button', { name: 'Refresh quote' }).click();
    await expect(comparison.locator('.quote-total')).toHaveText('$0.00');
    await expect(comparison.getByText('No payment is due.', { exact: false })).toBeVisible();

    mode = 'error';
    await page.getByRole('button', { name: 'Preview change', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('This change is unavailable');
    mode = 'loading';
    await page.getByRole('button', { name: 'Preview change', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('Preparing your plan comparison');
    await expect(page.getByRole('combobox', { name: 'New plan', exact: true })).toBeDisabled();
    releaseLoading?.();
    await expect(comparison).toBeVisible();

    mode = 'yearly';
    await page.getByRole('combobox', { name: 'Billing interval', exact: true }).click();
    await page.getByRole('option', { name: 'Yearly', exact: true }).click();
    await expect(comparison).toHaveCount(0);
    await page.getByRole('button', { name: 'Preview change', exact: true }).click();
    await expect(comparison.locator('.quote-total')).toHaveText('$80.00');
    await expect(comparison.locator('.quote-recurring')).toContainText('/ year');
    await expect(comparison.getByRole('button', { name: 'Confirm plan change', exact: true })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);

    props = {
      ...customerProps,
      invoices: [
        {
          id: 'invoice-1234567890',
          purchase_request_id: purchase.id,
          status: 'paid',
          total_minor: 150,
          currency: 'USD',
          paid_at: '2098-12-01',
        },
      ],
      purchases: {
        data: [{ ...purchase, state: 'pending_payment' }],
        prev_page_url: null,
        next_page_url: null,
      },
    };
    await page.goto('/preview?tab=history&product_website=preview-site');
    await expect(page.getByRole('tab', { name: 'Billing history', exact: true })).toHaveAttribute(
      'aria-selected',
      'true',
    );
    await expect(page.getByRole('link', { name: '#34567890', exact: true })).toHaveAttribute(
      'href',
      '/organizations/preview-org/billing/invoices/invoice-1234567890',
    );
    await page.getByRole('button', { name: 'Submit evidence', exact: true }).click();
    await page.getByLabel('Payment method', { exact: true }).fill('Bank transfer');
    await page.getByLabel('Your reference', { exact: true }).fill('Reference');
    paymentError = true;
    await page.getByRole('button', { name: 'Submit for verification', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('Use the reference shown on your payment receipt.');
    await page.getByRole('tab', { name: 'Plans', exact: true }).click();
    await page.getByRole('tab', { name: 'Billing history', exact: true }).click();
    await expect(
      page.getByRole('heading', { name: 'Submit payment information', exact: true }),
    ).toBeVisible();
    paymentError = false;

    props = { ...customerProps, websites: [website, secondWebsite] };
    await page.goto('/preview?tab=history&product_website=preview-site');
    await page.getByRole('combobox', { name: 'Billing website', exact: true }).click();
    await page.getByRole('option', { name: 'Second website', exact: true }).click();
    await expect(page).toHaveURL(/product_website=second-site/);
    await expect(page).toHaveURL(/tab=history/);
    await expect(page.getByRole('region', { name: 'Website billing context', exact: true })).toContainText(
      'Second website',
    );
    await expect(page.getByRole('heading', { name: 'No billing activity yet', exact: true })).toBeVisible();

    props = { ...customerProps, website: null, websites: [], subscription: null, usage: null };
    await page.goto('/preview');
    await expect(
      page.getByRole('heading', { name: 'Your billing workspace starts here', exact: true }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Browse plans', exact: true }).click();
    await expect(page.getByRole('tab', { name: 'Plans', exact: true })).toHaveAttribute(
      'aria-selected',
      'true',
    );
    await expect(page.getByRole('link', { name: 'Register website to purchase', exact: true })).toHaveCount(
      2,
    );
    await expect(page.getByRole('button', { name: 'Request monthly purchase', exact: true })).toHaveCount(0);

    props = { ...customerProps, subscription: null, usage: null,
      trialOffer: { duration_days: 14, responses_total: 200, indexed_pages: 20 },
      setup: { verified: false, canVerify: true, canCreate: false, canView: true, botId: null, approvalPending: false, readiness: null } };
    await page.goto('/preview');
    await expect(page.getByRole('link', { name: 'Verify website', exact: true })).toBeVisible();
    await page.screenshot({ path: '/tmp/trial-guided-setup.png', fullPage: true });
    await page.getByRole('tab', { name: 'Plans', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Try Standard for 14 days', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Start my trial', exact: true })).toBeDisabled();
    await expect(page.getByText(/200 total responses, 20 indexed pages/)).toBeVisible();
    props = { ...customerProps, subscription: null, usage: null };
    await page.goto('/preview?tab=plans');
    await expect(page.getByRole('button', { name: 'Start my trial', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Request monthly purchase', exact: true })).toHaveCount(2);
    props = {
      ...customerProps,
      subscription: {
        ...(customerProps.subscription as object),
        access_kind: 'trial',
        status: 'trialing',
        price_minor: 0,
      },
      trial: { state: 'active', expires_at: snapshot.renewal_at },
    };
    await page.goto('/preview');
    await expect(page.getByText('Trial access', { exact: true })).toBeVisible();
    await expect(page.getByRole('status')).toContainText('remaining in your trial');

    props = {
      ...customerProps,
      canPurchase: false,
      purchases: {
        data: [{ ...purchase, state: 'pending_payment' }],
        prev_page_url: null,
        next_page_url: null,
      },
    };
    await page.goto('/preview');
    await expect(page.getByRole('heading', { name: 'Change plan', exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Renew coverage', exact: true })).toHaveCount(0);
    await page.getByRole('tab', { name: 'Plans', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Upgrade plan', exact: true })).toHaveCount(0);
    await page.getByRole('tab', { name: 'Billing history', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Submit evidence', exact: true })).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);

    props = {
      ...props,
      organization: null,
      website: null,
      websites: [],
      canPurchase: false,
      canReview: true,
      subscription: null,
      usage: null,
      purchases: {
        data: [{ ...purchase, total_minor: 0, state: 'pending_verification' }],
        prev_page_url: null,
        next_page_url: null,
      },
    };
    await page.reload();
    await expect(page.getByRole('tab')).toHaveCount(0);
    await page.getByRole('button', { name: 'Review payment', exact: true }).click();
    await expect(page.getByText('This upgrade has no payment due.', { exact: false })).toBeVisible();
    await expect(page.getByLabel('Confirmed method')).toHaveCount(0);
    props = {
      ...props,
      canManagePlans: true,
      plans: [{ ...standard, yearly_price_minor: 5029 }, business],
      purchases: {
        data: [{ ...purchase, total_minor: 500, state: 'pending_verification' }],
        prev_page_url: null,
        next_page_url: null,
      },
    };
    await page.reload();
    await page.getByRole('button', { name: 'Review payment', exact: true }).click();
    await page.getByRole('combobox', { name: 'Decision', exact: true }).click();
    await page.getByRole('option', { name: 'Approve verified payment', exact: true }).click();
    await expect(page.getByLabel('Verified amount', { exact: true })).toHaveValue('5.00');
    await expect(page.getByLabel('Verified amount', { exact: true })).toHaveAttribute('step', '0.01');
    await expect(page.locator('#verified-amount-help')).toContainText('$5.00');
    await page.getByLabel('Verified amount', { exact: true }).fill('1.5');
    await page.getByLabel('Confirmed currency', { exact: true }).focus();
    await expect(page.getByLabel('Verified amount', { exact: true })).toHaveValue('1.50');
    await page.getByRole('button', { name: 'Edit Standard', exact: true }).click();
    await expect(page.getByLabel('Monthly price', { exact: true })).toHaveValue('5.00');
    await expect(
      page.getByLabel('Yearly price (leave blank to disable yearly purchases)', { exact: true }),
    ).toHaveValue('50.29');
    await expect(page.locator('#yearly-price')).toHaveAttribute('step', '0.01');
    await page.screenshot({ path: `${info.outputDir}/money-entry-${theme}.png`, fullPage: true });
    component = 'management/Form';
    props = {
      ...shared,
      title: 'Create promotion',
      organization: null,
      context: [],
      back: '/preview',
      target: '/administration/promotions',
      method: 'post',
      json: false,
      help: '',
      submitLabel: 'Save promotion',
      values: { type: 'percentage', value: 5, amount: '' },
      fields: [
        {
          name: 'type',
          label: 'Discount type',
          type: 'select',
          required: true,
          options: [
            { value: 'percentage', label: 'Percentage' },
            { value: 'fixed', label: 'Fixed amount' },
          ],
        },
        {
          name: 'value',
          label: 'Discount percentage',
          type: 'number',
          required: true,
          min: 1,
          max: 100,
          when: { type: 'percentage' },
          omitWhenHidden: true,
        },
        {
          name: 'amount',
          label: 'Discount amount',
          type: 'number',
          required: true,
          min: 0.01,
          max: 1000000,
          step: '0.01',
          when: { type: 'fixed' },
          omitWhenHidden: true,
        },
      ],
    };
    await page.goto('/preview');
    await page.getByRole('combobox', { name: 'Discount type', exact: true }).click();
    await page.getByRole('option', { name: 'Fixed amount', exact: true }).click();
    await expect(page.getByLabel('Discount percentage', { exact: true })).toHaveCount(0);
    await page.getByLabel('Discount amount', { exact: true }).fill('5');
    await page.getByRole('button', { name: 'Save promotion', exact: true }).click();
    await expect.poll(() => payloads.at(-1)?.amount).toBe('5.00');
    expect(payloads.at(-1)).not.toHaveProperty('value');
    await page.goto('/preview');
    await page.getByLabel('Discount percentage', { exact: true }).fill('10');
    await page.getByRole('button', { name: 'Save promotion', exact: true }).click();
    await expect.poll(() => payloads.at(-1)?.value).toBe(10);
    expect(payloads.at(-1)).not.toHaveProperty('amount');
    expect(errors).toEqual([]);
  });
}
