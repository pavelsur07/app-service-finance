/**
 * Пропсы острова `cash-auto-rules` по страницам: `data-page` выбирает страницу, `data-props` — JSON
 * ровно этого вида (оболочки Twig, Stage 5).
 */

/** Статья ДДС для фильтра списка — как `categories` острова «Операции ДДС». */
export interface CategoryRef {
    id: string;
    name: string;
    /** 1 — корень. */
    level: number;
    parentId: string | null;
}

export interface AutoRulesBaseProps {
    /** CSRF-токен `cash_api` для изменяющих `/api/cash/auto-rules/*`. */
    csrfToken: string;
    /** `module.finance.write`: без него кнопки изменения скрыты. */
    canWrite: boolean;
}

/** `list` — `/cash-transaction-auto-rules/`. */
export interface ListPageProps extends AutoRulesBaseProps {
    /** Дерево статей ДДС компании по порядку, с уровнем. */
    categories: CategoryRef[];
}

/** `check` — `/{id}/check`. */
export interface CheckPageProps extends AutoRulesBaseProps {
    ruleId: string;
}

/** `quality` — `/{id}/quality/{revision}/{metric}`. */
export interface QualityPageProps extends AutoRulesBaseProps {
    ruleId: string;
    revision: number;
    metric: string;
}

/** `company-quality` — `/quality`. */
export type CompanyQualityPageProps = AutoRulesBaseProps;

/** `coverage` — `/quality/operations/{metric}`. */
export interface CoveragePageProps extends AutoRulesBaseProps {
    metric: string;
}

/** `candidates` — `/candidates`. */
export type CandidatesPageProps = AutoRulesBaseProps;

/** `aliases` — `/merchant-aliases`. */
export type AliasesPageProps = AutoRulesBaseProps;

/** `form` — `/new` (без `ruleId`) и `/{id}/edit`. */
export interface FormPageProps extends AutoRulesBaseProps {
    /** Правка правила; нет — новое. */
    ruleId?: string;
    /** Параметры адреса страницы — уходят в GET формы как есть. */
    query: {
        /** new: ключ кандидата (64 hex) или id поиска фразы. */
        candidate?: string;
        /** new: операция-источник. */
        fromTransaction?: string;
        /** new: подтверждённое назначение статьи пакетом. */
        fromBatch?: string;
        /** edit: id поиска фразы-исключения. */
        exclusion?: string;
    };
}

export type AutoRulesPageName = 'list' | 'check' | 'quality' | 'company-quality' | 'coverage' | 'candidates' | 'aliases' | 'form';
