import { EmptyState } from '@/react/shared/ui/EmptyState';
import { useCallback, useMemo, useRef, useState } from 'react';
import { treeFromFlat } from '@/dds_tree_rows.js';
import { creationKey } from '@/react/shared/lib/creationKey';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { Pagination } from '@/react/shared/ui/Pagination';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import { pageParam, paramCodec } from '../auto-rules/common/params';
import { PageShell } from '../operations-pages/PageShell';
import type { ReviewPageProps } from '../operations-pages/types';
import { ROUTES } from '../transactions-list/transactions.api';
import { GroupsSection } from './GroupsSection';
import { capitalize, progressOf } from './review';
import { reviewApi, reviewUrl } from './review.api';
import type { Review } from './review.api';
import { ReviewBar } from './ReviewBar';
import { ReviewTable } from './ReviewTable';
import { Summaries } from './Summaries';
import { useReview } from './useReview';

const codec = paramCodec(['month', 'show', 'page']);

/** «Проверка статей ДДС»: раз в месяц подтвердить или исправить статьи операций и закрыть месяц. */
export function ReviewPage({ csrfToken, canWrite, categories }: ReviewPageProps): JSX.Element {
    const api = useMemo(() => reviewApi(csrfToken), [csrfToken]);
    const tree = useMemo(() => treeFromFlat(categories), [categories]);
    const { state, navigate, hrefFor } = useUrlState(codec.read, codec.toSearch);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [sending, setSending] = useState(false);
    // Ключ закрытия — один на месяц: повтор после обрыва связи не закрывает проверку второй раз.
    const closeKey = useRef({ month: '', key: '' });
    const showAll = state.show === 'all';
    const onLost = useCallback((text: string): void => {
        setNotice({ variant: 'danger', text });
        window.scrollTo({ top: 0 });
    }, []);
    const { resource, busy, errors, decide } = useReview(reviewUrl(codec.toSearch(state)), showAll, onLost);
    const view = resource.data;

    /** Действие над месяцем: итог — уведомлением, состояние перечитывается и после отказа. */
    const send = (request: Promise<string>): void => {
        setSending(true);
        setNotice(null);
        request.then(
            (text) => setNotice({ variant: 'success', text }),
            (error: unknown) => setNotice({ variant: 'danger', text: errorText(error) }),
        ).finally(() => {
            setSending(false);
            resource.reload();
        });
    };
    const close = (month: string): void => {
        if (closeKey.current.month !== month) {
            closeKey.current = { month, key: creationKey() };
        }
        send(api.close(month, closeKey.current.key).then(({ checked, corrected }) => `Проверка закрыта: проверено ${checked}, исправлено ${corrected}.`));
    };
    const content = (data: Review): JSX.Element => (
        <>
            <ReviewBar
                view={data}
                showAll={showAll}
                canWrite={canWrite}
                waiting={sending || busy.size > 0}
                hrefFor={(all) => hrefFor({ month: data.month, ...(all && { show: 'all' }) })}
                onMonth={(month) => navigate({ month, ...(showAll && { show: 'all' }) })}
                onShow={(all) => navigate({ month: data.month, ...(all && { show: 'all' }) })}
                onThreshold={(threshold) => api.saveThreshold(threshold).then(() => {
                    setNotice({ variant: 'success', text: threshold === null ? 'Порог считается от оборота.' : 'Порог существенности сохранён.' });
                    resource.reload();
                })}
                onClose={() => close(data.month)}
            />
            {canWrite && !data.closed && (
                <div className="vf-ops-bar vf-review-ai">
                    <button
                        type="button"
                        className="btn btn-sm"
                        disabled={sending || data.ai_check.refusal !== null}
                        onClick={() => send(api.aiCheck(data.month).then(() => 'Запрос принят: ИИ проверит до 1000 самых крупных операций, которые ещё не проверял. Расхождения появятся в списке в течение часа.'))}
                    >
                        Перепроверить с ИИ
                    </button>
                    <span className="vf-ops-sub">
                        {data.ai_check.checked > 0 && `Проверено ${data.ai_check.checked}, не согласен ${data.ai_check.disagreed}. `}
                        {data.ai_check.refusal ?? 'ИИ заново определит статьи операций, не зная текущих, и покажет расхождения. Сам статьи не меняет.'}
                    </span>
                </div>
            )}
            {canWrite && data.groups.length > 0 && (
                <GroupsSection
                    groups={data.groups}
                    tree={tree}
                    busy={busy}
                    errors={errors}
                    onDecide={(key, group, categoryId) => decide({ key, month: data.month, ids: group.operations.map(({ id }) => id), request: () => api.decide(data.month, group.operations, categoryId) })}
                />
            )}
            <div className="vf-cx-h"><h2>По одной</h2><span className="vf-cx-s">Сначала крупные</span></div>
            {data.items.length === 0 ? <Empty view={data} canWrite={canWrite} /> : (
                <ReviewTable
                    view={data}
                    showAll={showAll}
                    tree={tree}
                    canWrite={canWrite}
                    busy={busy}
                    errors={errors}
                    onDecide={(row, categoryId) => decide({ key: row.id, month: data.month, ids: [row.id], request: () => api.decide(data.month, [row], categoryId) })}
                    onUndo={(row) => decide({ key: row.id, month: data.month, ids: [row.id], request: () => api.undo(data.month, row) })}
                />
            )}
            {data.total > data.limit && (
                <div className="card-footer d-flex align-items-center">
                    <Pagination
                        page={data.page}
                        perPage={data.limit}
                        total={data.total}
                        hrefFor={(page) => hrefFor({ ...state, page: pageParam(page) })}
                        onPage={(page) => { navigate({ ...state, page: pageParam(page) }); window.scrollTo({ top: 0 }); }}
                    />
                </div>
            )}
        </>
    );

    return (
        <>
            <PageShell
                tab="review"
                title="Проверка статей ДДС"
                lead="Раз в месяц финансовый менеджер подтверждает или исправляет статьи операций прошедшего месяца."
                notice={notice}
                onNoticeClose={() => setNotice(null)}
            >
                <div className="vf-category-review">
                    <LoadState resource={resource} skeleton={<BlockSkeleton label="Загружаю проверку" lines={8} />} resetHref={ROUTES.review} inCard>{content}</LoadState>
                </div>
            </PageShell>
            <div className="mt-3">
                <details open={view?.closed}>
                    <summary className="h3">Итоги</summary>
                    {view !== null && <Summaries view={view} />}
                </details>
                <Howto />
            </div>
        </>
    );
}

function Empty({ view, canWrite }: { view: Review; canWrite: boolean }): JSX.Element {
    const month = view.months.find(({ key }) => key === view.month)?.label ?? '';
    const [title, hint] = view.closed
        ? [`${capitalize(month)} проверен`, 'Изменения после закрытия попадут в следующую проверку.']
        : progressOf(view).total > 0
            ? ['Всё решено', canWrite ? 'Осталось нажать «Закрыть проверку».' : 'Проверку ещё не закрыли.']
            : ['Проверять нечего', 'За месяц нет операций для проверки.'];

    return <EmptyState className="vf-review-empty" title={title} hint={hint} />;
}

function Howto(): JSX.Element {
    return (
        <details className="vf-review-howto">
            <summary>Как проверять: статья верна — «Верно», неверна — нажмите подсказку или «Другая статья», затем «Закрыть проверку». <span className="vf-review-howto__more">Подробнее</span></summary>
            <ol>
                <li>Пройдите по каждой строке: посмотрите контрагента, назначение платежа и статью ДДС.</li>
                <li>Статья подходит — «Верно». Не подходит — нажмите подсказку (её дал ИИ, или это обычная статья контрагента) либо «Другая статья»: исправление сохранится сразу. Ошиблись — «Отменить».</li>
                <li>Похожие операции собраны в «Группы»: один вердикт — сразу на все.</li>
                <li>Когда решены все строки, нажмите «Закрыть проверку». Следующая — через месяц.</li>
            </ol>
            <p>«Требуют проверки» — операции с признаком возможной ошибки (метка под контрагентом). «Случайная выборка» — контроль операций, которые выглядят нормально: по ней считается точность правил, ИИ и ручного разнесения.</p>
        </details>
    );
}
