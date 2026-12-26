import { useEffect, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { totalPages } from '@/react/shared/ui/pagination';
import { LIST_URL, setChargeTypeActive, setExpenseCategory } from './chargeTypes.api';
import type { ChargeType, ChargeTypePage, ChargeTypesPageProps, Notice } from './chargeTypes.types';
import { ChargeTypesView } from './ChargeTypesView';
import { readState, toSearch } from './filters';
import type { ListState } from './filters';

/** Остров «Типы расходов»: фильтр и страница — в адресе, после изменения список перечитывается. */
export function ChargeTypesWidget({ canWrite, csrfToken, costSettings }: ChargeTypesPageProps): JSX.Element {
    const url = useUrlState(readState, toSearch);
    const { state, hrefFor } = url;
    const { data, loading, error, invalid, denied, reload } = useResource<ChargeTypePage>(`${LIST_URL}${toSearch(state)}`);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [saving, setSaving] = useState(false);
    const [mappings, setMappings] = useState<Record<string, string>>(costSettings?.expenseMappings ?? {});
    const expenses = costSettings?.categories.filter(c => c.flow === 'EXPENSE');
    const changeCategory = async (item: ChargeType, id: string): Promise<void> => {
        setSaving(true);
        setNotice(null);
        try {
            await setExpenseCategory(item.id, id || null, mappings[item.id] || null, csrfToken);
            setMappings(old => ({ ...old, [item.id]: id }));
            setNotice({ variant: 'success', text: 'Статья для типа «' + item.name + '» сохранена.' });
        } catch (e) {
            setNotice({ variant: 'danger', text: e instanceof ApiError && e.status !== 0 ? e.message : 'Проверьте сохранение статьи после обновления страницы.' });
        } finally {
            setSaving(false);
        }
    };
    const rootRef = useRef<HTMLDivElement>(null);
    const replaceUrl = url.navigate;

    // Страница за концом списка — на последнюю непустую, без новой записи в истории.
    useEffect(() => {
        if (!loading && data !== null && data.items.length === 0 && data.total > 0 && state.page > totalPages(data.total, data.limit)) {
            replaceUrl({ ...state, page: totalPages(data.total, data.limit) }, true);
        }
    }, [data, loading, state, replaceUrl]);

    // На время запроса таблица недоступна и теряет фокус: после перечитывания он возвращается на меню строки,
    // а если строка ушла из-под фильтра — на фильтр. Фокус, который пользователь перевёл сам, не трогаем.
    const focusAfter = useRef<string | null>(null);
    useEffect(() => {
        if (loading || focusAfter.current === null) {
            return;
        }
        if (document.activeElement === document.body) {
            const root = rootRef.current;
            (root?.querySelector<HTMLElement>(`[data-charge-type="${focusAfter.current}"] button`) ?? root?.querySelector<HTMLElement>('.vf-ops-filterbar button'))?.focus();
        }
        focusAfter.current = null;
    }, [loading, data]);

    const navigate = (next: ListState): void => {
        setNotice(null);
        url.navigate(next);
    };

    const toggle = (item: ChargeType): void => {
        const active = !item.is_active;
        setSaving(true);
        setNotice(null);
        setChargeTypeActive(item.id, active, csrfToken)
            .then(
                () => setNotice({ variant: 'success', text: `Тип «${item.name}» ${active ? 'включён' : 'отключён'}` }),
                (e: unknown) => setNotice({ variant: 'danger', text: e instanceof ApiError && e.status !== 0 ? e.message : 'Не удалось изменить тип расходов. Попробуйте ещё раз.' }),
            )
            .finally(() => {
                focusAfter.current = item.id;
                setSaving(false);
                reload();
            });
    };

    return (
        <div ref={rootRef}>
            <ChargeTypesView
                canWrite={canWrite}
                notice={notice}
                onNoticeClose={() => setNotice(null)}
                isActive={state.isActive}
                onFilter={(isActive) => navigate({ isActive, page: 1 })}
                resetHref={hrefFor({ isActive: '', page: 1 })}
                data={data}
                busy={loading || saving}
                error={invalid ? 'В адресе страницы неверный фильтр.' : error}
                invalidFilter={invalid}
                onRetry={denied ? null : reload}
                onToggle={toggle}
                expenses={expenses}
                mappings={mappings}
                onCategory={(item, id) => void changeCategory(item, id)}
                page={state.page}
                pageHref={(page) => hrefFor({ ...state, page })}
                onPage={(page) => {
                    navigate({ ...state, page });
                    rootRef.current?.scrollIntoView({ block: 'start' });
                }}
            />
        </div>
    );
}
