import { byPath } from '@/react/shared/reference-picker/sources';
import { ReferenceCell } from '@/react/shared/reference-picker';
import { useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { API_URLS, applyGroupChart, bindGroupCode, ROUTES } from './cashflowCategories.api';
import type { CashflowCategoriesPageProps, GroupChartPlan } from './cashflowCategories.types';
import { CategoryShell } from './CategoryShell';

/** «Эталон группы»: план синхронизации дерева компании и ручная привязка статей без кода. */
export function GroupChartPage({ canWrite, csrfToken }: CashflowCategoriesPageProps): JSX.Element {
    const plan = useResource<GroupChartPlan>(API_URLS.groupChart);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [busy, setBusy] = useState(false);

    const run = (request: Promise<string>): void => {
        setBusy(true);
        setNotice(null);
        request
            .then((text) => setNotice({ variant: 'success', text }), (error: unknown) => setNotice({ variant: 'danger', text: errorText(error) }))
            // И после отказа: план мог измениться в другой вкладке.
            .finally(() => { setBusy(false); plan.reload(); });
    };

    return (
        <CategoryShell
            title="Эталон группы"
            lead="Синхронизация привязывает статьи с тем же названием в той же ветке и создаёт недостающие. Ничего не удаляет, не переименовывает и не переносит."
            notice={notice}
            onNoticeClose={() => setNotice(null)}
        >
            <LoadState resource={plan} resetHref={ROUTES.groupChart} notFound={{ href: ROUTES.index, label: 'К статьям ДДС' }} skeleton={<BlockSkeleton label="Загружаю эталон" lines={6} />}>
                {(data) => (
                    <GroupChartView
                        plan={data}
                        canWrite={canWrite}
                        busy={busy || plan.loading}
                        onApply={() => run(applyGroupChart(csrfToken).then(({ bound, created, conflicts }) => `Привязано: ${bound}, создано: ${created}, конфликтов: ${conflicts}.`))}
                        onBind={(item, code) => run(bindGroupCode(item.id, code, csrfToken).then(() => `«${item.path}» привязана к ${code}.`))}
                    />
                )}
            </LoadState>
        </CategoryShell>
    );
}

interface GroupChartViewProps {
    plan: GroupChartPlan;
    canWrite: boolean;
    busy: boolean;
    onApply: () => void;
    onBind: (item: GroupChartPlan['unmatched'][number], code: string) => void;
}

function GroupChartView({ plan, canWrite, busy, onApply, onBind }: GroupChartViewProps): JSX.Element {
    const matches = plan.empty && plan.conflicts.length === 0 && plan.unmatched.length === 0;

    return (
        <>
            <p>Эталон: {plan.source === 'head' ? <>дерево статей головной компании «{plan.headName}»</> : 'базовое дерево статей'}.</p>
            <section className="card mb-3" aria-label="План синхронизации">
                <div className="card-header"><h2 className="card-title">План синхронизации</h2></div>
                <div className="card-body">
                    {matches && <p className="mb-0">Дерево ДДС совпадает с эталоном, менять нечего.</p>}
                    {plan.empty && !matches && <p className="mb-0">Автоматических изменений нет — разберите конфликты и «Не сопоставлено».</p>}
                    {plan.headCodes > 0 && <p>Статьи головной компании без кода получат код: {plan.headCodes}.</p>}
                    <Lines title="Будет привязано" lines={plan.bind} />
                    <Lines title="Будет создано" lines={plan.create} />
                    {!plan.empty && canWrite && <button type="button" className="btn btn-primary" disabled={busy} onClick={onApply}>Применить план</button>}
                    <Lines title="Конфликты — не трогаем, привяжите вручную" lines={plan.conflicts} />
                </div>
            </section>
            <section className="card" aria-label="Не сопоставлено">
                <div className="card-header"><h2 className="card-title">Не сопоставлено</h2></div>
                <div className="card-body">
                    {plan.unmatched.length === 0
                        ? <p className="mb-0">Все статьи компании привязаны к эталону.</p>
                        : (
                            <>
                                <p className="text-secondary">Статьи без кода в консолидации попадают в строку «Не сопоставлено». Привязка только ставит код: статья остаётся на своём месте.</p>
                                <ul className="list-unstyled mb-0">
                                    {plan.unmatched.map((item) => (
                                        <li key={item.id} className="row g-2 align-items-center mb-2" data-category={item.id}>
                                            <span className="col-md-6 text-break">{item.path}</span>
                                            <div className="col-md-6">
                                                {!canWrite
                                                    ? <span className="text-secondary">без кода</span>
                                                    : plan.freeCodes.length === 0
                                                        ? <span className="text-secondary">свободных статей эталона нет</span>
                                                        : <BindForm item={item} codes={plan.freeCodes} busy={busy} onBind={(code) => onBind(item, code)} />}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </>
                        )}
                </div>
            </section>
        </>
    );
}

function Lines({ title, lines }: { title: string; lines: readonly string[] }): JSX.Element | null {
    return lines.length === 0 ? null : <><h3 className="mt-3">{title}</h3><ul>{lines.map((line) => <li key={line} className="text-break">{line}</li>)}</ul></>;
}

function BindForm({ item, codes, busy, onBind }: { item: { path: string }; codes: GroupChartPlan['freeCodes']; busy: boolean; onBind: (code: string) => void }): JSX.Element {
    const [code, setCode] = useState('');

    return (
        <form className="d-flex gap-2" onSubmit={(event) => { event.preventDefault(); if (code !== '') onBind(code); }}>
            <ReferenceCell
                items={codes.map((f) => ({ ...byPath(f.code, f.path), code: f.code }))}
                disabled={busy}
                buttonProps={{ 'aria-label': `Статья эталона для «${item.path}»` }}
                placeholder="Выберите статью эталона"
                value={code}
                onChange={setCode}
            />
            <button type="submit" className="btn" disabled={busy || code === ''}>Привязать</button>
        </form>
    );
}
