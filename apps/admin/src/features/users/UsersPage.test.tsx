// @vitest-environment jsdom
import { act } from 'react';
import { http, HttpResponse } from 'msw';
import { setupServer } from 'msw/node';
import { afterAll, afterEach, beforeAll, expect, test, vi } from 'vitest';
import { App } from '../../app/App';
import { cleanup, fill, input, render } from '../../../tests/dom';
import {
  accounts,
  company,
  details,
  list,
  tokens,
} from '../../../tests/users-fixtures';

const api = new URL('/api/admin/v1', window.location.href).href;
const server = setupServer();
const requests: string[] = [];
let superAdmin = true;
let listFailure = 0;
let aiConnected = false;

beforeAll(() => {
  server.listen({ onUnhandledRequest: 'error' });
  vi.stubGlobal('matchMedia', () => ({
    matches: true,
    addEventListener() {},
    removeEventListener() {},
  }));
  const transport = globalThis.fetch;
  // Node 24 (undici) rejects jsdom's AbortSignal, so the signal is not passed
  // through: cancellation is bridged here and keeps the app's abort semantics.
  vi.stubGlobal('fetch', ((resource, options) => {
    const { signal, ...init } = options ?? {};
    const target =
      typeof resource === 'string'
        ? new URL(resource, window.location.href)
        : resource;
    const aborted = () => new DOMException('Aborted', 'AbortError');
    if (signal?.aborted) {
      return Promise.reject(aborted());
    }
    return new Promise<Response>((resolve, reject) => {
      const onAbort = () => reject(aborted());
      signal?.addEventListener('abort', onAbort, { once: true });
      transport(target, init)
        .then(resolve, reject)
        .finally(() => signal?.removeEventListener('abort', onAbort));
    });
  }) satisfies typeof globalThis.fetch);
  HTMLDialogElement.prototype.showModal ??= function () {
    this.open = true;
  };
  HTMLDialogElement.prototype.close ??= function () {
    this.open = false;
  };
  HTMLElement.prototype.showPopover ??= function () {};
  HTMLElement.prototype.hidePopover ??= function () {};
});

afterEach(async () => {
  await cleanup();
  server.resetHandlers();
  requests.length = 0;
  superAdmin = true;
  listFailure = 0;
  aiConnected = false;
});

afterAll(() => {
  vi.unstubAllGlobals();
  server.close();
});

async function mount(path = '/users') {
  window.history.replaceState(null, '', path);
  server.use(
    http.get(`${api}/session`, () =>
      HttpResponse.json({
        user: accounts.admin,
        access: { admin: true, super_admin: superAdmin },
      }),
    ),
    http.get(`${api}/users`, ({ request }) => {
      const { search, searchParams } = new URL(request.url);
      requests.push(search);
      if (listFailure) {
        return HttpResponse.json(
          { error: { code: 'failed', message: 'Временно недоступно.' } },
          { status: listFailure },
        );
      }
      if (searchParams.get('q') === 'nothing') {
        return HttpResponse.json({
          ...list,
          data: [],
          meta: { ...list.meta, total: 0, pages: 0 },
        });
      }
      return HttpResponse.json(list);
    }),
    http.get(`${api}/users/:id`, ({ params }) =>
      HttpResponse.json(
        params.id === accounts.created.id
          ? { ...details, ...accounts.created }
          : {
              ...details,
              id: String(params.id).toLowerCase(),
              can_change_role: superAdmin,
              cabinets: details.cabinets.map((cabinet) => ({
                ...cabinet,
                ai: { state: aiConnected ? 'on' : 'off' },
              })),
            },
      ),
    ),
    http.get(`${api}/auth/csrf`, () => HttpResponse.json({ tokens })),
  );
  await render(<App />);
}

async function visible(text: string) {
  await vi.waitFor(async () => {
    await act(async () => {});
    expect(document.body.textContent).toContain(text);
  });
}

function button(name: string, root: ParentNode = document) {
  const match = [...root.querySelectorAll<HTMLButtonElement>('button')].find(
    (candidate) =>
      candidate.getAttribute('aria-label') === name ||
      candidate.textContent?.trim() === name,
  );
  if (!match) throw new Error(`Missing button ${name}`);
  return match;
}

async function click(name: string, root?: ParentNode) {
  await act(async () => button(name, root).click());
}

function dialog(title: string) {
  const match = [...document.querySelectorAll('dialog')].find((node) =>
    node.querySelector('h2')?.textContent?.includes(title),
  );
  if (!match) throw new Error(`Missing dialog ${title}`);
  return match;
}

async function navigateHistory(direction: 'back' | 'forward') {
  await act(async () => {
    const popped = new Promise<void>((resolve) =>
      window.addEventListener('popstate', () => resolve(), { once: true }),
    );
    window.history[direction]();
    await popped;
  });
}

test('reads the URL, debounces search, resets page and restores back navigation', async () => {
  await mount('/users?tab=owner&q=шар&page=2');
  await visible(accounts.target.email);
  expect(new URLSearchParams(requests[0]).get('q')).toBe('шар');
  expect(new URLSearchParams(requests[0]).get('page')).toBe('2');
  expect(
    document.querySelector('[aria-selected="true"]')?.textContent,
  ).toContain('Владельцы');

  vi.useFakeTimers();
  try {
    await fill('q', 'nothing');
    expect(new URLSearchParams(location.search).get('q')).toBe('шар');
    await act(async () => vi.advanceTimersByTimeAsync(300));
  } finally {
    vi.useRealTimers();
  }
  await visible('Никого не нашли');
  expect(new URLSearchParams(location.search).get('q')).toBe('nothing');
  expect(new URLSearchParams(location.search).get('page')).toBeNull();
  await click('Сбросить фильтры');
  await visible(accounts.target.email);
  expect(location.search).toBe('');

  await navigateHistory('back');
  await visible('Никого не нашли');
  expect(input('q').value).toBe('nothing');
});

test('row menu opens an addressable card and offers the role dialog', async () => {
  await mount();
  await visible(accounts.target.email);
  await click(`Действия: ${accounts.target.email}`);
  await click('Открыть карточку');
  await visible(company.name);
  expect(new URLSearchParams(location.search).get('user')).toBe(
    accounts.target.id,
  );
  const card = dialog(accounts.target.email);
  expect(
    card.querySelector('[role="switch"]')?.getAttribute('aria-checked'),
  ).toBe('false');
  await click('Изменить', card);
  expect(
    dialog('Роль в системе').querySelector('input:checked'),
  ).toHaveProperty('value', 'ROLE_COMPANY_OWNER');
});

test('ordinary admin cannot see role changes in the row or card', async () => {
  superAdmin = false;
  await mount();
  await visible(accounts.target.email);
  await click(`Действия: ${accounts.target.email}`);
  expect(document.querySelector('[role="menu"]')?.textContent).not.toContain(
    'Изменить роль',
  );
  await click('Открыть карточку');
  await visible('Кабинеты · 1');
  expect(dialog(accounts.target.email).textContent).not.toContain('Изменить');
});

test('AI only changes after confirmation and role failure leaves the dialog open', async () => {
  await mount('/users?user=u1');
  await visible('Кабинеты · 1');
  const card = dialog(accounts.target.email);
  let aiRequests = 0;
  server.use(
    http.put(`${api}/companies/:id/ai-access`, async ({ request }) => {
      aiRequests++;
      aiConnected = true;
      expect(request.headers.get('X-CSRF-Token')).toBe(tokens.ai_access);
      expect(await request.json()).toEqual({ enabled: true });
      return HttpResponse.json({ company_id: company.id, ai: { state: 'on' } });
    }),
    http.put(`${api}/users/:id/role`, async ({ request }) => {
      expect(request.headers.get('X-CSRF-Token')).toBe(tokens.user_role);
      expect(await request.json()).toEqual({ role: 'ROLE_COMPANY_OWNER' });
      return HttpResponse.json(
        { error: { code: 'access_denied', message: 'Роль запрещена.' } },
        { status: 403 },
      );
    }),
  );
  const toggle = card.querySelector<HTMLInputElement>('[role="switch"]');
  expect(toggle?.getAttribute('aria-label')).toBe(
    `ИИ-подсказки для ${company.name}`,
  );
  await act(async () => toggle?.click());
  expect(aiRequests).toBe(0);
  expect(
    card.querySelector('[role="switch"]')?.getAttribute('aria-checked'),
  ).toBe('false');
  await click('Подключить', dialog('Подключить ИИ?'));
  await visible('ИИ подключён');
  expect(aiRequests).toBe(1);
  expect(
    card.querySelector('[role="switch"]')?.getAttribute('aria-checked'),
  ).toBe('true');

  await click('Изменить', card);
  await click('Сохранить', dialog('Роль в системе'));
  await visible('Роль запрещена.');
  expect(dialog('Роль в системе').open).toBe(true);
});

test('account field errors take focus, and success opens the new account', async () => {
  await mount();
  await visible(accounts.target.email);
  let attempts = 0;
  server.use(
    http.post(`${api}/users`, async ({ request }) => {
      attempts++;
      expect(request.headers.get('X-CSRF-Token')).toBe(tokens.account_create);
      expect(await request.json()).toMatchObject({
        email: accounts.created.email,
        password: 'temporary-pass',
        companyName: 'Новая компания',
        businessProfile: 'MARKETPLACE',
        modules: ['marketplace', 'moysklad', 'onec', 'deals', 'loans'],
      });
      return attempts === 1
        ? HttpResponse.json(
            {
              error: {
                code: 'validation_failed',
                message: 'Проверьте форму.',
                fields: { email: 'Email уже занят.' },
              },
            },
            { status: 422 },
          )
        : HttpResponse.json(
            { ...details, ...accounts.created },
            { status: 201 },
          );
    }),
  );
  await click('Добавить аккаунт');
  const create = dialog('Добавить аккаунт');
  await fill('email', accounts.created.email);
  await fill('companyName', 'Новая компания');
  await fill('password', 'temporary-pass');
  await click('Создать аккаунт', create);
  await visible('Email уже занят.');
  expect(document.activeElement).toBe(input('email'));
  expect(input('email').getAttribute('aria-invalid')).toBe('true');
  await click('Создать аккаунт', create);
  await visible('Аккаунт создан');
  expect(new URLSearchParams(location.search).get('user')).toBe(
    accounts.created.id,
  );
  expect(dialog(accounts.created.email).open).toBe(true);
});

test('loads again on retry and routes 401 through the current session', async () => {
  listFailure = 503;
  await mount('/users?q=шар');
  await visible('Временно недоступно.');
  listFailure = 0;
  await click('Повторить');
  await visible(accounts.target.email);
  listFailure = 401;
  await click('Очистить поле');
  await vi.waitFor(async () => {
    await act(async () => {});
    expect(location.pathname).toBe('/login');
    expect(new URLSearchParams(location.search).get('returnTo')).toBe('/users');
    expect(new URLSearchParams(location.search).get('reason')).toBe('expired');
  });
});

test('an older card read cannot overwrite a successful role change', async () => {
  await mount('/users?user=u1');
  await visible('Кабинеты · 1');

  let blockOldRead = true;
  let changed = false;
  let finishedOldRead: (() => void) | undefined;
  const oldRead = new Promise<void>((resolve) => {
    finishedOldRead = resolve;
  });
  const updated = {
    ...details,
    roles: ['ROLE_ADMIN', 'ROLE_USER'],
    role_label: 'Администратор',
  };
  server.use(
    http.get(`${api}/users/:id`, async () => {
      if (blockOldRead) {
        blockOldRead = false;
        await oldRead;
        return HttpResponse.json(details);
      }
      return HttpResponse.json(changed ? updated : details);
    }),
    http.put(`${api}/companies/:id/ai-access`, () =>
      HttpResponse.json({ company_id: company.id, ai: { state: 'on' } }),
    ),
    http.put(`${api}/users/:id/role`, () => {
      changed = true;
      return HttpResponse.json(updated);
    }),
  );

  const card = dialog(accounts.target.email);
  await act(async () =>
    card.querySelector<HTMLInputElement>('[role="switch"]')?.click(),
  );
  await click('Подключить', dialog('Подключить ИИ?'));
  await visible('ИИ подключён');
  await vi.waitFor(() => expect(blockOldRead).toBe(false));
  await click('Изменить', card);
  await click('Сохранить', dialog('Роль в системе'));
  await visible('Роль изменена');
  await act(async () => {
    finishedOldRead?.();
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
  expect(card.querySelector('h3 + section')?.textContent).toContain(
    'Администратор',
  );
});

test.each([403, 404])(
  '%i on card refresh clears the old cabinet data',
  async (status) => {
    await mount('/users?user=u1');
    await visible('Кабинеты · 1');
    server.use(
      http.get(`${api}/users/:id`, () =>
        HttpResponse.json(
          { error: { code: 'access_denied', message: 'Карточка недоступна.' } },
          { status },
        ),
      ),
      http.put(`${api}/companies/:id/ai-access`, () =>
        HttpResponse.json({ company_id: company.id, ai: { state: 'on' } }),
      ),
    );

    const card = dialog(accounts.target.email);
    await act(async () =>
      card.querySelector<HTMLInputElement>('[role="switch"]')?.click(),
    );
    await click('Подключить', dialog('Подключить ИИ?'));
    await visible('Карточка недоступна.');
    expect(document.querySelector('dialog')?.textContent).not.toContain(
      company.name,
    );
    expect(document.querySelector('dialog [role="switch"]')).toBeNull();
  },
);

test('opens a UUID deep link written in uppercase', async () => {
  const uuid = '0192f0a0-0000-7000-8000-00000000a111';
  await mount(`/users?user=${uuid.toUpperCase()}`);
  await visible('Кабинеты · 1');
  expect(dialog(accounts.target.email).open).toBe(true);
});

test('leaving a card through history closes its pending dialog and shows the result on the page', async () => {
  await mount();
  await visible(accounts.target.email);
  await click(accounts.target.email);
  await visible('Кабинеты · 1');
  const card = dialog(accounts.target.email);

  let requested = false;
  let finish: (() => void) | undefined;
  const response = new Promise<void>((resolve) => {
    finish = resolve;
  });
  server.use(
    http.put(`${api}/companies/:id/ai-access`, async () => {
      requested = true;
      await response;
      return HttpResponse.json(
        { error: { code: 'access_denied', message: 'Подключение запрещено.' } },
        { status: 403 },
      );
    }),
  );
  await act(async () =>
    card.querySelector<HTMLInputElement>('[role="switch"]')?.click(),
  );
  await click('Подключить', dialog('Подключить ИИ?'));
  await vi.waitFor(() => expect(requested).toBe(true));

  await navigateHistory('back');
  expect(document.querySelector('dialog')).toBeNull();
  await act(async () => finish?.());
  await visible('Подключение запрещено.');

  await navigateHistory('forward');
  await visible('Кабинеты · 1');
  expect(document.querySelectorAll('dialog')).toHaveLength(1);
  expect(dialog(accounts.target.email).open).toBe(true);
});

test('a history change cancels a pending search draft even when q is the same', async () => {
  await mount('/users?q=шар');
  await visible(accounts.target.email);
  await click('Страница 2');
  expect(new URLSearchParams(location.search).get('page')).toBe('2');
  await fill('q', 'temporary-draft');
  await navigateHistory('back');
  expect(input('q').value).toBe('шар');

  vi.useFakeTimers();
  try {
    await act(async () => vi.advanceTimersByTimeAsync(300));
  } finally {
    vi.useRealTimers();
  }
  expect(new URLSearchParams(location.search).get('q')).toBe('шар');
  expect(requests.some((request) => request.includes('temporary-draft'))).toBe(
    false,
  );
});

test('a forbidden list keeps the cached drawer hidden after a failed history reload', async () => {
  await mount('/users?q=шар&user=u1');
  await visible('Кабинеты · 1');

  listFailure = 403;
  await click('1 новый за 7 дней');
  await visible('Нет доступа');
  expect(document.querySelector('dialog')).toBeNull();

  listFailure = 503;
  await navigateHistory('back');
  await vi.waitFor(() => expect(requests).toHaveLength(3));
  expect(document.querySelector('dialog')).toBeNull();
  expect(document.body.textContent).toContain('Нет доступа');
});

test('opens the registry from its URL and limits link preview to viewing', async () => {
  server.use(
    http.get(`${api}/accounts`, () =>
      HttpResponse.json({
        rows: [
          {
            id: 'a',
            email: 'owner@example.test',
            status: 'partner',
            companies: 2,
            managed: 3,
            clients: 1,
            employees: 2,
          },
        ],
        summary: { total: 1, matches: 1 },
      }),
    ),
    http.get(`${api}/accounts/links`, () =>
      HttpResponse.json({
        missing: 1,
        creating: 1,
        invalid: 0,
        preview: [],
        canEdit: false,
      }),
    ),
  );
  await mount('/accounts?tab=partner');
  await visible('owner@example.test');
  await click('Проверить привязки');
  await visible('Только просмотр');
  expect(document.body.textContent).not.toContain('Начать привязку');
});

test('requires two clicks after preview and refreshes a stale snapshot', async () => {
  let writes = 0;
  server.use(
    http.get(`${api}/accounts`, () =>
      HttpResponse.json({ rows: [], summary: { total: 0, matches: 0 } }),
    ),
    http.get(`${api}/accounts/links`, () =>
      HttpResponse.json({
        missing: 1,
        creating: 1,
        invalid: 0,
        preview: [],
        canEdit: true,
        snapshot: 'version',
      }),
    ),
    http.get(`${api}/auth/csrf`, () =>
      HttpResponse.json({ tokens: { ...tokens, account_manage: 'manage' } }),
    ),
    http.put(`${api}/accounts/links`, async ({ request }) => {
      expect(await request.json()).toEqual({
        count: 1,
        confirm: true,
        snapshot: 'version',
      });
      writes++;
      return HttpResponse.json(
        { error: { code: 'preview_changed', message: 'Изменение' } },
        { status: 409 },
      );
    }),
  );
  await mount('/accounts?id=links');
  await visible('Начать привязку');
  await click('Начать привязку');
  expect(writes).toBe(0);
  await click('Подтвердить привязку всех компаний (1)');
  await visible('Проверьте и подтвердите заново');
  await visible('Начать привязку');
  expect(writes).toBe(1);
});
