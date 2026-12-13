import { expect, test } from '@playwright/test';
import { accounts } from '../users-fixtures';
test('account panel supports keyboard and history', async ({ page }) => {
  const account = {
    id: 'a',
    email: 'owner@example.test',
    name: 'Альфа',
    status: 'partner',
    employees: 2,
    companies: 2,
    clients: 1,
    managed: 3,
  };
  await page.route('**/api/admin/v1/session', (r) =>
    r.fulfill({
      json: {
        user: accounts.admin,
        access: { admin: true, super_admin: false },
      },
    }),
  );
  await page.route('**/api/admin/v1/accounts', (r) =>
    r.fulfill({
      json: {
        rows: [account],
        summary: {
          matches: 1,
          total: 1,
          partners: 1,
          suspended: 0,
          companies: 2,
        },
      },
    }),
  );
  await page.route('**/api/admin/v1/accounts/a', (r) =>
    r.fulfill({ json: { account, canEdit: false } }),
  );
  await page.goto('/accounts');
  const trigger = page.getByRole('button', { name: 'Альфа' });
  await trigger.press('Enter');
  await expect(page.getByText('Только просмотр')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(trigger).toBeFocused();
  await page.goBack();
  await expect(page.getByText('Только просмотр')).toBeVisible();
});
