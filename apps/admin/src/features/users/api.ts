import { createSessionApi } from '@vashfindir/api/session';
import { apiFetch } from '../../shared/api';
import type {
  AccountInput,
  AiState,
  AssignableRole,
  UserCard,
  UserFilters,
  UsersPageData,
} from './types';
import { userTabs } from './types';

const base = '/api/admin/v1';
const session = createSessionApi(base);

export function parseFilters(params: URLSearchParams): UserFilters {
  const tab = userTabs.find(({ id }) => id === params.get('tab'))?.id ?? 'all';
  const page = Number(params.get('page'));
  return {
    tab,
    q: Array.from(params.get('q') ?? '')
      .slice(0, 100)
      .join(''),
    page: Number.isSafeInteger(page) && page > 0 ? page : 1,
    newOnly: params.get('new') === '1',
    user: params.get('user')?.toLowerCase() || null,
  };
}

export function usersQuery(filters: UserFilters): string {
  const params = new URLSearchParams();
  if (filters.tab !== 'all') params.set('tab', filters.tab);
  const q = filters.q.trim();
  if (Array.from(q).length >= 2) params.set('q', q);
  if (filters.newOnly) params.set('new', '1');
  if (filters.page > 1) params.set('page', String(filters.page));
  return params.toString();
}

export function listUsers(query: string, signal: AbortSignal) {
  return apiFetch<UsersPageData>(`${base}/users${query ? `?${query}` : ''}`, {
    signal,
  });
}

export function getUser(id: string, signal: AbortSignal) {
  return apiFetch<UserCard>(`${base}/users/${encodeURIComponent(id)}`, {
    signal,
  });
}

export function updateUserRole(
  id: string,
  role: AssignableRole,
  signal: AbortSignal,
) {
  return session.mutate<UserCard>(
    `/users/${encodeURIComponent(id)}/role`,
    'user_role',
    signal,
    { role },
    'PUT',
  );
}

export function updateAiAccess(
  id: string,
  enabled: boolean,
  signal: AbortSignal,
) {
  return session.mutate<{ company_id: string; ai: { state: AiState } }>(
    `/companies/${encodeURIComponent(id)}/ai-access`,
    'ai_access',
    signal,
    { enabled },
    'PUT',
  );
}

export function createAccount(input: AccountInput, signal: AbortSignal) {
  return session.mutate<UserCard>('/users', 'account_create', signal, input);
}
