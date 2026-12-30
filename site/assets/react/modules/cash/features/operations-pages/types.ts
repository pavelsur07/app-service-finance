/** Пропсы острова `cash-operations-pages` по страницам: `data-page` выбирает страницу, `data-props` — JSON этого вида. */
export interface BasePageProps {
    /** CSRF-токен `cash_api` для изменяющих `/api/cash/*`. */
    csrfToken: string;
    /** `module.finance.write`: без него кнопки изменения скрыты. */
    canWrite: boolean;
}

export interface Option {
    id: string;
    name: string;
}

/** `auto-rule-apply` — `/finance/cash-transactions/auto-rule-apply`. */
export interface AutoRuleApplyPageProps extends BasePageProps {
    accounts: Option[];
    /** Активные правила. */
    rules: Option[];
    /** С начала года по сегодня. */
    defaultPeriod: { from: string; to: string };
}

/** `review` — `/finance/cash-transactions/review`. */
export interface ReviewPageProps extends BasePageProps {
    /** Действующие несистемные статьи в порядке дерева: для `treeFromFlat`. */
    categories: { id: string; name: string; flow: 'in' | 'out' | 'both'; level: number; parentId: string | null }[];
}
