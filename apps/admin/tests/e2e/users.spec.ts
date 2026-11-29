import { expect, test, type Page, type TestInfo } from '@playwright/test';
import type { UserCard, UserRow } from '../../src/features/users/types';
import {
  accounts,
  company,
  details,
  list,
  row,
  tokens,
} from '../users-fixtures';

const catalogue = [
  ['irina', 'ИП Третьякова Т. В.', 'Сотрудник'],
  ['marketing', 'ИП Третьякова Т. В.', 'Владелец'],
  ['kiva', '1С:Бухобслуживание', 'Владелец'],
  ['finance', 'ООО «Финторг»', 'Владелец'],
  ['olga', 'ООО «Ромашка»', 'Сотрудник'],
  ['demo-wb', '', 'Без роли'],
  ['office', 'ООО «Шарики детям»', 'Владелец'],
  ['admin', 'ООО «Ваш Финдир»', 'Супер-администратор'],
  ['sales', 'ООО «Мебель Маркет»', 'Владелец'],
  ['test-ozon', '', 'Без роли'],
  ['contact', 'ООО «Ещё кабинет»', 'Владелец'],
];

async function useUsersApi(page: Page) {
  const user: UserCard = structuredClone(details);
  const users: UserRow[] = [
    structuredClone(row),
    ...catalogue.map(([email, name, role], index): UserRow => ({
      ...row,
      id: `seed-${index}`,
      email: `${email}@example.test`,
      is_new: false,
      is_me: email === 'admin',
      roles: email === 'admin' ? ['ROLE_SUPER_ADMIN'] : ['ROLE_USER'],
      role_label: role ?? 'Без роли',
      first_cabinet: name
        ? { ...company, id: `seed-cabinet-${index}`, name }
        : null,
      cabinets_total: name ? 1 : 0,
      tariff_summary: name
        ? { status: 'active', label: 'Базовый · до 10.12.2026' }
        : { status: 'none', label: 'Нет тарифа' },
      ai_summary: {
        state: name && index % 2 === 0 ? 'on' : 'off',
        total: name ? 1 : 0,
        on: name && index % 2 === 0 ? 1 : 0,
      },
    })),
  ];
  let created: UserCard | null = null;
  await page.route('**/api/admin/v1/**', async (route) => {
    const request = route.request();
    const { pathname, searchParams } = new URL(request.url());
    const path = pathname.replace('/api/admin/v1', '');
    if (path === '/session') {
      return route.fulfill({
        json: {
          user: accounts.admin,
          access: { admin: true, super_admin: true },
        },
      });
    }
    if (path === '/auth/csrf') return route.fulfill({ json: { tokens } });
    if (path === '/users' && request.method() === 'GET') {
      const query = searchParams.get('q')?.toLocaleLowerCase('ru-RU');
      const matches = users.filter(
        (row) =>
          !query ||
          [row.email, row.first_cabinet?.name, row.first_cabinet?.inn].some(
            (value) => value?.toLocaleLowerCase('ru-RU').includes(query),
          ),
      );
      const isOwner = (row: UserRow) => row.role_label === 'Владелец';
      const filtered =
        searchParams.get('tab') === 'owner' ? matches.filter(isOwner) : matches;
      return route.fulfill({
        json: {
          ...list,
          data: filtered,
          counts: query
            ? {
                ...list.counts,
                all: matches.length,
                owner: matches.filter(isOwner).length,
              }
            : list.counts,
          meta: {
            ...list.meta,
            ...(query
              ? { total: filtered.length, pages: filtered.length ? 1 : 0 }
              : {}),
          },
        },
      });
    }
    if (path === `/users/${user.id}`) return route.fulfill({ json: user });
    if (created && path === `/users/${created.id}`)
      return route.fulfill({ json: created });
    if (path === `/companies/${company.id}/ai-access`) {
      expect(request.headers()['x-csrf-token']).toBe(tokens.ai_access);
      const { enabled } = request.postDataJSON() as { enabled: boolean };
      const state = enabled ? 'on' : 'off';
      user.cabinets = user.cabinets.map((cabinet) => ({
        ...cabinet,
        ai: { state },
      }));
      const target = users.find(({ id }) => id === user.id);
      if (target) target.ai_summary = { state, on: enabled ? 1 : 0, total: 1 };
      return route.fulfill({ json: { company_id: company.id, ai: { state } } });
    }
    if (path === `/users/${user.id}/role`) {
      expect(request.headers()['x-csrf-token']).toBe(tokens.user_role);
      expect(request.postDataJSON()).toEqual({ role: 'ROLE_ADMIN' });
      user.roles = ['ROLE_ADMIN', 'ROLE_USER'];
      user.role_label = 'Администратор';
      const target = users.find(({ id }) => id === user.id);
      if (target) {
        target.roles = user.roles;
        target.role_label = user.role_label;
      }
      return route.fulfill({ json: user });
    }
    if (path === '/users' && request.method() === 'POST') {
      expect(request.headers()['x-csrf-token']).toBe(tokens.account_create);
      const { email, companyName, businessProfile } =
        request.postDataJSON() as {
          email: string;
          companyName: string;
          businessProfile: string;
        };
      if (email === accounts.target.email) {
        return route.fulfill({
          status: 422,
          json: {
            error: {
              code: 'validation_failed',
              message: 'Проверьте поля формы.',
              fields: { email: 'Этот email уже занят.' },
            },
          },
        });
      }
      expect(businessProfile).toBe('MARKETPLACE');
      created = {
        ...details,
        ...accounts.created,
        email,
        cabinets: details.cabinets.map((cabinet) => ({
          ...cabinet,
          name: companyName,
        })),
      };
      users.unshift({
        ...row,
        ...accounts.created,
        first_cabinet: { ...company, name: companyName },
      });
      return route.fulfill({ status: 201, json: created });
    }
    return route.fulfill({
      status: 404,
      json: { error: { code: 'not_found', message: 'Не найдено.' } },
    });
  });
}

async function screenshot(page: Page, testInfo: TestInfo, name: string) {
  await page.screenshot({
    path: testInfo.outputPath(`admin-users-${name}-1440.png`),
    animations: 'disabled',
  });
}

test.describe('Users, desktop 1440', () => {
  test.beforeEach(async ({ page }, testInfo) => {
    test.skip(
      testInfo.project.name !== 'desktop',
      'Экран админки проверяется на desktop.',
    );
    await page.setViewportSize({ width: 1440, height: 1050 });
    await useUsersApi(page);
  });

  test('search, tabs, row menu, drawer, AI and role with keyboard focus return', async ({
    page,
  }, testInfo) => {
    await page.goto('/users');
    const email = page.getByRole('button', {
      name: accounts.target.email,
      exact: true,
    });
    await expect(email).toBeVisible();
    await expect(
      page.getByRole('link', { name: /Пользователи/ }),
    ).toContainText('26');
    await screenshot(page, testInfo, 'list');

    const search = page.getByRole('searchbox', { name: 'Поиск пользователей' });
    await page.keyboard.press('/');
    await expect(search).toBeFocused();
    await search.fill(company.inn);
    await expect(page).toHaveURL(/q=770827423589/);
    const owners = page.getByRole('tab', { name: /Владельцы/ });
    await owners.click();
    await expect(page).toHaveURL(/tab=owner/);
    await expect(owners).toHaveAttribute('aria-selected', 'true');
    await page.goBack();
    await expect(page.getByRole('tab', { name: /^Все / })).toHaveAttribute(
      'aria-selected',
      'true',
    );

    const actions = page.getByRole('button', {
      name: `Действия: ${accounts.target.email}`,
    });
    await actions.press('ArrowDown');
    await expect(
      page.getByRole('menuitem', { name: 'Открыть карточку' }),
    ).toBeFocused();
    await screenshot(page, testInfo, 'menu');
    await page.keyboard.press('Escape');
    await expect(actions).toBeFocused();
    await email.click();
    const card = page.getByRole('dialog', { name: accounts.target.email });
    await expect(card).toBeVisible();
    await expect(page).toHaveURL(/user=u1/);
    await expect(card).toHaveCSS('width', '680px');
    await screenshot(page, testInfo, 'card');

    const toggle = card.getByRole('switch', {
      name: `ИИ-подсказки для ${company.name}`,
    });
    await toggle.click();
    const ai = page.getByRole('dialog', { name: 'Подключить ИИ?' });
    await expect(ai.getByRole('button', { name: 'Отмена' })).toBeFocused();
    await expect(toggle).not.toBeChecked();
    await screenshot(page, testInfo, 'ai');
    await ai.getByRole('button', { name: 'Подключить', exact: true }).click();
    await expect(toggle).toBeChecked();
    await expect(toggle).toBeFocused();

    await card.getByRole('button', { name: 'Изменить', exact: true }).click();
    const role = page.getByRole('dialog', { name: 'Роль в системе' });
    await expect(
      role.getByRole('radio', { name: /Владелец компании/ }),
    ).toBeFocused();
    await screenshot(page, testInfo, 'role');
    await role.getByRole('radio', { name: /^Администратор/ }).check();
    await role.getByRole('button', { name: 'Сохранить' }).click();
    await expect(
      card.getByText('Администратор', { exact: true }),
    ).toBeVisible();
    await expect(
      card.getByRole('button', { name: 'Изменить', exact: true }),
    ).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(card).toHaveCount(0);
    await expect(email).toBeFocused();
    await expect(page).not.toHaveURL(/user=/);

    await search.fill('missing-user');
    await expect(
      page.getByRole('heading', { name: 'Никого не нашли' }),
    ).toBeVisible();
    await screenshot(page, testInfo, 'empty');
    await page.getByRole('button', { name: 'Сбросить фильтры' }).click();
    await expect(email).toBeVisible();
  });

  test('account creation shows field errors, then opens the new account', async ({
    page,
  }, testInfo) => {
    await page.goto('/users');
    await page.getByRole('button', { name: 'Добавить аккаунт' }).click();
    const modal = page.getByRole('dialog', { name: 'Добавить аккаунт' });
    const email = modal.getByLabel('Email');
    await expect(email).toBeFocused();
    await email.fill(accounts.target.email);
    await modal.getByLabel('Название компании').fill('ООО «Новая компания»');
    await modal.getByLabel('Временный пароль').fill('local-e2e-pass');
    const create = modal.getByRole('button', { name: 'Создать аккаунт' });
    await create.click();
    await expect(modal.getByText('Этот email уже занят.')).toBeVisible();
    await expect(email).toBeFocused();
    await expect(email).toHaveAttribute('aria-invalid', 'true');
    await screenshot(page, testInfo, 'account-error');

    await email.fill(accounts.created.email);
    await create.click();
    const card = page.getByRole('dialog', { name: accounts.created.email });
    await expect(card.getByText('ООО «Новая компания»')).toBeVisible();
    await expect(
      card.getByRole('status').filter({ hasText: 'Аккаунт создан' }),
    ).toBeVisible();
    await expect(page).toHaveURL(/user=new/);
  });

  test('text contrast on the users screen', async ({ page }) => {
    await page.goto('/users');
    await expect(
      page.getByRole('button', { name: accounts.target.email, exact: true }),
    ).toBeVisible();
    const ratios = await page.evaluate(() => {
      function luminance(color: string) {
        const [r = 0, g = 0, b = 0] = (color.match(/[\d.]+/g) ?? [])
          .map(Number)
          .map((value) => {
            const channel = value / 255;
            return channel <= 0.04045
              ? channel / 12.92
              : ((channel + 0.055) / 1.055) ** 2.4;
          });
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
      }
      const selectors = [
        'main h1',
        'main button[type="button"].btn-primary',
        'main [role="tab"]',
        'main th[aria-sort]',
        'main [data-user-email]',
        'main tbody td:nth-child(3) > span',
        'main tbody td:nth-child(4) > span',
        'main tbody td:nth-child(5)',
      ];
      return selectors.map((selector) => {
        const nodes = [
          ...document.querySelectorAll<HTMLElement>(selector),
        ].filter((node) => node.checkVisibility());
        if (nodes.length === 0)
          throw new Error(`No visible text for ${selector}`);
        return [
          selector,
          Math.min(
            ...nodes.map((node) => {
              const foreground = luminance(getComputedStyle(node).color);
              let background = 1;
              for (
                let current: HTMLElement | null = node;
                current;
                current = current.parentElement
              ) {
                const color = getComputedStyle(current).backgroundColor;
                if (color !== 'rgba(0, 0, 0, 0)' && color !== 'transparent') {
                  background = luminance(color);
                  break;
                }
              }
              return (
                (Math.max(foreground, background) + 0.05) /
                (Math.min(foreground, background) + 0.05)
              );
            }),
          ),
        ] as const;
      });
    });
    for (const [selector, ratio] of ratios)
      expect(ratio, selector).toBeGreaterThanOrEqual(4.5);
  });
});
