import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { ROUTES } from './counterparties.api';
import { shortType } from './counterparties.types';
import type { CounterpartyRow } from './counterparties.types';

export interface CounterpartyRowViewProps {
    item: CounterpartyRow;
    canWrite: boolean;
    /** Идёт запрос по названию — кнопки недоступны. */
    busy: boolean;
    onApplyName: () => void;
    onResetName: () => void;
    onArchive: () => void;
}

/** Строка списка: название с исходным и предложенным, реквизиты, статус и меню «⋯». */
export function CounterpartyRowView({ item, canWrite, busy, onApplyName, onResetName, onArchive }: CounterpartyRowViewProps): JSX.Element {
    const suggestion = item.suggestion ?? null;
    const renamed = item.shownName !== item.name;
    // Ручное название закреплено и тогда, когда совпадает с исходным: снять его можно только здесь.
    const canReset = canWrite && item.manualName && !item.archived;

    return (
        <tr className={item.archived ? 'vf-row-muted' : undefined} data-id={item.id}>
            <td>
                <a href={ROUTES.edit(item.id)} className="vf-strong">{item.shownName}</a>
                {(renamed || canReset) && (
                    <div className="vf-name-origin">
                        {renamed && <span className="vf-clip" title={item.name}>Исходное: {item.name}</span>}
                        {canReset && (
                            <button type="button" className="vf-link-btn" disabled={busy} aria-label={`Вернуть исходное название «${item.name}»`} onClick={onResetName}>Вернуть исходное</button>
                        )}
                    </div>
                )}
                {suggestion !== null && (
                    <div className="vf-name-suggest">
                        <i className="ti ti-alert-triangle" aria-hidden="true" />
                        <span className="vf-clip" title={suggestion}>Предложено: {suggestion}</span>
                        {canWrite && (
                            <>
                                <span aria-hidden="true">·</span>
                                <button type="button" className="vf-link-btn" disabled={busy} aria-label={`Применить предложенное название «${suggestion}» для «${item.shownName}»`} onClick={onApplyName}>Применить</button>
                            </>
                        )}
                    </div>
                )}
            </td>
            <td className="vf-num">{item.inn ?? '—'}</td>
            <td className="vf-num">{item.kpp ?? '—'}</td>
            <td className="vf-sub">{shortType(item.type)}</td>
            <td><span className={`badge vf-status ${item.archived ? 'bg-secondary-lt' : 'bg-success-lt'}`}>{item.archived ? 'В архиве' : 'Активен'}</span></td>
            <td className="vf-actions text-end">
                <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn vf-ops-icon" ariaLabel={`Действия: ${item.shownName}`}>
                    {(close) => (
                        <>
                            <a className="dropdown-item" role="menuitem" href={ROUTES.edit(item.id)}><i className="ti ti-pencil me-2" aria-hidden="true" />{canWrite ? 'Редактировать' : 'Открыть'}</a>
                            <a className="dropdown-item" role="menuitem" href={ROUTES.settlements(item.id)}><i className="ti ti-scale me-2" aria-hidden="true" />Взаиморасчёты</a>
                            {canWrite && (
                                <>
                                    <div className="dropdown-divider" role="separator" />
                                    <button type="button" className={item.archived ? 'dropdown-item' : 'dropdown-item text-danger'} role="menuitem" onClick={() => { close(); onArchive(); }}>
                                        <i className={`ti me-2 ${item.archived ? 'ti-archive-off' : 'ti-archive'}`} aria-hidden="true" />{item.archived ? 'Вернуть из архива' : 'В архив'}
                                    </button>
                                </>
                            )}
                        </>
                    )}
                </DropdownMenu>
            </td>
        </tr>
    );
}
