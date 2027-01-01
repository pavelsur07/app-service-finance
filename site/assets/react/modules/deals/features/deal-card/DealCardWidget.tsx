import { LoadingState } from '@/react/shared/ui/EmptyState';
import { cardUrl, DEALS_INDEX } from '../common/dealRoutes.api';
import { FinancialPanel } from './FinancialPanel';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { mayHaveChanged, readTab, toSearch } from './card';
import { dealApi } from './dealCard.api';
import type { DealCard, DealCardPageProps, Dialog } from './dealCard.types';
import { DealCardView } from './DealCardView';
import { DealDialogs } from './DealDialogs';

/** Остров «Карточка сделки»: вкладка — в адресе, изменение возвращает карточку целиком. */
export function DealCardWidget(page: DealCardPageProps): JSX.Element {
    const url = useUrlState(readTab, toSearch);
    const { data, loading, error, denied, notFound, reload } = useResource<DealCard>(cardUrl(page.dealId));
    const api = useMemo(() => dealApi(page.dealId, page.csrfToken), [page.dealId, page.csrfToken]);
    // Ответ на изменение свежее загруженной карточки, пока её не перечитали.
    const [changed, setChanged] = useState<DealCard | null>(null);
    useEffect(() => setChanged(null), [data]);
    const card = changed ?? data;
    const [dialog, setDialog] = useState<Dialog | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const stale = useRef(false);
    const panelRef = useRef<HTMLDivElement>(null);

    // Кнопка, с которой открыли окно, могла исчезнуть вместе со строкой: фокус идёт на вкладку, а не теряется.
    useEffect(() => {
        if (dialog === null && changed !== null && document.activeElement === document.body) {
            panelRef.current?.focus({ preventScroll: true });
        }
    }, [dialog, changed]);

    const run = async (request: Promise<DealCard>, done: string): Promise<void> => {
        try {
            setChanged(await request);
            stale.current = false;
            setNotice(done);
            if (loading) {
                // Идущая загрузка могла прочитать сделку до изменения: её ответ затёр бы новый.
                reload();
            }
        } catch (e) {
            stale.current = mayHaveChanged(e, stale.current);
            throw e;
        }
    };
    const close = (): void => {
        setDialog(null);
        if (stale.current) {
            stale.current = false;
            reload();
        }
    };

    if (card === null) {
        return error === null ? (
            <LoadingState />
        ) : (
            <div className="alert alert-danger d-flex align-items-center justify-content-between gap-2" role="alert">
                <span>{notFound ? 'Сделка не найдена.' : error}</span>
                {denied || notFound
                    ? <a href={DEALS_INDEX} className="btn btn-sm">К сделкам</a>
                    : <button type="button" className="btn btn-sm" onClick={reload}>Повторить</button>}
            </div>
        );
    }

    return (
        <>
            <DealCardView
                page={page}
                card={card}
                busy={loading}
                notice={notice}
                onNoticeClose={() => setNotice(null)}
                tab={url.state}
                tabHref={url.hrefFor}
                onTab={(tab) => { setNotice(null); url.navigate(tab); }}
                onOpen={(next) => { setNotice(null); setDialog(next); }}
                panelRef={panelRef}
            />
            {page.canFinanceRead ? <FinancialPanel preview={api.preview} card={card} canEdit={page.canWrite && Boolean(page.canFinanceWrite)} save={(path, body) => run(api.financial(path, body), "Данные сделки обновлены.")} /> : <p className="text-secondary">Для просмотра расчётов нужен доступ к финансам.</p>}
            {dialog !== null && <DealDialogs dialog={dialog} card={card} page={page} api={api} run={run} onClose={close} />}
        </>
    );
}
