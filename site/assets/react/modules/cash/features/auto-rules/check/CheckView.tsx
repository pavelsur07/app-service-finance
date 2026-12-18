import { currencySymbol } from '@/react/shared/format/amount';
import { Amount } from '@/react/shared/ui/Amount';
import type { CheckResult } from '../common/autoRules.api';
import { formatDateRu } from '../common/format';
import { PreviewDiagnostics } from '../common/PreviewDiagnostics';
import { PreviewImpact } from '../common/PreviewImpact';
import { ROUTES } from '../common/routes';

export const CHECK_COLUMNS = ['Дата', 'Счет', 'Сумма', 'Статья', 'Проект', 'ЦФО', 'Контрагент', 'Описание', 'План', 'Статус и правила', ''] as const;

export interface CheckViewProps {
    result: CheckResult;
}

type Breakdown = CheckResult['breakdowns']['by_month'];

/** Результат проверки правила (бывший `check.html.twig`), только пропсы. */
export function CheckView({ result }: CheckViewProps): JSX.Element {
    const { summary } = result;
    const cards = [
        { label: 'Проверено', value: summary.scanned },
        { label: 'Совпало с правилом', value: summary.matched },
        { label: 'Будут изменения', value: summary.would_change },
        { label: 'Без изменений', value: summary.no_change },
        { label: 'Пропущено', value: summary.skipped },
        { label: 'С конфликтами', value: summary.conflicts },
    ];
    const breakdowns: { title: string; rows: Breakdown }[] = [
        { title: 'По месяцам', rows: result.breakdowns.by_month },
        { title: 'По валютам', rows: result.breakdowns.by_currency },
        { title: 'По итоговой статье', rows: result.breakdowns.by_category },
        { title: 'По итоговому проекту', rows: result.breakdowns.by_project },
        { title: 'По итоговому ЦФО', rows: result.breakdowns.by_responsibility_center },
    ];

    return (
        <>
            <PreviewImpact preview={result.preview} />
            <PreviewDiagnostics preview={result.preview} />
            <div
                className="row row-cards mb-3 auto-rule-preview-summary"
                data-scanned={summary.scanned}
                data-matched={summary.matched}
                data-would-change={summary.would_change}
                data-conflicts={summary.conflicts}
            >
                {cards.map((card) => (
                    <div key={card.label} className="col-sm-6 col-lg-2">
                        <div className="card card-sm">
                            <div className="card-body">
                                <div className="text-muted">{card.label}</div>
                                <div className="h2 mb-0">{card.value}</div>
                            </div>
                        </div>
                    </div>
                ))}
            </div>

            <div className="card card-body mb-3">
                <div className="fw-bold mb-2">Изменения по полям</div>
                <div className="d-flex flex-wrap gap-3">
                    {result.changes_by_field.map((change) => <span key={change.field}>{change.label}: <strong>{change.count}</strong></span>)}
                </div>
            </div>

            <div className="row row-cards mb-3">
                {breakdowns.map((breakdown) => (
                    <div key={breakdown.title} className="col-lg-6">
                        <div className="card h-100">
                            <div className="card-header"><h3 className="card-title">{breakdown.title}</h3></div>
                            <div className="table-responsive">
                                <table className="table table-sm table-vcenter mb-0">
                                    <thead>
                                        <tr><th>Группа</th><th className="text-end">Совпало</th><th className="text-end">Изменится</th><th className="text-end">Конфликты</th><th className="text-end">Пропущено</th></tr>
                                    </thead>
                                    <tbody>
                                        {breakdown.rows.map((row) => (
                                            <tr key={row.key}>
                                                <td>{row.label}</td>
                                                <td className="text-end">{row.matched}</td>
                                                <td className="text-end">{row.would_change}</td>
                                                <td className="text-end">{row.conflicts}</td>
                                                <td className="text-end">{row.skipped}</td>
                                            </tr>
                                        ))}
                                        {breakdown.rows.length === 0 && <tr><td colSpan={5} className="text-center text-muted">Нет данных</td></tr>}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                ))}
            </div>

            <div className="card">
                <div className="table-responsive">
                    <table className="table table-vcenter">
                        <thead>
                            <tr>
                                <th>Дата</th><th>Счет</th><th className="text-end">Сумма{result.all_rub && ', ₽'}</th>
                                <th>Статья</th><th>Проект</th><th>ЦФО</th><th>Контрагент</th><th>Описание</th><th>План</th><th>Статус и правила</th>
                                <th><span className="visually-hidden">Действия</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {result.rows.map((row) => {
                                const t = row.transaction;

                                return (
                                    <tr key={t.id} className={row.muted ? 'text-muted' : undefined}>
                                        <td>{formatDateRu(t.occurred_at)}</td>
                                        <td>{t.account_name}</td>
                                        <td className="text-end text-nowrap"><Amount value={t.amount} currency={result.all_rub ? null : currencySymbol(t.currency)} /></td>
                                        <td>{t.category_name}</td>
                                        <td>{t.project_name}</td>
                                        <td>{t.responsibility_center_label}</td>
                                        <td>{t.counterparty_name}</td>
                                        <td>{t.description}</td>
                                        <td className="auto-rule-preview-plan">
                                            {row.plan.changes.length > 0
                                                ? row.plan.changes.map((change) => <div key={change.field}><strong>{change.label}:</strong> {change.from} → {change.to}</div>)
                                                : <span className="text-muted">Без изменений</span>}
                                            {row.plan.category_issue && <div className="text-warning mt-1">{row.plan.category_issue}</div>}
                                            {row.plan.pair_issue && <div className="text-warning mt-1"><strong>{row.plan.pair_issue.code}:</strong> {row.plan.pair_issue.label}</div>}
                                        </td>
                                        <td>
                                            <span className={`badge bg-${row.status.tone}-lt`}>{row.status.label}</span>
                                            {row.status.notes.map((note) => <div key={note} className="small mt-1">{note}</div>)}
                                            {row.fields.length > 0 && (
                                                <div className="small mt-2">
                                                    {row.fields.map((field) => <div key={field.field} className={field.conflict ? 'text-danger' : undefined}>{field.text}</div>)}
                                                </div>
                                            )}
                                        </td>
                                        <td className="text-nowrap"><a className="btn btn-sm btn-info" href={ROUTES.transaction(t.id)}>Просмотр</a></td>
                                    </tr>
                                );
                            })}
                            {result.rows.length === 0 && <tr><td colSpan={11} className="text-center text-muted">Совпадений нет</td></tr>}
                        </tbody>
                    </table>
                </div>
            </div>
        </>
    );
}
