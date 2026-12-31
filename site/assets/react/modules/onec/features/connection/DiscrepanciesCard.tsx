import { useState } from 'react';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { Money } from '../documents/parts';
import type { ConnectionCard, Decision, Discrepancy } from './connection.types';

const labels: Record<string, string> = {
    updated: 'Операция обновлена', restored: 'Операция восстановлена', deactivated: 'Операция отменена',
    apply: 'Применено из 1С', keep: 'Сохранено в сервисе', cancel: 'Отмена подтверждена', undo: 'Исправление отменено',
    manual_override_conflict: 'Операцию изменили и в сервисе, и в 1С',
    missing_in_snapshot: 'Документа нет в полном снимке',
    manual_deletion: 'Операция удалена вручную',
    ambiguous_source: 'Требуется проверка источника',
    account_unlinked: 'Привяжите банковский счёт',
    closed_period: 'Период закрыт',
    currency_mismatch: 'Валюты не совпадают',
    linked_transaction: 'Проверьте связанные документы и разбивку',
    snapshot_collision: 'Разные данные на одно время чтения',
};

const commands: Record<Decision, string> = {
    apply: 'Применить из 1С', keep: 'Оставить в сервисе', cancel: 'Подтвердить отмену', undo: 'Отменить последнее исправление',
};

interface DiscrepanciesProps {
    card: ConnectionCard;
    page: number;
    onPage: (page: number) => void;
    canWrite: boolean;
    busy: boolean;
    onDecision: (item: Discrepancy, decision: Decision) => Promise<void>;
}

export function DiscrepanciesCard({ card, page, onPage, canWrite, busy, onDecision }: DiscrepanciesProps): JSX.Element {
    const [org, setOrg] = useState('');
    const [type, setType] = useState('');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [status, setStatus] = useState('open');
    const [confirm, setConfirm] = useState<{ item: Discrepancy; decision: Decision } | null>(null);
    const items = card.discrepancies.filter((item) => (!org || item.organization_guid === org) && (!type || item.issue === type)
        && (!from || item.source_date >= from) && (!to || item.source_date <= to) && (!status || item.state === status));
    const types = [...new Set(card.discrepancies.map((item) => item.issue))];

    return (
        <section className="card vf-ops mb-3" aria-labelledby="onec-issues">
            <div className="card-header"><h2 className="card-title" id="onec-issues">Расхождения и решения</h2></div>
            <div className="card-body">
                <div className="row g-2">
                    <div className="col-md-3">
                        <select aria-label="Организация" className="form-select" value={org} onChange={(event) => setOrg(event.target.value)}>
                            <option value="">Все организации</option>
                            {card.organizations.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
                        </select>
                    </div>
                    <div className="col-md-3">
                        <select aria-label="Тип расхождения" className="form-select" value={type} onChange={(event) => setType(event.target.value)}>
                            <option value="">Все типы</option>
                            {types.map((code) => <option key={code} value={code}>{labels[code] ?? code}</option>)}
                        </select>
                    </div>
                    <div className="col-md-2">
                        <select aria-label="Состояние" className="form-select" value={status} onChange={(event) => setStatus(event.target.value)}>
                            <option value="open">Открытые</option><option value="resolved">Решённые</option><option value="">Все</option>
                        </select>
                    </div>
                    <div className="col-md-2"><input className="form-control" aria-label="Дата с" type="date" value={from} onChange={(event) => setFrom(event.target.value)} /></div>
                    <div className="col-md-2"><input className="form-control" aria-label="Дата по" type="date" value={to} onChange={(event) => setTo(event.target.value)} /></div>
                </div>
                {items.length === 0 && <div className="text-secondary mt-3">По выбранным условиям записей нет.</div>}
                {(page > 1 || card.discrepancies.length >= 100) && (
                    <div className="d-flex flex-wrap gap-2 mt-3 align-items-center">
                        <button className="btn btn-sm" type="button" disabled={busy || page === 1} onClick={() => onPage(page - 1)}>Назад</button>
                        <span className="text-secondary">Страница {page} · фильтры применяются к текущей странице</span>
                        <button className="btn btn-sm" type="button" disabled={busy || card.discrepancies.length < 100} onClick={() => onPage(page + 1)}>Далее</button>
                    </div>
                )}
            </div>
            <div className="list-group list-group-flush">
                {items.map((item) => {
                    const open = item.state === 'open';
                    const actions: Decision[] = [];
                    if (canWrite && open && card.connection.reconcile_enabled) {
                        if (item.issue === 'manual_override_conflict' && item.active) actions.push('apply');
                        if ((item.issue === 'missing_in_snapshot' || (item.issue === 'manual_override_conflict' && !item.active)) && card.can_cancel) actions.push('cancel');
                        if (item.current_amount !== null && ['manual_override_conflict', 'missing_in_snapshot', 'manual_deletion', 'linked_transaction',
                            'closed_period', 'currency_mismatch', 'account_unlinked', 'ambiguous_source'].includes(item.issue)) actions.push('keep');
                    }
                    if (canWrite && !open && item.reversible && card.can_cancel) actions.push('undo');

                    return (
                        <div className="list-group-item" key={item.guid + item.package_id + item.issue}>
                            <strong>{card.organizations.find((row) => row.id === item.organization_guid)?.name} · {labels[item.issue] ?? item.issue}</strong>
                            <div className="small text-secondary text-break">Пакет {item.package_id} · GUID {item.guid}</div>
                            <div className="row my-2">
                                <div className="col-md-4">Было в 1С · <Money value={item.base_amount} /> {item.base_date && formatDateRu(item.base_date)}</div>
                                <div className="col-md-4">В сервисе · {item.current_direction === 'OUTFLOW' && '−'}<Money value={item.current_amount} currency={item.current_currency} /> {item.current_date && formatDateRu(item.current_date)}
                                    <div className="small text-secondary">{card.money_accounts.find((row) => row.id === item.current_account)?.name}</div>
                                </div>
                                <div className="col-md-4">Из 1С · {!item.active && <strong>Отмена движения · </strong>}{item.issue === 'missing_in_snapshot' ? 'Нет в выборке' : <>{item.direction === 'OUTFLOW' && '−'}<Money value={item.amount} currency={item.currency} /> {formatDateRu(item.source_date)}</>}
                                    <div className="small text-secondary">{card.bank_accounts.find((row) => row.id === item.bank)?.number}</div>
                                </div>
                            </div>
                            <div className="btn-list">{actions.map((decision) => (
                                <button key={decision} className="btn btn-sm" type="button" disabled={busy} onClick={() => setConfirm({ item, decision })}>{commands[decision]}</button>
                            ))}</div>
                        </div>
                    );
                })}
            </div>
            {confirm && <ConfirmDialog text={`${commands[confirm.decision]} для документа ${confirm.item.guid}?`} confirmLabel={commands[confirm.decision]}
                busyLabel="Сохранение…" confirmClass="btn-primary" onConfirm={() => onDecision(confirm.item, confirm.decision)} onClose={() => setConfirm(null)} />}
        </section>
    );
}
