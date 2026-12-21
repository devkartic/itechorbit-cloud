import { assistantParagraphs, assistantReferences } from '../js/lib/assistantReply';
import { requestId } from '../js/lib/requestId';
import appearance from './assistant.css?inline';

// Website widget capabilities contain no dashboard cookies or private API keys.
(() => {
  const script = document.currentScript as HTMLScriptElement | null;
  const assistant = script?.dataset.assistantId || script?.dataset.chatbotId;
  if (!script || !assistant || !/^[0-9a-hjkmnp-tv-z]{26}$/i.test(assistant)) return;
  const endpoint = new URL(script.src).origin;
  const host = document.createElement('div');
  host.setAttribute('aria-label', 'AI Assistant widget');
  document.body.append(host);
  const shadow = host.attachShadow({ mode: 'closed' });
  const style = document.createElement('style');
  style.textContent = appearance;
  const root = document.createElement('div');
  root.className = 'io-assistant';
  const preference = window.matchMedia('(prefers-color-scheme: dark)');
  const updateTheme = () => {
    const requested = script.dataset.theme;
    const selected =
      requested === 'light' || requested === 'dark'
        ? requested
        : document.documentElement.dataset.theme || document.body.dataset.theme;
    root.dataset.theme =
      selected === 'light' || selected === 'dark'
        ? selected
        : document.documentElement.classList.contains('dark') || document.body.classList.contains('dark')
          ? 'dark'
          : document.documentElement.classList.contains('light') || document.body.classList.contains('light')
            ? 'light'
            : preference.matches
              ? 'dark'
              : 'light';
  };
  updateTheme();
  const themeObserver = new MutationObserver(updateTheme);
  for (const target of [document.documentElement, document.body])
    themeObserver.observe(target, { attributes: true, attributeFilter: ['data-theme', 'class'] });
  preference.addEventListener('change', updateTheme);
  shadow.append(style, root);
  function icon(kind: 'star' | 'close' | 'reset' | 'arrow' | 'diagonal' | 'shield') {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', '18');
    svg.setAttribute('height', '18');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.7');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    const paths = {
      star: 'm12 3 2.2 6.8L21 12l-6.8 2.2L12 21l-2.2-6.8L3 12l6.8-2.2L12 3Z',
      close: 'm6 6 12 12M6 18 18 6',
      reset: 'M3 11a9 9 0 1 1 2.7 7M3 4v7h7',
      arrow: 'M12 19V5m-6 6 6-6 6 6',
      diagonal: 'M7 17 17 7M7 7h10v10',
      shield: 'M12 3 4 6v6c0 4 8 9 8 9s8-5 8-9V6l-8-3Z',
    };
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    path.setAttribute('d', paths[kind]);
    svg.append(path);
    return svg;
  }
  function element(tag: string, className: string, text?: string) {
    const value = document.createElement(tag);
    value.className = className;
    if (text) value.textContent = text;
    return value;
  }
  const launcher = document.createElement('button');
  launcher.className = 'io-launcher';
  launcher.type = 'button';
  launcher.style.zIndex = '2147483000';
  const launcherIcon = element('span', 'io-launcher-icon');
  launcherIcon.append(icon('star'));
  const launcherName = element('span', '', 'AI Assistant');
  launcher.append(launcherIcon, launcherName);
  launcher.setAttribute('aria-label', 'AI Assistant');
  launcher.setAttribute('aria-expanded', 'false');
  launcher.setAttribute('aria-controls', 'itech-ai-assistant-panel');
  const panel = element('section', 'io-panel');
  panel.id = 'itech-ai-assistant-panel';
  panel.hidden = true;
  panel.style.zIndex = '2147483001';
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-label', 'AI Assistant');
  const header = element('header', 'io-header');
  const tile = element('span', 'io-brand-icon');
  tile.append(icon('star'));
  const brand = element('div', 'io-brand');
  const name = element('small', '', '');
  const displayName = element('strong', '', 'AI Assistant');
  brand.append(displayName, name);
  const reset = document.createElement('button');
  reset.type = 'button';
  reset.className = 'io-icon';
  reset.title = 'Clear chat';
  reset.setAttribute('aria-label', 'Clear chat');
  reset.append(icon('reset'));
  const close = document.createElement('button');
  close.type = 'button';
  close.className = 'io-icon';
  close.title = 'Close assistant';
  close.setAttribute('aria-label', 'Close assistant');
  close.append(icon('close'));
  header.append(tile, brand, reset, close);
  const content = element('div', 'io-content');
  content.setAttribute('role', 'log');
  content.setAttribute('aria-live', 'polite');
  const welcome = element('div', 'io-welcome');
  const intro = element('p', 'io-intro', 'Hi! Ask me about this website.');
  welcome.append(
    element('p', 'io-eyebrow', 'YOUR WEBSITE, EXPLAINED'),
    element('h2', '', 'How can I help?'),
    intro,
  );
  const prompts = element('div', 'io-prompts');
  for (const question of ['What does this website offer?', 'How can I get in touch?']) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'io-prompt';
    button.append(document.createTextNode(question), icon('diagonal'));
    button.addEventListener('click', () => {
      input.value = question;
      void sendQuestion();
    });
    prompts.append(button);
  }
  welcome.append(prompts);
  content.append(welcome);
  const transcript = element('div', 'io-transcript');
  const status = element('p', 'io-status');
  status.setAttribute('role', 'status');
  status.hidden = true;
  const error = element('p', 'io-error');
  error.setAttribute('role', 'alert');
  error.hidden = true;
  const form = document.createElement('form');
  form.className = 'io-composer';
  const inputWrap = element('div', 'io-input-wrap');
  const input = document.createElement('textarea');
  input.rows = 1;
  input.placeholder = 'Ask about this website…';
  input.maxLength = 2000;
  input.required = true;
  input.setAttribute('aria-label', 'Your question');
  const send = document.createElement('button');
  send.type = 'submit';
  send.className = 'io-send';
  send.title = 'Send message';
  send.setAttribute('aria-label', 'Send');
  send.append(icon('arrow'));
  send.disabled = true;
  inputWrap.append(input, send);
  form.append(inputWrap);
  const footer = element('p', 'io-footer');
  const privacy = element(
    'span',
    '',
    'AI answers may be imperfect. Avoid sharing sensitive information. Answers are based on this website.',
  );
  const support = document.createElement('a');
  support.textContent = 'Contact support';
  support.target = '_blank';
  support.rel = 'noopener noreferrer';
  support.hidden = true;
  privacy.append(document.createTextNode(' '), support);
  footer.append(icon('shield'), privacy);
  panel.append(header, content, status, error, form, footer);
  root.append(launcher, panel);
  let token = '';
  let expires = 0;
  let busy = false;
  let pending: { question: string; id: string } | null = null;
  class WidgetError extends Error {
    constructor(
      message: string,
      readonly code?: string,
    ) {
      super(message);
    }
  }
  const update = () => {
    send.disabled = busy || !input.value.trim();
    input.disabled = busy;
    reset.disabled = busy || !transcript.childElementCount;
  };
  update();
  const json = async (path: string, body: object, headers: Record<string, string> = {}) => {
    for (let attempt = 0; attempt < 3; attempt++) {
      try {
        const response = await fetch(`${endpoint}/widget/v1/${path}`, {
          method: 'POST',
          credentials: 'omit',
          headers: { 'Content-Type': 'application/json', ...headers },
          body: JSON.stringify(body),
          signal: AbortSignal.timeout(170000),
        });
        if ([502, 503, 504].includes(response.status)) {
          throw new WidgetError('Connection interrupted.', 'connection_interrupted');
        }
        const result = await response.json();
        if (!response.ok)
          throw new WidgetError(
            typeof result.error?.message === 'string'
              ? result.error.message
              : 'The assistant is temporarily unavailable. Please try again later.',
            result.error?.code,
          );
        return result;
      } catch (value) {
        const interrupted =
          value instanceof TypeError ||
          (value instanceof DOMException && ['TimeoutError', 'AbortError'].includes(value.name)) ||
          (value instanceof WidgetError && value.code === 'connection_interrupted');
        if (!interrupted) throw value;
        if (attempt === 2)
          throw new WidgetError(
            'Your connection was interrupted. Please check your internet connection and try again.',
            'connection_interrupted',
          );
        // Chat retries reuse the same idempotency key, so a lost response cannot create another answer.
        await new Promise((resolve) => setTimeout(resolve, 1000 * (attempt + 1)));
      }
    }
  };

  async function session() {
    const result = await json('sessions', { assistant_id: assistant });
    token = result.token;
    expires = Date.now() + result.expires_in * 1000;
    intro.textContent = result.assistant.welcome_message;
    name.textContent = result.assistant.website_name || '';
    name.hidden = !name.textContent;
    support.hidden = true;
    if (result.assistant.support_url) {
      try {
        const url = new URL(result.assistant.support_url);
        if (url.protocol === 'https:' && url.origin === location.origin) {
          support.href = url.href;
          support.hidden = false;
        }
      } catch {
        /* Invalid links remain unavailable. */
      }
    }
    if (/^#[a-f0-9]{6}$/i.test(result.assistant.brand_color)) {
      root.style.setProperty('--io-accent', result.assistant.brand_color);
      const rgb = result.assistant.brand_color
        .slice(1)
        .match(/.{2}/g)
        ?.map((v: string) => {
          const n = parseInt(v, 16) / 255;
          return n <= 0.04045 ? n / 12.92 : ((n + 0.055) / 1.055) ** 2.4;
        }) || [0, 0, 0];
      root.style.setProperty(
        '--io-on-accent',
        0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2] > 0.179 ? '#000' : '#fff',
      );
    }
  }
  function addMessage(text: string, user: boolean, sources?: { title: string; url?: string }[]) {
    const message = element('article', `io-message${user ? ' is-user' : ''}`);
    message.append(
      element('strong', '', user ? 'You' : displayName.textContent || 'AI Assistant'),
      ...assistantParagraphs(text, !user && !!sources?.length).map((paragraph) =>
        element('p', '', paragraph),
      ),
    );
    if (sources?.length) {
      const list = element('ul', 'io-sources');
      list.setAttribute('aria-label', 'Website references');
      message.append(element('span', 'io-reference-label', 'References'));
      for (const source of assistantReferences(sources, location.origin, endpoint)) {
        const item = document.createElement('li');
        item.textContent = source.title;
        if (source.url) {
          const link = document.createElement('a');
          link.href = source.url;
          link.textContent = source.title;
          link.target = '_blank';
          link.rel = 'noopener noreferrer';
          item.replaceChildren(link);
        }
        list.append(item);
      }
      message.append(list);
    }
    transcript.append(message);
    content.replaceChildren(transcript);
    content.scrollTop = content.scrollHeight;
  }
  async function sendQuestion() {
    const question = input.value.trim();
    if (!question || busy) return;
    busy = true;
    error.hidden = true;
    status.textContent = 'Typing…';
    status.hidden = false;
    if (pending?.question !== question) {
      pending = { question, id: requestId() };
      addMessage(question, true);
    }
    input.value = '';
    update();
    try {
      if (!token || expires <= Date.now()) await session();
      let result = await json(
        'chat',
        { message: question },
        { Authorization: `Bearer ${token}`, 'Idempotency-Key': pending.id },
      );
      const waitUntil = Date.now() + 420000;
      while (result.request_id && result.status !== 'completed') {
        if (Date.now() > waitUntil)
          throw new WidgetError(
            'The assistant is taking longer than expected. Please try again shortly.',
            'request_in_progress_or_failed',
          );
        status.textContent = 'Typing…';
        await new Promise((resolve) => setTimeout(resolve, 3000));
        result = await json(
          'chat/status',
          { request_id: result.request_id },
          { Authorization: `Bearer ${token}` },
        );
      }
      if (typeof result?.message !== 'string')
        throw new WidgetError('Your reply could not be loaded. Please try again.', 'connection_interrupted');
      pending = null;
      addMessage(result.message, false, result.sources);
    } catch (value) {
      if (
        value instanceof WidgetError &&
        !['request_in_progress_or_failed', 'connection_interrupted'].includes(value.code || '')
      )
        pending = null;
      error.textContent =
        value instanceof Error ? value.message : 'The assistant is unavailable. Please contact support.';
      error.hidden = false;
      input.value = question;
    } finally {
      busy = false;
      status.hidden = true;
      update();
      input.focus();
    }
  }
  const hide = () => {
    panel.hidden = true;
    launcher.setAttribute('aria-expanded', 'false');
    launcher.focus();
  };
  close.addEventListener('click', hide);
  panel.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') hide();
  });
  launcher.addEventListener('click', async () => {
    if (!panel.hidden) {
      hide();
      return;
    }
    panel.hidden = false;
    launcher.setAttribute('aria-expanded', 'true');
    input.focus();
    if (!token && !busy) {
      busy = true;
      status.textContent = 'Starting your conversation…';
      status.hidden = false;
      update();
      try {
        await session();
      } catch (value) {
        error.textContent = value instanceof Error ? value.message : 'Unable to connect.';
        error.hidden = false;
      } finally {
        busy = false;
        status.hidden = true;
        update();
        input.focus();
      }
    }
  });
  input.addEventListener('input', update);
  input.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
      event.preventDefault();
      void sendQuestion();
    }
  });
  reset.addEventListener('click', () => {
    if (busy) return;
    token = '';
    expires = 0;
    transcript.replaceChildren();
    content.replaceChildren(welcome);
    pending = null;
    input.value = '';
    error.hidden = true;
    update();
    input.focus();
  });
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    void sendQuestion();
  });
})();
