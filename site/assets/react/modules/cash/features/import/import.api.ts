import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';

type Schemas = components['schemas'];

export type Mapping = Schemas['CashFileImportMapping'];
export type MappingPageData = Schemas['CashFileImportMappingResponse'];
export type Plan = Schemas['CashFileImportPreviewResponse'];
export type PlanRow = Plan['items'][number];
export type Job = Schemas['CashFileImportJobResponse'];
export type Profile = Schemas['CashFileImportProfileResponse'];
export type ProfileList = Schemas['CashFileImportProfileListResponse'];
export type LogList = Schemas['CashImportLogListResponse'];
export type Log = LogList['items'][number];
export type Statement = Schemas['CashBank1CImportPreviewResponse'];
export type StatementRow = Statement['items'][number];
export type StatementResult = Schemas['CashBank1CImportResultResponse'];

const IMPORT = '/api/cash/import';
const pageQuery = (page: number): string => (page > 1 ? `?page=${page}` : '');

export const API_URLS = {
    statement: (page: number): string => `${IMPORT}/bank1c/preview${pageQuery(page)}`,
    mapping: `${IMPORT}/file/mapping`,
    plan: (search: string): string => `${IMPORT}/file/preview${search}`,
    job: (id: string): string => `${IMPORT}/file/jobs/${id}`,
    profiles: (page: number): string => `${IMPORT}/profiles${pageQuery(page)}`,
    profile: (id: string): string => `${IMPORT}/profiles/${id}`,
    logs: (search: string): string => `${IMPORT}/logs${search}`,
};

export const IMPORT_ROUTES = {
    bank1c: '/cash/import/bank1c',
    bank1cPreview: '/cash/import/bank1c/preview',
    bank1cCsv: '/cash/import/bank1c/preview/csv',
    file: '/cash/import/file',
    template: '/cash/import/file/template',
    mapping: '/cash/import/file/mapping',
    preview: '/cash/import/file/preview',
    result: (id: string): string => `/cash/import/file/result/${id}`,
    profiles: '/cash/import/file/profiles',
    newProfile: '/cash/import/file/profiles/new',
    editProfile: (id: string): string => `/cash/import/file/profiles/${id}/edit`,
    logs: '/import-logs',
    assign: (logId: string): string => `/finance/cash-transactions/assign?importId=${logId}`,
};

/** Отметки экрана: `visible` — строки с флажками, `selected` — отмеченные из них. */
export interface Marks {
    plan_id: string;
    visible: string[];
    selected: string[];
}

/** Изменяющие запросы: токен `cash_api` в X-CSRF-Token. */
export function importApi(csrfToken: string) {
    const send = <T>(method: 'POST' | 'PUT' | 'DELETE', path: string, body?: unknown): Promise<T> => apiFetch<T>(`${IMPORT}${path}`, { method, body, csrfToken });
    const form = (fields: Record<string, string | File>): FormData => {
        const data = new FormData();
        Object.entries(fields).forEach(([name, value]) => data.append(name, value));

        return data;
    };

    return {
        uploadStatement: (file: File): Promise<void> => send('POST', '/bank1c', form({ import_file: file })),
        commitStatement: (previewId: string, overwrite: boolean): Promise<StatementResult> => send('POST', '/bank1c/commit', { preview_id: previewId, overwrite_duplicates: overwrite }),
        uploadFile: (accountId: string, file: File): Promise<void> => send('POST', '/file', form({ money_account_id: accountId, import_file: file })),
        saveMapping: (importKey: string, mapping: Mapping): Promise<void> => send('PUT', '/file/mapping', { import_key: importKey, mapping }),
        select: (marks: Marks, operation: 'page' | 'all' | 'none'): Promise<{ selected_count: number }> => send('POST', '/file/preview/selection', { ...marks, operation }),
        commitFile: (marks: Marks): Promise<{ job_id: string; delivered: boolean }> => send('POST', '/file/commit', marks),
        createProfile: (name: string, mapping: Mapping): Promise<{ id: string }> => send('POST', '/profiles', { name, mapping }),
        updateProfile: (id: string, name: string, mapping: Mapping): Promise<void> => send('PUT', `/profiles/${id}`, { name, mapping }),
        deleteProfile: (id: string): Promise<void> => send('DELETE', `/profiles/${id}`),
    };
}

export type ImportApi = ReturnType<typeof importApi>;
