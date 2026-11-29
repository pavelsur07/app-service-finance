import { expect, test } from '@playwright/test';
import type { UserCard } from '../../src/features/users/types';

test('users screen reaches the authenticated Symfony list and account API', async ({
  page,
  baseURL,
}) => {
  if (!baseURL) throw new Error('Missing baseURL');
  const prefix = '/api/admin/v1';
  await expect
    .poll(
      async () => {
        try {
          return (await page.request.get(`${prefix}/auth/csrf`)).status();
        } catch {
          return 0;
        }
      },
      { timeout: 60_000 },
    )
    .toBe(200);

  const csrf = await page.request.get(`${prefix}/auth/csrf`);
  const { tokens } = (await csrf.json()) as { tokens: { login: string } };
  const login = await page.request.post(`${prefix}/auth/login`, {
    headers: { Origin: new URL(baseURL).origin, 'X-CSRF-Token': tokens.login },
    data: {
      email: 'auth-admin@example.test',
      password: 'Local-auth-password-123!',
    },
  });
  expect(login.status()).toBe(204);

  await page.goto('/users?q=auth-owner');
  await page
    .getByRole('button', { name: 'auth-owner@example.test', exact: true })
    .click();
  const card = page.getByRole('dialog', { name: 'auth-owner@example.test' });
  await expect(
    card.getByRole('heading', { name: 'Кабинеты · 2' }),
  ).toBeVisible();
  await expect(
    card.getByRole('button', { name: 'Изменить', exact: true }),
  ).toHaveCount(0);
  await page.keyboard.press('Escape');

  await page.getByRole('button', { name: 'Добавить аккаунт' }).click();
  const modal = page.getByRole('dialog', { name: 'Добавить аккаунт' });
  const email = modal.getByLabel('Email', { exact: true });
  await email.fill('auth-owner@example.test');
  await modal.getByLabel('Название компании').fill('Тестовый кабинет');
  await modal
    .getByLabel('Временный пароль')
    .fill('Local-account-creation-123!');
  await modal.getByRole('button', { name: 'Создать аккаунт' }).click();
  await expect(modal.getByText('Этот email уже занят.')).toBeVisible();
  await expect(email).toBeFocused();

  const createdEmail = `auth-created-${Date.now()}@example.test`;
  await email.fill(createdEmail);
  const response = page.waitForResponse(
    (response) =>
      new URL(response.url()).pathname === `${prefix}/users` &&
      response.request().method() === 'POST',
  );
  await modal.getByRole('button', { name: 'Создать аккаунт' }).click();
  const result = await response;
  expect(result.status()).toBe(201);
  expect(result.headers()['cache-control']).toContain('no-store');
  const account = (await result.json()) as UserCard;
  expect(account).toMatchObject({
    email: createdEmail,
    roles: ['ROLE_COMPANY_OWNER', 'ROLE_USER'],
    can_change_role: false,
    cabinets: [{ name: 'Тестовый кабинет', owner: true }],
  });
  const created = page.getByRole('dialog', { name: createdEmail });
  await expect(
    created.getByRole('heading', { name: 'Тестовый кабинет' }),
  ).toBeVisible();
  await expect(page).toHaveURL(/user=[0-9a-f-]+/);
});
