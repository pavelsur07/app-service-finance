// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { act } from 'react';
import { CompanyPicker } from './CompanyPicker';
import { cleanup, render } from '../../../tests/dom';
import type { Companies, SessionState } from './session';
let state: SessionState;
let companies: Companies;
const selectCompany = vi.fn(async () => {});
const refresh = vi.fn(async () => {});
const logout = vi.fn(async () => {});
const getCompanies = vi.fn(async () => companies);
const store = {
  getCompanies,
  selectCompany,
  refresh,
  logout,
  getSnapshot: () => state,
};
vi.mock('../../app/SessionProvider', () => ({
  useSession: () => ({ state, store }),
}));
beforeEach(() => {
  vi.clearAllMocks();
  state = {
    status: 'authenticated',
    busy: false,
    error: null,
    data: {
      user: { id: 'u', email: 'person@company.ru' },
      active_company: null,
      permissions: {
        finance: 'none',
        marketplace: 'none',
        deals: 'none',
        catalog: 'none',
        admin: 'none',
        self_buyouts: 'none',
      },
    },
  };
  companies = {
    data: [
      { id: 'one', name: 'Первая компания' },
      { id: 'two', name: 'Вторая компания' },
    ],
    meta: { page: 1, pages: 1, per_page: 50, total: 2 },
  };
});
afterEach(cleanup);
it('Continue is disabled without a selected radio and selecting does not POST', async () => {
  await render(<CompanyPicker />);
  const button = [...document.querySelectorAll('button')].find(
    (node) => node.textContent === 'Продолжить',
  );
  expect(button?.disabled).toBe(true);
  const radio = document.querySelector<HTMLInputElement>('input[value="two"]');
  expect(radio?.type).toBe('radio');
  await act(async () => radio?.click());
  expect(button?.disabled).toBe(false);
  expect(selectCompany).not.toHaveBeenCalled();
  await act(async () => button?.click());
  expect(selectCompany).toHaveBeenCalledWith('two');
});
it('preselects the current company only when it is on the visible page', async () => {
  if (state.data) state.data.active_company = companies.data[1] ?? null;
  await render(<CompanyPicker />);
  expect(
    document.querySelector<HTMLInputElement>('input[value="two"]')?.checked,
  ).toBe(true);
  expect(document.body.textContent).not.toContain('ИНН');
});
it('keeps the search filter when refreshing the same company context', async () => {
  companies.data = Array.from({ length: 8 }, (_, index) => ({
    id: String(index),
    name: `Компания ${index}`,
  }));
  companies.meta.total = 8;
  await render(<CompanyPicker />);
  const search = document.querySelector<HTMLInputElement>(
    'input[type="search"]',
  );
  expect(search).not.toBeNull();
  await act(async () => {
    Object.getOwnPropertyDescriptor(
      HTMLInputElement.prototype,
      'value',
    )?.set?.call(search, 'Компания 7');
    search?.dispatchEvent(new Event('input', { bubbles: true }));
  });
  expect(document.querySelectorAll('input[type="radio"]')).toHaveLength(1);

  const radio = document.querySelector<HTMLInputElement>('input[type="radio"]');
  const submit = document.querySelector<HTMLButtonElement>('.ds-auth-continue');
  await act(async () => radio?.click());
  expect(submit?.disabled).toBe(false);

  let resolveCompanies: ((result: Companies) => void) | undefined;
  getCompanies.mockImplementationOnce(
    () =>
      new Promise((resolve) => {
        resolveCompanies = resolve;
      }),
  );
  const session = state.data;
  if (!session) throw new Error('Missing test session');
  state = { ...state, data: { ...session } };
  await render(<CompanyPicker />);
  expect(getCompanies).toHaveBeenCalledTimes(2);
  expect(document.querySelector('input[type="search"]')).toBe(search);
  expect(search?.value).toBe('Компания 7');
  expect(document.querySelectorAll('input[type="radio"]')).toHaveLength(1);
  expect(submit?.disabled).toBe(true);
  await act(async () => submit?.click());
  expect(selectCompany).not.toHaveBeenCalled();
  await act(async () => resolveCompanies?.(companies));
  expect(submit?.disabled).toBe(false);

  companies = {
    data: companies.data.slice(0, 7),
    meta: { ...companies.meta, total: 7 },
  };
  state = { ...state, data: { ...session } };
  await render(<CompanyPicker />);
  expect(document.querySelector('input[type="search"]')).toBeNull();
  expect(document.querySelectorAll('input[type="radio"]')).toHaveLength(7);

  companies = {
    data: [...companies.data, { id: '7', name: 'Компания 7' }],
    meta: { ...companies.meta, total: 8 },
  };
  state = { ...state, data: { ...session } };
  await render(<CompanyPicker />);
  expect(
    document.querySelector<HTMLInputElement>('input[type="search"]')?.value,
  ).toBe('');
  expect(document.querySelectorAll('input[type="radio"]')).toHaveLength(8);
});

it.each(['user', 'active company'])(
  'hides the previous list when the %s changes',
  async (changed) => {
    if (!state.data) throw new Error('Missing test session');
    await render(<CompanyPicker />);
    expect(document.querySelectorAll('input[type="radio"]')).toHaveLength(2);
    const first =
      document.querySelector<HTMLInputElement>('input[value="one"]');
    await act(async () => first?.click());
    expect(first?.checked).toBe(true);
    let resolveCompanies: ((result: Companies) => void) | undefined;
    getCompanies.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          resolveCompanies = resolve;
        }),
    );

    const session = state.data;
    state = {
      ...state,
      data:
        changed === 'user'
          ? { ...session, user: { ...session.user, id: 'other' } }
          : { ...session, active_company: companies.data[1] ?? null },
    };
    await render(<CompanyPicker />);
    expect(document.querySelector('input[type="radio"]')).toBeNull();

    await act(async () => resolveCompanies?.(companies));
    expect(document.querySelectorAll('input[type="radio"]')).toHaveLength(2);
    expect(
      document.querySelector<HTMLInputElement>('input[value="one"]')?.checked,
    ).toBe(false);
    expect(
      document.querySelector<HTMLInputElement>('input[value="two"]')?.checked,
    ).toBe(changed === 'active company');
  },
);

it('keeps an outdated list hidden while retrying a failed refresh', async () => {
  await render(<CompanyPicker />);
  if (!state.data) throw new Error('Missing test session');
  getCompanies.mockRejectedValueOnce(
    new Error('Не удалось загрузить компании.'),
  );
  state = { ...state, data: { ...state.data } };
  await render(<CompanyPicker />);
  const retry = [...document.querySelectorAll('button')].find(
    (node) => node.textContent === 'Повторить загрузку компаний',
  );
  expect(retry).toBeDefined();

  let resolveCompanies: ((result: Companies) => void) | undefined;
  getCompanies.mockImplementationOnce(
    () =>
      new Promise((resolve) => {
        resolveCompanies = resolve;
      }),
  );
  await act(async () => retry?.click());
  expect(document.querySelector('input[type="radio"]')).toBeNull();
  expect(document.querySelector('[role="status"]')?.textContent).toBe(
    'Загружаем компании…',
  );
  await act(async () => resolveCompanies?.(companies));
  expect(document.querySelectorAll('input[type="radio"]')).toHaveLength(2);
});

it('a single company continues without an extra selection mutation', async () => {
  companies.data = companies.data.slice(0, 1);
  companies.meta.total = 1;
  const finish = vi.fn();
  await render(<CompanyPicker onContinue={finish} />);
  expect(finish).toHaveBeenCalledOnce();
  expect(selectCompany).not.toHaveBeenCalled();
  expect(document.querySelector('input[type="radio"]')).toBeNull();
});
