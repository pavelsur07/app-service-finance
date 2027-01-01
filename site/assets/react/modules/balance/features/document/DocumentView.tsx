import { useMemo, useState } from 'react';
import { currencySymbol } from '@/react/shared/format/amount';
import { leaveNotice, useArrivedNotice } from '@/react/shared/lib/nextNotice';
import { NoticeBar } from '@/react/shared/ui/Notice';
import { isReversible } from '../common/isReversible';
import { formatShort, withSymbol } from '../common/money';
import { BalanceBar } from './BalanceBar';
import { PAGES, postDocument } from './document.api';
import type { DocumentData, DocumentPageProps } from './document.types';
import { DocumentHead } from './DocumentHead';
import { balanceOf, DIRECTIONS, KINDS, rulesOf, showDate, storedForm } from './documentForm';
import { sideName } from './DocumentLines';
import { PostDialog } from './PostDialog';
import { ReversalDialog } from './ReversalDialog';

export interface DocumentViewProps {
    props: DocumentPageProps;
    document: DocumentData;
}

function noteOf(document: DocumentData): string {
    if (document.status === 'draft') {
        return 'Черновик не меняет остатки.';
    }
    if (document.fromCash) {
        return 'Документ меняется только вместе с операцией ДДС.';
    }
    if (document.fromAccrual) {
        return 'Документ меняется только вместе с документом ОПиУ.';
    }
    if (document.kind === 'opening') {
        return 'Начальные остатки не меняются и не сторнируются. Ошибку исправляет корректировка.';
    }

    return document.reversal !== null ? 'Документ отменён сторно и на остатки больше не влияет.' : 'Проведённый документ не меняется. Ошибку исправляет сторно.';
}

/** Просмотр: проведённый документ или черновик, который пользователь не может править. */
export function DocumentView({ props, document }: DocumentViewProps): JSX.Element {
    const { csrfToken, today, permissions, book } = props;
    const arrived = useArrivedNotice();
    const [hidden, setHidden] = useState(false);
    const posted = document.status === 'posted';
    const canReverse = isReversible(document, permissions.post);
    const canPost = permissions.post && !posted;
    const [dialog, setDialog] = useState<'post' | 'reverse' | null>(() => (canReverse && new URLSearchParams(window.location.search).get('reverse') === '1' ? 'reverse' : null));
    const rules = useMemo(() => rulesOf(props, currencySymbol(book.currency)), [props, book.currency]);
    const form = useMemo(() => storedForm(props), [props]);
    const close = (): void => {
        setDialog(null);
        window.history.replaceState(null, '', PAGES.document(document.id));
    };

    return (
        <>
            <DocumentHead title={`Документ № ${document.number}`} lead={`${KINDS[document.kind]} от ${showDate(document.date)}`} status={document.status} reversed={document.reversal !== null} documentId={document.id}>
                {document.cashSource !== null && <a className="btn" href={PAGES.cash(document.cashSource)}><i className="ti ti-external-link me-1" aria-hidden="true" />Источник ДДС</a>}
                {document.accrualSource !== null && <a className="btn" href={PAGES.profitDocument(document.accrualSource)}><i className="ti ti-external-link me-1" aria-hidden="true" />Документ ОПиУ</a>}
                {canReverse && <button type="button" className="btn" onClick={() => setDialog('reverse')}><i className="ti ti-arrow-back-up me-1" aria-hidden="true" />Оформить сторно</button>}
                {canPost && <button type="button" className="btn btn-primary" onClick={() => setDialog('post')}>Провести</button>}
            </DocumentHead>
            <NoticeBar notice={hidden ? null : arrived} onClose={() => setHidden(true)} />
            {document.fromCash && (
                <div className="alert alert-info vf-df-lock" role="status">
                    <i className="ti ti-arrows-exchange" aria-hidden="true" />
                    <div><strong>Документ создан из операции ДДС.</strong> Чтобы исправить его, измените операцию — баланс обновится сам.</div>
                </div>
            )}
            {document.fromAccrual && (
                <div className="alert alert-info vf-df-lock" role="status">
                    <i className="ti ti-file-invoice" aria-hidden="true" />
                    <div><strong>Документ создан из документа ОПиУ.</strong> Чтобы исправить его, измените документ ОПиУ — баланс обновится сам.</div>
                </div>
            )}
            <div className="vf-docform-grid vf-docform-grid--aside vf-bd">
                <div className="vf-docform-main">
                    <section className="card vf-docform-section vf-bd-lines">
                        <div className="card-header"><h2 className="card-title">Изменения по счетам</h2></div>
                        {form.lines.length === 0 ? <div className="vf-bd-empty">{document.kind === 'opening' ? 'Начало учёта с нулевыми остатками.' : 'Строк нет.'}</div> : (
                            <table className="table card-table vf-bd-table vf-bd-read">
                                <thead><tr><th>Счёт</th><th>Изменение</th><th className="text-end">Сумма</th></tr></thead>
                                <tbody>
                                    {document.lines.map((line) => {
                                        const account = rules.accounts.get(line.accountId);
                                        const direction = DIRECTIONS.find((item) => item.id === line.direction);

                                        return (
                                            <tr key={line.accountId}>
                                                <td className="vf-bd-c-acc">
                                                    <a className="vf-bd-name" href={PAGES.account(line.accountId)}>{account?.name}</a>
                                                    {account !== undefined && <div className="vf-bd-sub"><span className="vf-bd-side">{sideName(account.side)}</span> · {account.article} · {account.code}</div>}
                                                </td>
                                                <td className="vf-bd-c-dir"><span className="vf-bd-move"><i className={`ti ${direction?.icon ?? ''}`} aria-hidden="true" />{direction?.label}</span></td>
                                                <td className="vf-bd-c-sum vf-bd-num">{withSymbol(formatShort(BigInt(line.amount), rules.digits), rules.symbol)}</td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        )}
                        {form.lines.length > 0 && <BalanceBar balance={balanceOf(form, rules)} rules={rules} />}
                    </section>
                </div>
                <aside className="vf-docform-aside">
                    <section className="card vf-docform-section">
                        <div className="card-header"><h2 className="card-title">О документе</h2></div>
                        <div className="card-body">
                            <dl className="vf-bd-info">
                                <div><dt>Основание</dt><dd>{document.reason.trim() === '' ? 'Не указано' : document.reason}</dd></div>
                                <div><dt>Вид</dt><dd>{KINDS[document.kind]}</dd></div>
                                <div><dt>Учётная дата</dt><dd>{showDate(document.date)}</dd></div>
                                {document.postedAt !== null && <div><dt>Проведён</dt><dd>{document.postedAt}<br />{document.postedBy}</dd></div>}
                                {document.original !== null && <div><dt>Исходный документ</dt><dd><a href={PAGES.document(document.original.id)}>№ {document.original.number}</a></dd></div>}
                                {document.reversal !== null && <div><dt>Сторнирующий документ</dt><dd><a href={PAGES.document(document.reversal.id)}>№ {document.reversal.number}</a></dd></div>}
                            </dl>
                            <p className="vf-bd-note">{noteOf(document)}</p>
                        </div>
                    </section>
                </aside>
            </div>
            {dialog === 'post' && (
                <PostDialog
                    form={form}
                    rules={rules}
                    onConfirm={(confirmZero) => postDocument(document.id, { version: document.version, confirmZero }, csrfToken).then(() => {
                        leaveNotice('Документ проведён, остатки обновлены.');
                        window.location.reload();
                    })}
                    onClose={() => setDialog(null)}
                />
            )}
            {dialog === 'reverse' && (
                <ReversalDialog
                    document={document}
                    today={today}
                    csrfToken={csrfToken}
                    onDone={(id) => {
                        leaveNotice(`Документ № ${document.number} сторнирован, остатки возвращены.`);
                        window.location.assign(PAGES.document(id));
                    }}
                    onClose={close}
                />
            )}
        </>
    );
}
