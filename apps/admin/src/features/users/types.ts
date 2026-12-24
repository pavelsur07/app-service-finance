export const userTabs = [
  { id: 'all', label: 'Все' },
  { id: 'owner', label: 'Владельцы' },
  { id: 'user', label: 'Сотрудники' },
  { id: 'none', label: 'Без кабинета' },
  { id: 'admin', label: 'Администраторы' },
] as const;

export type UserTab = (typeof userTabs)[number]['id'];
export type TariffState = 'active' | 'grace' | 'read_only' | 'none';
export type AiState = 'on' | 'off' | 'exhausted' | 'service_off';
export type AssignableRole =
  'ROLE_COMPANY_OWNER' | 'ROLE_COMPANY_USER' | 'ROLE_ADMIN' | null;
export type BusinessProfile = 'MARKETPLACE' | 'UNIVERSAL';

export interface UserFilters {
  tab: UserTab;
  q: string;
  newOnly: boolean;
  page: number;
  user: string | null;
}

interface CabinetIdentity {
  id: string;
  name: string;
  inn: string | null;
}

interface TariffSummary {
  status: TariffState;
  label: string;
}

export interface UserIdentity {
  id: string;
  email: string;
  roles: string[];
}

export interface UserRow extends UserIdentity {
  created_at: string;
  is_new: boolean;
  is_me: boolean;
  role_label: string;
  cabinets_total: number;
  first_cabinet: CabinetIdentity | null;
  tariff_summary: TariffSummary;
  ai_summary: { state: AiState; on: number; total: number };
}

export interface UsersPageData {
  data: UserRow[];
  meta: { total: number; page: number; per_page: number; pages: number };
  counts: Record<UserTab, number>;
  summary: { total: number; new_7d: number };
  ai_service_enabled: boolean;
}

export interface UserCabinet extends CabinetIdentity {
  owner: boolean;
  tariff: TariffSummary & { name: string | null; paid_until: string | null };
  ai: { state: AiState; monthly_limit_rub?: number };
  links: { modules: string; billing: string; ai: string };
}

export interface UserCard extends UserIdentity {
  created_at: string;
  is_me: boolean;
  role_label: string;
  can_change_role: boolean;
  cabinets: UserCabinet[];
}

export interface AccountInput {
  email: string;
  companyName: string;
  password: string;
  businessProfile: BusinessProfile;
  modules: string[];
}
