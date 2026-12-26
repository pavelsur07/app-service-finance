import type { ReactNode } from 'react';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { clip } from '@/react/shared/format/clip';
import { navClick } from '@/react/shared/lib/navClick';
import { settingsHref } from './address';
import type { Tab } from './address';
import type { DocumentsPageProps } from './documents.types';
import { periodText } from './parts';

const TABS: readonly { id: Tab; label: string }[] = [
    { id: 'invoices', label: 'Счета' },
    { id: 'statements', label: 'Выписки' },
];

export interface DocumentsViewProps extends DocumentsPageProps {
    tab: Tab;
    tabHref: (tab: Tab) => string;
    onTab: (tab: Tab) => void;
    onConnection: (id: string) => void;
    /** Отбор вкладки — в одной строке с подключением. */
    filters: ReactNode;
    children: ReactNode;
}

/** Рамка экрана «Документы 1С» по образцу «Операций ДДС»: шапка, подключение, вкладки. */
export function DocumentsView(props: DocumentsViewProps): JSX.Element {
    const { connectionId, connections, tab, children } = props;
    const period = props.lastPeriods[tab];
    const name = connections.find(({ id }) => id === connectionId)?.name ?? '';

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">1С:Предприятие</li>
                            <li className="breadcrumb-item active" aria-current="page">Документы 1С</li>
                        </ol>
                    </nav>
                    <h1>Документы 1С · {name}</h1>
                    <p className="vf-ops-head__lead">
                        Выгрузка запускается в 1С. Последняя загрузка: {props.lastSuccessAt ?? 'ещё не было'}.
                        {period !== null && ` Последний пакет за ${periodText(period)}.`}
                    </p>
                </div>
                <div className="btn-list d-print-none">
                    <a href={settingsHref(connectionId)} className="btn">
                        <i className="ti ti-settings me-1" aria-hidden="true" />
                        Настройки и журнал
                    </a>
                </div>
            </div>

            <div className="card cashflow-ops vf-ops mb-4">
                <div className="card-header">
                    <ul className="nav nav-tabs card-header-tabs">
                        {TABS.map(({ id, label }) => (
                            <li key={id} className="nav-item">
                                <a
                                    className={id === tab ? 'nav-link active' : 'nav-link'}
                                    href={props.tabHref(id)}
                                    aria-current={id === tab ? 'page' : undefined}
                                    onClick={navClick(() => props.onTab(id))}
                                >
                                    {label}
                                </a>
                            </li>
                        ))}
                    </ul>
                </div>
                <div className="vf-ops-filterbar d-print-none">
                    <div className="vf-ops-filterbar__row">
                        <FilterPill label={`Подключение: ${clip(name)}`} active={false} dialogLabel="Подключение 1С" popClassName="vf-ops-pop--sm">
                            {(close) => (
                                <ListPicker
                                    items={connections.map((item) => ({ id: item.id, label: item.name, hint: item.disabled ? 'отключено' : undefined }))}
                                    selectedId={connectionId}
                                    onSelect={(item) => {
                                        close();
                                        if (item !== null && item.id !== connectionId) {
                                            props.onConnection(item.id);
                                        }
                                    }}
                                />
                            )}
                        </FilterPill>
                        {props.filters}
                    </div>
                </div>
                {children}
            </div>
        </>
    );
}
