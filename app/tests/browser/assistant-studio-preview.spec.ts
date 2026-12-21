import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { basename, resolve } from 'node:path';
const build = resolve(process.cwd(), 'public/build');
const manifest = JSON.parse(readFileSync(resolve(build, 'manifest.json'), 'utf8'));
for (const theme of ['light', 'dark']) {
  test(`assistant coverage and verified reply in ${theme}`, async ({ page, context }, info) => {
    await context.addInitScript((value) => localStorage.setItem('itoc-theme:999999', value), theme);
    const styles = [
      ...new Set([manifest['resources/css/app.css'].file, ...(manifest['resources/js/app.ts'].css || [])]),
    ]
      .map((href) => `<link rel="stylesheet" href="/build/${href}">`)
      .join('');
    const organization = { id: 'preview-org', name: 'Preview organization' };
    const props = {
      auth: {
        user: {
          id: 999999,
          name: 'Preview user',
          email: 'preview@example.test',
          email_verified_at: '2026-11-14',
        },
      },
      errors: {},
      flash: {},
      navigation: [],
      productWorkspace: null,
      organizationAssistant: null,
      workspaceContext: {
        cloudWorkspace: false,
        organizations: [organization],
        current: organization,
        mode: 'organization',
      },
      organization,
      chatbot: {
        id: 'preview-bot',
        public_id: 'preview',
        name: 'Example AI Assistant',
        welcome_message: 'How can we help?',
        brand_color: '#7542cc',
        status: 'draft',
        support_url: null,
      },
      website: { id: 'preview-site', name: 'Example', origin: 'https://example.test' },
      readiness: {
        ai_configured: true,
        subscription_active: true,
        widget_included: true,
        website_verified: true,
        knowledge: { total: 10, ready: 10 },
        can_publish: true,
      },
      permissions: { 'knowledge.view': true },
      canPreview: true,
      crawlingEnabled: true,
      embedCode: '',
      syncProgress: {
        state: 'completed',
        percent: 100,
        poll: false,
        checked: 13,
        discovered: 13,
        saved: 10,
        limit: 50,
        crawl_percent: 100,
        updated_at: null,
        index: { total: 10, ready: 10, pending: 0, failed: 0, waiting: 0, percent: 100 },
        coverage: { skipped: 2, failed: 1, truncated: 1 },
      },
    };
    let assistantConfig: Record<string, unknown> | null = null;
    let release: (() => void) | undefined;
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/*', async (route) => {
      const url = new URL(route.request().url());
      if (url.pathname.startsWith('/build/')) {
        const file = basename(url.pathname);
        await route.fulfill({
          body: readFileSync(resolve(build, 'assets', file)),
          contentType: file.endsWith('.css') ? 'text/css' : 'application/javascript',
        });
      } else if (route.request().method() === 'POST' && url.pathname.endsWith('/preview')) {
        await new Promise<void>((resolve) => {
          release = resolve;
        });
        await route.fulfill({
          contentType: 'application/json',
          body: JSON.stringify({
            id: 'preview-answer',
            message: 'You can email us at help@example.test. [1]',
            evidence: true,
            response_units: 1,
            sources: [
              { title: 'Contact', url: 'https://example.test/contact' },
              { title: 'Contact', url: 'https://example.test/contact' },
              {
                title: 'Indexed record',
                url: 'http://cloud.itechorbit.local:18081/organizations/preview-org/chatbots/preview-bot/knowledge?source=private#indexed-reference',
              },
              { title: 'Other website', url: 'https://foreign.test/contact' },
              { title: 'Unavailable reference' },
            ],
          }),
        });
      } else if (url.pathname === '/preview') {
        const data = JSON.stringify({
          component: 'ChatbotStudio',
          props: { ...props, organizationAssistant: assistantConfig },
          url: '/preview',
          version: null,
          clearHistory: false,
          encryptHistory: false,
        }).replaceAll('<', '\\u003c');
        await route.fulfill({
          contentType: 'text/html',
          body: `<!doctype html><html data-theme="${theme}"><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles}<script type="module" src="/build/${manifest['resources/js/app.ts'].file}"></script></head><body><div id="app"></div><script data-page="app" type="application/json">${data}</script></body></html>`,
        });
      } else await route.fulfill({ status: 404, body: '' });
    });
    await page.goto('/preview');
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await expect(page.locator('.io-header')).toHaveCSS('display', 'flex');
    await expect(page.getByText('Review website coverage', { exact: true })).toBeVisible();
    await expect(page.getByRole('status').filter({ hasText: 'Review website coverage' })).toContainText(
      '2 pages skipped',
    );
    await page.getByLabel('Your question', { exact: true }).fill('How can I get in touch?');
    await page.getByRole('button', { name: 'Send', exact: true }).click();
    await expect(page.getByText('Replying…', { exact: true })).toBeVisible();
    await expect.poll(() => !!release).toBe(true);
    release!();
    await expect(page.getByRole('log')).toContainText('You can email us at help@example.test.');
    await expect(page.getByText('Replying…', { exact: true })).toHaveCount(0);
    const reference = page.getByRole('link', { name: 'Contact', exact: true });
    await expect(reference).toHaveCount(1);
    await expect(reference).toHaveAttribute('href', 'https://example.test/contact');
    await expect(reference).toHaveAttribute('target', '_blank');
    await expect(reference).toHaveAttribute('rel', 'noopener noreferrer');
    await expect(page.getByRole('link', { name: 'Indexed record', exact: true })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Other website', exact: true })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Unavailable reference', exact: true })).toHaveCount(0);
    await expect(page.getByText('References', { exact: true })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    await page.screenshot({ path: `${info.outputDir}/assistant-${theme}.png`, fullPage: true });
    assistantConfig = {
      enabled: true,
      organization,
      canChat: true,
      setupUrl: '/preview',
      notice: '',
      chatbot: {
        id: 'preview-bot',
        name: 'Example AI Assistant',
        website_name: 'Example',
        website_origin: 'https://example.test',
        welcome_message: 'How can we help?',
      },
    };
    await page.reload();
    await page.getByRole('button', { name: 'AI Assistant', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'AI Assistant', exact: true });
    release = undefined;
    await dialog.getByLabel('Your question', { exact: true }).fill('How can I get in touch?');
    await dialog.getByRole('button', { name: 'Send', exact: true }).click();
    await expect.poll(() => !!release).toBe(true);
    release!();
    await expect(dialog.getByRole('log')).toContainText('You can email us at help@example.test.');
    await expect(dialog.getByRole('link', { name: 'Contact', exact: true })).toHaveCount(1);
    await expect(dialog.getByRole('link', { name: 'Contact', exact: true })).toHaveAttribute(
      'href',
      'https://example.test/contact',
    );
    await expect(dialog.getByRole('link', { name: 'Contact', exact: true })).toHaveAttribute(
      'target',
      '_blank',
    );
    await expect(dialog.getByRole('link', { name: 'Indexed record', exact: true })).toHaveCount(0);
    expect(errors).toEqual([]);
  });
}
