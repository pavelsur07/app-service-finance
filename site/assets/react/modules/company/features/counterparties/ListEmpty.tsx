import type { MouseEventHandler } from 'react';
import { ROUTES } from './counterparties.api';

export interface ListEmptyProps {
    /** Список сужен поиском или типом. */
    narrowed: boolean;
    archived: boolean;
    canWrite: boolean;
    resetHref: string;
    onReset: MouseEventHandler<HTMLAnchorElement>;
}

/** Пустой список: ничего не найдено или контрагентов ещё нет. */
export function ListEmpty({ narrowed, archived, canWrite, resetHref, onReset }: ListEmptyProps): JSX.Element {
    if (narrowed) {
        return (
            <div className="vf-empty">
                <span className="empty-icon" aria-hidden="true"><i className="ti ti-search" /></span>
                <div className="vf-empty__title">Ничего не найдено</div>
                <div className="vf-empty__hint">Измените фильтры или сбросьте их.</div>
                <div className="btn-list"><a href={resetHref} className="btn btn-sm" onClick={onReset}>Сбросить фильтры</a></div>
            </div>
        );
    }

    return (
        <div className="vf-empty">
            <span className="empty-icon" aria-hidden="true"><i className="ti ti-building" /></span>
            <div className="vf-empty__title">Контрагентов пока нет</div>
            <div className="vf-empty__hint">
                {canWrite ? 'Добавьте вручную или загрузите выписку — контрагенты из неё появятся здесь.' : 'Они появятся здесь, когда их добавят или загрузят выписку.'}
                {!archived && ' Архивные скрыты: включите «Показывать архив».'}
            </div>
            {canWrite && (
                <div className="btn-list">
                    <a href={ROUTES.new} className="btn btn-primary btn-sm"><i className="ti ti-plus me-1" aria-hidden="true" />Добавить контрагента</a>
                    <a href={ROUTES.statementImport} className="btn btn-sm">Импорт выписки</a>
                </div>
            )}
        </div>
    );
}
