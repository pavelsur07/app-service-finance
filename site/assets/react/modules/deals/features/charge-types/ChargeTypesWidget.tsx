import { useEffect, useRef, useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { totalPages } from '@/react/shared/ui/pagination';
import { errorText } from '@/react/shared/ui/Notice';
import { ChargeTypesView } from './ChargeTypesView';
import type { ChargeTypePage, ChargeTypesPageProps, Notice } from './chargeTypes.types';
import type { ChargeType } from '../common/kinds';
import { apiSearch, readState, toSearch } from './filters';
import { LIST_URL, setChargeTypeActive } from './chargeTypes.api';

export function ChargeTypesWidget(props: ChargeTypesPageProps) {
    const { state, navigate, hrefFor } = useUrlState(readState, toSearch);
    const { data, loading, error, reload, invalid } = useResource<ChargeTypePage>(LIST_URL + apiSearch(state));
    const [notice, setNotice] = useState<Notice | null>(() =>
        new URLSearchParams(window.location.search).has('created')
            ? { text: 'Тип расходов создан', variant: 'success' }
            : null,
    );
    useEffect(() => {
        if (new URLSearchParams(window.location.search).has('created')) navigate(state, true);
    }, [navigate, state]);
    const [saving, setSaving] = useState(false);
    const pending = useRef<AbortController | null>(null);
    const root = useRef<HTMLDivElement>(null);
    const focus = useRef('');
    useEffect(() => () => pending.current?.abort(), []);
    useEffect(() => {
        if (!loading && data && !data.items.length && state.page > 1)
            navigate({ ...state, page: Math.max(1, totalPages(data.total, data.limit)) }, true);
        if (!loading && focus.current) {
            if (document.activeElement === document.body)
                (
                    root.current?.querySelector<HTMLElement>('[data-charge-type="' + focus.current + '"] button') ??
                    root.current?.querySelector<HTMLElement>('.vf-dl-bar input')
                )?.focus();
            focus.current = '';
        }
    }, [loading, data, state, navigate]);
    async function toggle(item: ChargeType, undo = false) {
        if (pending.current) return;
        const request = new AbortController();
        pending.current = request;
        setSaving(true);
        setNotice(null);
        const active = !item.is_active;
        try {
            await setChargeTypeActive(item.id, active, props.csrfToken, request.signal);
            setNotice({
                variant: 'success',
                text: 'Тип «' + item.name + '» ' + (active ? 'включён' : 'отключён'),
                undo: undo ? undefined : { ...item, is_active: active },
            });
        } catch (e) {
            if (!request.signal.aborted) setNotice({ variant: 'danger', text: errorText(e) });
        } finally {
            pending.current = null;
            focus.current = item.id;
            setSaving(false);
            reload();
        }
    }
    return (
        <div ref={root}>
            <ChargeTypesView
                {...{ props, state, data, error, notice, toggle }}
                busy={loading || saving}
                close={() => setNotice(null)}
                filter={(patch) => {
                    setNotice(null);
                    navigate({ ...state, ...patch, page: 1 });
                }}
                reset={() => navigate(readState(''))}
                retry={invalid ? () => navigate(readState('')) : reload}
                pageHref={(page) => hrefFor({ ...state, page })}
                onPage={(page) => {
                    navigate({ ...state, page });
                    root.current?.scrollIntoView();
                }}
            />
        </div>
    );
}
