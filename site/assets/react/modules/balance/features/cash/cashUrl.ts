import type { CashTab, CashUrl, RuleFilter } from './cash.types';

const TABS: readonly CashTab[] = ['todo', 'rules', 'accruals', 'rec'];
const FILTERS: readonly RuleFilter[] = ['all', 'none', 'exceptions'];

/** Прежние ссылки без `tab`: операция — «Разбор», дата — «Сверка», `mode=advanced` — «Правила». */
function tabOf(params: URLSearchParams): CashTab {
    const tab = TABS.find((item) => item === params.get('tab'));
    if (tab !== undefined) {
        return tab;
    }
    if (params.get('source')) {
        return 'todo';
    }

    return params.get('through') ? 'rec' : params.get('mode') === 'advanced' ? 'rules' : 'todo';
}

export function readUrl(search: string): CashUrl {
    const params = new URLSearchParams(search);

    return {
        tab: tabOf(params),
        filter: FILTERS.find((item) => item === params.get('filter')) ?? 'all',
        search: params.get('q') ?? '',
        through: params.get('through') ?? '',
        source: params.get('source') ?? '',
    };
}

/** В адресе — только то, что относится к открытой вкладке. */
export function toSearch({ tab, filter, search, through, source }: CashUrl): string {
    const params = new URLSearchParams();
    if (tab !== 'todo') {
        params.set('tab', tab);
    }
    if (tab === 'todo' && source !== '') {
        params.set('source', source);
    }
    const list = tab === 'rules' || tab === 'accruals';
    if (list && filter !== 'all') {
        params.set('filter', filter);
    }
    if (list && search !== '') {
        params.set('q', search);
    }
    if ((tab === 'rec' || tab === 'accruals') && through !== '') {
        params.set('through', through);
    }
    const text = params.toString();

    return text === '' ? '' : `?${text}`;
}
