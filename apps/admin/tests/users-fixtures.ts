export const accounts = {
  admin: { id: 'admin', email: 'admin@example.test' },
  target: { id: 'u1', email: 'owner@example.test' },
  created: { id: 'new', email: 'new@example.test' },
};

export const company = {
  id: 'c1',
  name: 'Шариковая фабрика',
  inn: '770827423589',
};

const tariff = {
  status: 'grace' as const,
  name: 'База',
  paid_until: '2026-11-27',
  label: 'Льготный период · до 02.12.2026',
};

export const details = {
  ...accounts.target,
  created_at: '2026-11-22T09:00:00+03:00',
  is_me: false,
  roles: ['ROLE_COMPANY_OWNER', 'ROLE_USER'],
  role_label: 'Владелец',
  can_change_role: true,
  cabinets: [
    {
      ...company,
      owner: true,
      tariff,
      ai: { state: 'off' as const },
      links: {
        modules: 'https://legacy.example.test/admin/companies/c1/modules',
        billing: 'https://legacy.example.test/admin/billing/companies/c1',
        ai: 'https://legacy.example.test/admin/ai/companies/c1',
      },
    },
  ],
};

export const row = {
  ...accounts.target,
  created_at: details.created_at,
  is_new: true,
  is_me: false,
  roles: details.roles,
  role_label: details.role_label,
  cabinets_total: 1,
  first_cabinet: company,
  tariff_summary: {
    status: tariff.status,
    label: tariff.label,
  },
  ai_summary: { state: 'off' as const, on: 0, total: 1 },
};

export const list = {
  data: [row],
  meta: { total: 26, page: 1, per_page: 20, pages: 2 },
  summary: { total: 26, new_7d: 1 },
  counts: { all: 26, owner: 18, user: 5, none: 2, admin: 1 },
  ai_service_enabled: true,
};

export const tokens = {
  user_role: 'role-token',
  ai_access: 'ai-token',
  account_create: 'account-token',
  account_manage: 'manage',
};
