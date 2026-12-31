import { formatDateRu } from '@/react/shared/period/periodPresets';
import type { ConnectionCard } from './connection.types';
import { dateTimeRu } from './format';

interface ExchangeProps {
    card: ConnectionCard;
    busy: boolean;
    canWrite: boolean;
    onAuto: (org: string, kind: string, allowed: boolean) => void;
}

const kinds = [['bank_statements', 'Выписки'], ['invoices', 'Счета покупателям']] as const;

export function ExchangeCard({ card, busy, canWrite, onAuto }: ExchangeProps): JSX.Element | null {
    if (card.organizations.length === 0) {
        return null;
    }
    const active = card.connection.status === 'connected';

    return (
        <section className="card vf-ops mb-3" aria-labelledby="onec-auto">
            <div className="card-header">
                <div>
                    <h2 className="card-title" id="onec-auto">Контроль автообмена</h2>
                    <div className="text-secondary">Расписание задаётся в 1С. Через 24 часа без успешной загрузки владелец компании получит письмо.</div>
                </div>
            </div>
            <div className="table-responsive">
                <table className="table card-table table-vcenter vf-ops-table">
                    <thead><tr><th>Организация</th><th>Данные</th><th>Контроль</th><th>Период</th><th>Последний успех, UTC</th><th>Состояние</th></tr></thead>
                    <tbody>
                        {card.organizations.flatMap((org) => kinds.map(([kind, label]) => {
                            const state = card.exchange.find((row) => row.organization_guid === org.id && row.kind === kind);
                            const available = active && org.present && org.export_allowed;
                            const enabled = state?.enabled ?? false;
                            const period = state?.period_from && state.period_to ? `${formatDateRu(state.period_from)}–${formatDateRu(state.period_to)}` : '—';
                            const recent = card.packages.some((item) => item.package_id === state?.package_id);

                            return (
                                <tr key={org.id + kind}>
                                    <td>{org.name}</td>
                                    <td>{label}</td>
                                    <td>
                                        {canWrite ? (
                                            <label className="form-check form-switch mb-0">
                                                <input type="checkbox" className="form-check-input" role="switch" checked={enabled}
                                                    aria-label={`Контроль автообмена, ${org.name}, ${label}`} disabled={busy || (!available && !enabled)}
                                                    onChange={(event) => onAuto(org.id, kind, event.target.checked)} />
                                            </label>
                                        ) : (enabled ? 'Включён' : 'Выключен')}
                                    </td>
                                    <td>{recent ? <a href={`#package-${state?.package_id}`}>{period}</a> : period}</td>
                                    <td>{dateTimeRu(state?.success_at ?? null)}</td>
                                    <td>
                                        {available ? (state?.success === true ? 'Успешно' : state?.success === false ? 'Проверьте пакет' : 'Нет данных') : 'Загрузка отключена'}
                                        {state?.overdue && <div className="text-danger">Нет успешной загрузки больше суток</div>}
                                    </td>
                                </tr>
                            );
                        }))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
