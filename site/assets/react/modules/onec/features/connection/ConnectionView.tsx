import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { LoadState } from '../documents/parts';
import { DiscrepanciesCard } from './DiscrepanciesCard';
import { ExchangeCard } from './ExchangeCard';
import { BankAccountsCard } from './BankAccountsCard';
import { ROUTES } from './connection.api';
import type { BankAccount, ConnectionCard, ConnectionState, Decision, Discrepancy, IssuedToken, Organization, Pending } from './connection.types';
import { dateTimeRu } from './format';
import { OrganizationsCard } from './OrganizationsCard';
import { PackagesCard } from './PackagesCard';
import { TokenCard } from './TokenCard';

const STATUS_CLASS: Record<ConnectionState['status'], string> = {
    pending: 'bg-yellow-lt',
    connected: 'bg-green-lt',
    error: 'bg-red-lt',
    disabled: 'bg-secondary-lt',
};

export interface ConnectionViewProps {
    connectionId: string;
    page: number;
    onPage: (page: number) => void;
    name: string;
    canWrite: boolean;
    card: ConnectionCard | null;
    loading: boolean;
    error: string | null;
    onRetry: (() => void) | null;
    notice: Notice | null;
    onNoticeClose: () => void;
    token: IssuedToken | null;
    pending: Pending | null;
    /** Идёт сохранение или перечитывание: следующее действие — после него. */
    busy: boolean;
    onAuto: (org: string, kind: string, allowed: boolean) => void;
    onDecision: (item: Discrepancy, decision: Decision) => Promise<void>;
    onExport: (organization: Organization, allowed: boolean) => void;
    onLink: (account: BankAccount, moneyAccountId: string | null) => void;
    onReissue: () => void;
    onDisable: () => void;
}

export function ConnectionView(props: ConnectionViewProps): JSX.Element {
    const { card, canWrite, busy, pending } = props;

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">1С:Предприятие</li>
                            <li className="breadcrumb-item"><a href={ROUTES.connections}>Подключения 1С</a></li>
                            <li className="breadcrumb-item active" aria-current="page">{props.name}</li>
                        </ol>
                    </nav>
                    <h1>{props.name}</h1>
                </div>
                <div className="btn-list d-print-none">
                    <a href={ROUTES.documents(props.connectionId)} className="btn btn-primary">Документы 1С</a>
                    {canWrite && <button type="button" className="btn" disabled={busy} onClick={props.onReissue}>Перевыпустить токен</button>}
                    {canWrite && card !== null && card.connection.status !== 'disabled' && (
                        <button type="button" className="btn btn-outline-danger" disabled={busy} onClick={props.onDisable}>Отключить</button>
                    )}
                </div>
            </div>

            <NoticeBar notice={props.notice} onClose={props.onNoticeClose} />
            {props.token !== null && <TokenCard issued={props.token} />}

            {card === null ? (
                <div className="card vf-ops mb-3">
                    <LoadState loading={props.loading} empty error={props.error} onRetry={props.onRetry} />
                </div>
            ) : (
                <>
                    <StateCard state={card.connection} />
                    <OrganizationsCard items={card.organizations} canWrite={canWrite} busy={busy} pending={pending} onExport={props.onExport} />
                    <BankAccountsCard items={card.bank_accounts} moneyAccounts={card.money_accounts} canWrite={canWrite} busy={busy} pending={pending} onLink={props.onLink} />
                    <ExchangeCard card={card} canWrite={canWrite} busy={busy} onAuto={props.onAuto} />
                    <DiscrepanciesCard page={props.page} onPage={props.onPage} card={card} canWrite={canWrite} busy={busy} onDecision={props.onDecision} />
                    <PackagesCard items={card.packages} organizations={card.organizations} />
                </>
            )}
        </>
    );
}

const versionText = (...parts: (string | null)[]): string => parts.filter(Boolean).join(' ') || '—';

function StateCard({ state }: { state: ConnectionState }): JSX.Element {
    const rows: [string, string][] = [
        ['Конфигурация', versionText(state.config_name, state.config_version)],
        ['Платформа', versionText(state.platform_version)],
        ['Обработка', versionText(state.processor_version)],
        ['Рукопожатие', dateTimeRu(state.last_handshake_at)],
        ['Приём последней части', dateTimeRu(state.last_success_at)],
        ['Успешное применение', dateTimeRu(state.last_applied_at)],
    ];

    return (
        <section className="card mb-3" aria-label="Состояние подключения">
            <div className="card-body">
                <div className="datagrid">
                    <div className="datagrid-item">
                        <div className="datagrid-title">Статус</div>
                        <div className="datagrid-content">
                            <span className={`badge vf-status ${STATUS_CLASS[state.status]}`}>{state.status_label}</span>
                            {!state.reconcile_enabled && <div className="text-secondary mt-2">Повторная выписка не исправляет ранее загруженные операции.</div>}
                        </div>
                    </div>
                    {rows.map(([title, value]) => (
                        <div key={title} className="datagrid-item">
                            <div className="datagrid-title">{title}</div>
                            <div className="datagrid-content text-break">{value}</div>
                        </div>
                    ))}
                </div>
            </div>
        </section>
    );
}
