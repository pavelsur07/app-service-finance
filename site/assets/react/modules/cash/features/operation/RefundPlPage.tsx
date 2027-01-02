import { useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { errorText, NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import { ROUTES } from '../transactions-list/transactions.api';
import { money } from './money';
import { API_URLS, LINKS, operationApi } from './operation.api';
import type { RefundChoice, RefundPl } from './operation.api';
import { choiceLabel, choiceNote, decisionLabel } from './refundPl';
import type { OperationPageProps } from './types';

/** «Возврат в ОПиУ»: решение по подтверждённой паре «оплата — возврат». */
export function RefundPlPage({ id, csrfToken }: OperationPageProps): JSX.Element {
    const plan = useResource<RefundPl>(API_URLS.refundPl(id));
    const [notice, setNotice] = useState<Notice | null>(null);
    const [busy, setBusy] = useState(false);

    const decide = (choice: RefundChoice, version: string): void => {
        setBusy(true);
        setNotice(null);
        operationApi(csrfToken).decideRefund(id, choice, version).then(
            () => setNotice({ variant: 'success', text: choice === 'reset' ? 'Решение отменено. Документы сохранены.' : 'Решение по ОПиУ учтено.' }),
            (error: unknown) => setNotice({ variant: 'danger', text: errorText(error) }),
        ).finally(() => {
            setBusy(false);
            // И после отказа: версия могла устареть.
            plan.reload();
        });
    };

    return (
        <section id="refund-pl" className="card">
            <div className="card-header"><h1 className="card-title">Возврат в ОПиУ</h1></div>
            <div className="card-body">
                <NoticeBar notice={notice} onClose={() => setNotice(null)} />
                <LoadState
                    resource={plan}
                    resetHref={ROUTES.refunds(id)}
                    resetLabel="К операции"
                    notFound={{ href: ROUTES.index, label: 'К списку операций' }}
                    skeleton={<BlockSkeleton label="Загружаю возврат" lines={6} />}
                >
                    {(data) => <Plan key={data.version} plan={data} busy={busy} onDecide={(choice) => decide(choice, data.version)} />}
                </LoadState>
            </div>
        </section>
    );
}

interface PlanProps {
    plan: RefundPl;
    busy: boolean;
    onDecide: (choice: RefundChoice) => void;
}

function Plan({ plan, busy, onDecide }: PlanProps): JSX.Element {
    const [selected, select] = useState<RefundChoice | null>(null);
    const canReverse = plan.choices.some(({ choice }) => choice === 'reverse');

    return (
        <>
            {plan.decision !== null && <p className="fw-semibold text-success">{decisionLabel(plan, plan.decision)}</p>}
            <div className="row g-3 mb-3">
                <Side title="Оплата" operation={plan.original} currency={plan.currency} />
                <Side title="Возврат" operation={plan.refund} currency={plan.currency} />
            </div>
            <p className="text-break">Статья ОПиУ · {plan.pl_category ?? 'Не задана'}</p>
            {plan.original.document !== null && <p>Осталось для сторно · {money(plan.available, plan.currency)}</p>}
            {plan.original.document === null && Number(plan.recognition) > 0 && <p>К признанию по оплате · {money(plan.recognition, plan.currency)}. Документ создаётся только по вашему решению.</p>}
            {canReverse && plan.different_analytics && (
                <p className="alert alert-warning">Аналитика возврата отличается. Сторно использует статью, проект и центр ответственности исходного документа. ДДС не изменится.</p>
            )}
            {!canReverse && plan.decision === null && (
                <p className="alert alert-warning">Сторно недоступно. Проверьте соответствие статей ОПиУ, разрешение на создание документов и признанную сумму с учётом других возвратов.</p>
            )}
            {plan.can_decide && plan.choices.length > 0 && (
                <>
                    <p className="text-muted">Показано изменение прибыли за обе даты в валюте операции. Новые документы будут датированы соответствующими операциями ДДС.</p>
                    <div className="vf-cx-h"><h2>Как учесть возврат в прибыли</h2></div>
                    <div className="vf-cx-pick">
                        {plan.choices.map(({ choice, profit_change: change }) => (
                            <button type="button" key={choice} disabled={busy} aria-pressed={selected === choice}
                                className={selected === choice ? 'active' : ''} onClick={() => select(choice)}>
                                <i className={selected === choice ? 'ti ti-circle-dot' : 'ti ti-circle'} aria-hidden />
                                <span><strong>{choiceLabel(plan, choice)}</strong><span className="vf-cx-s d-block">{choiceNote(plan, choice)}</span></span>
                                <b className="n"><span className="visually-hidden">Изменение прибыли </span>{money(change, plan.currency)}</b>
                            </button>
                        ))}
                    </div>
                    <div className="vf-cx-foot">
                        <span className="vf-cx-s">Изменение прибыли указано справа от варианта.</span>
                        <button className="btn btn-primary is-end" disabled={busy || !selected} type="button"
                            onClick={() => selected && onDecide(selected)}>{busy ? 'Сохраняю…' : 'Сохранить решение'}</button>
                    </div>
                </>
            )}
        </>
    );
}

interface SideProps {
    title: string;
    operation: RefundPl['original'];
    currency: string;
}

function Side({ title, operation, currency }: SideProps): JSX.Element {
    return (
        <div className="col-md-6">
            <a href={ROUTES.refunds(operation.id)}>{title} от {formatDateRu(operation.occurred_at)}</a>
            <div className="h2 mb-1">{money(operation.amount, currency)}</div>
            {operation.document === null
                ? <span className="text-muted">Документа ОПиУ нет</span>
                : <a href={LINKS.document(operation.document.id)}>ОПиУ от {formatDateRu(operation.document.date)} · {money(operation.document.amount, currency)}</a>}
        </div>
    );
}
