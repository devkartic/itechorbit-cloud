import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

for (const theme of ['light', 'dark']) {
  test(`public widget recovers interrupted requests and uses original page references in ${theme}`, async ({ page }, info) => {
    await page.addInitScript(() => {
      const attach = Element.prototype.attachShadow;
      Element.prototype.attachShadow = function (options) {
        const root = attach.call(this, options);
        // Observe the real closed root only in this isolated fixture; production stays closed.
        Object.assign(window, { referenceTestRoot: root });
        return root;
      };
    });
    const headers = {
      'Access-Control-Allow-Origin': 'https://example.test',
      'Access-Control-Allow-Methods': 'POST, OPTIONS',
      'Access-Control-Allow-Headers': 'Content-Type, X-Widget-Session, Authorization, Idempotency-Key',
    };
    let submissions = 0;
    let polls = 0;
    const requestKeys: string[] = [];
    await page.route('**/*', async (route) => {
      const url = new URL(route.request().url());
      if (route.request().method() === 'OPTIONS') {
        await route.fulfill({ status: 204, headers });
      } else if (url.pathname === '/widget/v1/assistant.js') {
        await route.fulfill({
          body: readFileSync(resolve(process.cwd(), 'public/widget/v1/assistant.js')),
          contentType: 'application/javascript',
        });
      } else if (url.pathname === '/widget/v1/sessions') {
        await route.fulfill({
          headers,
          contentType: 'application/json',
          body: JSON.stringify({
            token: `itocw_${'a'.repeat(64)}`,
            expires_in: 600,
            assistant: {
              website_name: 'Example',
              welcome_message: 'How can we help?',
              brand_color: '#7542cc',
              support_url: null,
            },
          }),
        });
      } else if (url.pathname === '/widget/v1/chat') {
        submissions++;
        requestKeys.push(route.request().headers()['idempotency-key']);
        if (submissions === 1) return route.abort('failed');
        await route.fulfill({ status: 202, headers, contentType: 'application/json',
          body: JSON.stringify({ request_id: '01ARZ3NDEKTSV4RRFFQ69G5FAV', status: 'queued' }) });
      } else if (url.pathname === '/widget/v1/chat/status') {
        polls++;
        if (polls === 1) return route.abort('failed');
        await route.fulfill({
          headers,
          contentType: 'application/json',
          body: JSON.stringify({
            message: 'You can email us at help@example.test. [1]',
            evidence: true,
            sources: [
              { title: 'Contact', url: 'https://example.test/contact' },
              { title: 'Contact', url: 'https://example.test/contact' },
              {
                title: 'Cloud index',
                url: 'https://cloud.example.test/organizations/org/chatbots/bot/knowledge?source=record#indexed-reference',
              },
              { title: 'Other website', url: 'https://foreign.test/contact' },
              { title: 'Plain reference' },
            ],
          }),
        });
      } else if (url.origin === 'https://example.test') {
        await route.fulfill({
          contentType: 'text/html',
          body: `<!doctype html><html data-theme="${theme}"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><h1>Example website</h1><script src="https://cloud.example.test/widget/v1/assistant.js" data-assistant-id="01ARZ3NDEKTSV4RRFFQ69G5FAV" defer></script></body></html>`,
        });
      } else await route.fulfill({ status: 404, body: '' });
    });
    await page.goto('https://example.test/');
    await expect
      .poll(() =>
        page.evaluate(() => !!(window as unknown as { referenceTestRoot?: ShadowRoot }).referenceTestRoot),
      )
      .toBe(true);
    await page.evaluate(() => {
      const root = (window as unknown as { referenceTestRoot: ShadowRoot }).referenceTestRoot;
      root.querySelector<HTMLButtonElement>('.io-launcher')!.click();
    });
    await expect
      .poll(() =>
        page.evaluate(
          () =>
            (
              window as unknown as { referenceTestRoot: ShadowRoot }
            ).referenceTestRoot.querySelector<HTMLTextAreaElement>('textarea')?.disabled,
        ),
      )
      .toBe(false);
    await page.evaluate(() => {
      const root = (window as unknown as { referenceTestRoot: ShadowRoot }).referenceTestRoot;
      const input = root.querySelector<HTMLTextAreaElement>('textarea')!;
      input.value = 'How can I get in touch?';
      input.dispatchEvent(new Event('input', { bubbles: true }));
      root.querySelector<HTMLFormElement>('form')!.requestSubmit();
    });
    await expect
      .poll(() =>
        page.evaluate(
          () =>
            (window as unknown as { referenceTestRoot: ShadowRoot }).referenceTestRoot.querySelector(
              '.io-transcript',
            )?.textContent,
        ),
        { timeout: 15000 },
      )
      .toContain('You can email us at help@example.test.');
    const result = await page.evaluate(() => {
      const root = (window as unknown as { referenceTestRoot: ShadowRoot }).referenceTestRoot;
      return {
        theme: root.querySelector<HTMLElement>('.io-assistant')?.dataset.theme,
        links: [...root.querySelectorAll<HTMLAnchorElement>('.io-sources a')].map((a) => ({
          href: a.href,
          target: a.target,
          rel: a.rel,
        })),
        references: root.querySelector('.io-sources')?.textContent,
      };
    });
    expect(submissions).toBe(2);
    expect(polls).toBe(2);
    expect(requestKeys[0]).toBeTruthy();
    expect(requestKeys[1]).toBe(requestKeys[0]);
    expect(result.theme).toBe(theme);
    expect(result.links).toEqual([
      { href: 'https://example.test/contact', target: '_blank', rel: 'noopener noreferrer' },
    ]);
    expect(result.references).toContain('Plain reference');
    await page.screenshot({ path: `${info.outputDir}/widget-references-${theme}.png`, fullPage: true });
  });
}
