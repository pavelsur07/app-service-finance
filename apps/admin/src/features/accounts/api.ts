import { createSessionApi } from '@vashfindir/api/session';
import { apiFetch } from '../../shared/api';
import { useEffect, useState } from 'react';

export const statuses = {
  business: 'Бизнес',
  partner: 'Аутсорсер',
  suspended: 'Приостановлен',
};
export interface Account {
  id: string;
  email: string;
  name: string | null;
  status: keyof typeof statuses;
  companies: number;
  employees: number;
  clients: number;
  managed: number;
  served: boolean;
  attention: boolean;
  version: number;
}
export interface Registry {
  rows: Account[];
  summary: {
    total: number;
    partners: number;
    businesses: number;
    suspended: number;
    companies: number;
    matches: number;
  };
}
export interface Detail {
  canEdit: boolean;
  account: Account;
  companies: { name: string; inn: string | null; linked: boolean }[];
  team: string[];
  clients: {
    email: string;
    companies: number;
    suspended: boolean;
    expires_at: string | null;
  }[];
  partner: string | null;
  history: {
    event: string;
    actor: string;
    reason: string | null;
    recorded_at: string;
  }[];
}
export interface Report {
  canEdit: boolean;
  missing: number;
  creating: number;
  invalid: number;
  changed?: number;
  snapshot: string;
  preview: { email: string; companies: number; creating: boolean }[];
}
const base = '/api/admin/v1';
const session = createSessionApi(base);
export function save(
  id: string,
  input: Record<string, unknown>,
  signal: AbortSignal,
) {
  return session.mutate<Detail | Report>(
    '/accounts/' + encodeURIComponent(id),
    'account_manage',
    signal,
    input,
    'PUT',
  );
}
export function useRegistry<T>(suffix: string, revision: number) {
  const key = suffix + '#' + revision;
  const [result, set] = useState<{ key: string; data?: T; failed?: boolean }>();
  useEffect(() => {
    const controller = new AbortController();
    const { signal } = controller;
    apiFetch<T>(base + '/accounts' + suffix, { signal })
      .then((data) => {
        if (!signal.aborted) set({ key, data });
      })
      .catch(() => {
        if (!signal.aborted) set({ key, failed: true });
      });
    return () => controller.abort();
  }, [key, suffix]);
  return result?.key === key ? result : { data: undefined, failed: undefined };
}
