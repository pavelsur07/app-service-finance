import { apiFetch } from '@/api/client';
import type { components, operations } from '@/api/schema';

type Schemas = components['schemas'];

export type RuleList = Schemas['CashAutoRuleListResponse'];
export type RuleListItem = RuleList['items'][number];
export type CheckResult = Schemas['CashAutoRuleCheckResponse'];
export type RuleQuality = Schemas['CashAutoRuleQualityResponse'];
export type CompanyQuality = Schemas['CashAutoRuleCompanyQualityResponse'];
export type CoverageOperations = Schemas['CashAutoRuleCoverageOperationsResponse'];
export type OperationsPage = Schemas['CashAutoRuleOperationsPage'];
export type Candidates = Schemas['CashAutoRuleCandidatesResponse'];
export type CandidateEvidence = Schemas['CashAutoRuleCandidateEvidence'];
export type MerchantAliases = Schemas['CashMerchantAliasListResponse'];
export type MerchantAlias = MerchantAliases['items'][number];
export type PreviewView = Schemas['CashAutoRulePreviewView'];
export type PreviewCell = Schemas['CashAutoRulePreviewCell'];
export type RuleForm = Schemas['CashAutoRuleFormResponse'];
export type RuleFormValues = Schemas['CashAutoRuleFormValues'];
export type RuleFormRequest = Schemas['CashAutoRuleFormRequest'];

const API = '/api/cash/auto-rules';
const seg = encodeURIComponent;

/** Чтение: `search` — строка запроса страницы (`?…` или пусто), те же имена параметров. */
export const API_URLS = {
    list: (search: string): string => `${API}${search}`,
    check: (id: string, search: string): string => `${API}/${seg(id)}/check${search}`,
    quality: (id: string, revision: number, metric: string, search: string): string => `${API}/${seg(id)}/quality/${revision}/${seg(metric)}${search}`,
    companyQuality: (search: string): string => `${API}/quality${search}`,
    coverage: (metric: string, search: string): string => `${API}/quality/operations/${seg(metric)}${search}`,
    candidates: (search: string): string => `${API}/candidates${search}`,
    aliases: (search: string): string => `${API}/merchant-aliases${search}`,
    /** `?id|candidate|fromTransaction|fromBatch|exclusion` — как у страниц new/edit. */
    form: (search: string): string => `${API}/form${search}`,
};

type Ok<K extends keyof operations> = operations[K] extends { responses: { 200: { content: { 'application/json': infer R } } } } ? R : never;
type Body<K extends keyof operations> = operations[K] extends { requestBody: { content: { 'application/json': infer B } } } ? B : never;

export type MessageResult = Ok<'post_api_cash_auto_rule_candidate_dismiss'>;
type PhraseBody = Body<'post_api_cash_auto_rule_phrase_request'>;
/** Поля с default на сервере — необязательны. */
export type PhraseRequest = Pick<PhraseBody, 'target'> & Partial<Omit<PhraseBody, 'target'>>;
export type PhraseResult = Ok<'post_api_cash_auto_rule_phrase_request'>;
export type AliasChange = Omit<Body<'post_api_cash_auto_rule_merchant_alias_preview'>, 'unlink'>;
export type AliasPreviewResult = Ok<'post_api_cash_auto_rule_merchant_alias_preview'>;
export type RuleFormPreview = Ok<'post_api_cash_auto_rule_form_preview'>;
type RuleFormSaved = Ok<'post_api_cash_auto_rule_form_save'>;

/** Изменения (Stage 2): токен `cash_api` в X-CSRF-Token; ошибки — ApiError с текстом сервера. */
export function autoRulesApi(csrfToken: string) {
    const post = <T>(url: string, body?: unknown): Promise<T> => apiFetch<T>(`${API}${url}`, { method: 'POST', body, csrfToken });

    return {
        /** 204: список перечитывается. */
        disable: (id: string): Promise<void> => post(`/${seg(id)}/disable`),
        remove: (id: string): Promise<void> => apiFetch<void>(`${API}/${seg(id)}`, { method: 'DELETE', csrfToken }),
        dismissCandidate: (key: string, search: string | null): Promise<MessageResult> => post('/candidates/dismiss', search === null ? { key } : { key, search }),
        requestPhrase: (request: PhraseRequest): Promise<PhraseResult> => post('/candidates/phrases', request),
        previewAlias: (change: AliasChange, unlink: boolean): Promise<AliasPreviewResult> => post('/merchant-aliases/preview', { ...change, unlink }),
        linkAlias: (change: AliasChange): Promise<MessageResult> => post('/merchant-aliases/link', change),
        unlinkAlias: (change: AliasChange): Promise<MessageResult> => post('/merchant-aliases/unlink', change),
        /** 422 `validation_failed` — `ApiError.fields` по путям формы. */
        previewForm: (request: RuleFormRequest): Promise<RuleFormPreview> => post('/preview', request),
        /** 422 `confirmation_failed` — подпись устарела, нужна новая проверка. Повтор той же подписи — успех. */
        saveForm: (request: RuleFormRequest): Promise<RuleFormSaved> => post('/save', request),
    };
}

export type AutoRulesApi = ReturnType<typeof autoRulesApi>;
