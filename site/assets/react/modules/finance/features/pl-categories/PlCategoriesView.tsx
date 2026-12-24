import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { CategoryRow } from './CategoryRow';
import { ROUTES } from './plCategories.api';
import type { Category, MoveDirection, Notice } from './plCategories.types';
import { isSearch, totalText, unknownCodesText } from './tree';
import type { TreeRow } from './tree';

export interface PlCategoriesViewProps {
    canWrite: boolean;
    notice: Notice | null;
    onNoticeClose: () => void;
    loaded: boolean;
    /** Список перечитывается или статья перемещается: таблица недоступна. */
    busy: boolean;
    error: string | null;
    denied: boolean;
    onRetry: () => void;
    items: readonly Category[];
    rows: readonly TreeRow[];
    query: string;
    onQuery: (query: string) => void;
    /** Есть что раскрывать: хотя бы у одной статьи есть вложенные. */
    hasBranches: boolean;
    allOpen: boolean;
    onToggleAll: () => void;
    onToggle: (id: string) => void;
    onMove: (item: Category, direction: MoveDirection) => void;
    onDelete: (item: Category) => void;
}

/** Экран «Категории ОПиУ», только пропсы. */
export function PlCategoriesView(props: PlCategoriesViewProps): JSX.Element {
    const { canWrite, items, rows, query } = props;
    const searching = isSearch(query);
    const broken = items.filter((item) => item.unknownCodes.length > 0);
    const addButton = (className: string): JSX.Element => (
        <a className={className} href={ROUTES.new}><i className="ti ti-plus me-1" aria-hidden="true" />Добавить статью</a>
    );

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Справочники</li>
                            <li className="breadcrumb-item active" aria-current="page">Категории ОПиУ</li>
                        </ol>
                    </nav>
                    <h1>Категории ОПиУ</h1>
                    <p className="vf-ops-head__lead">Строки отчёта о прибылях и убытках: из каких статей складываются выручка, расходы и прибыль.</p>
                </div>
                <div className="btn-list vf-pl-actions">
                    {canWrite && addButton('btn btn-primary')}
                    <DropdownMenu label="Импорт и выгрузка" buttonClassName="btn dropdown-toggle">
                        {(close) => (
                            <>
                                {canWrite && (
                                    <a className="dropdown-item" role="menuitem" href={ROUTES.import}><i className="ti ti-file-import me-2" aria-hidden="true" />Импорт статей…</a>
                                )}
                                <a className="dropdown-item" role="menuitem" href={ROUTES.export} download onClick={close}><i className="ti ti-download me-2" aria-hidden="true" />Выгрузить в файл</a>
                            </>
                        )}
                    </DropdownMenu>
                </div>
            </div>

            {props.notice !== null && (
                <div className={`alert alert-${props.notice.variant} alert-dismissible mb-3`} role={props.notice.variant === 'danger' ? 'alert' : 'status'}>
                    <span>{props.notice.text}</span>
                    <button type="button" className="btn-close" aria-label="Закрыть" onClick={props.onNoticeClose} />
                </div>
            )}

            {props.error !== null && (
                <div className="alert alert-danger d-flex align-items-center gap-2" role="alert">
                    {props.denied
                        ? <span>{props.error}</span>
                        : <span><strong>Не удалось загрузить статьи.</strong> Проверьте связь и попробуйте ещё раз.</span>}
                    {!props.denied && <button type="button" className="btn btn-sm ms-auto" onClick={props.onRetry}>Повторить</button>}
                </div>
            )}

            {!props.loaded && props.error === null && <div className="card vf-ops-empty" role="status">Загрузка…</div>}

            {props.loaded && items.length === 0 && (
                <div className="card vf-pl-empty">
                    <h2>Статей пока нет</h2>
                    <p>Начните с базового шаблона: он создаст типовые статьи выручки, расходов и прибыли. Потом их можно переименовать и дополнить.</p>
                    {canWrite && (
                        <div className="btn-list justify-content-center">
                            <a className="btn btn-primary" href={ROUTES.importTemplate}>Применить базовый шаблон</a>
                            {addButton('btn')}
                        </div>
                    )}
                </div>
            )}

            {broken.length > 0 && (
                <div className="alert alert-warning vf-pl-alert" role="alert">
                    <i className="ti ti-alert-triangle" aria-hidden="true" />
                    <div>
                        <strong>Формулы ссылаются на коды, которых нет.</strong> В отчёте вместо них подставляется ноль — эти строки посчитаны неверно.
                        <ul>
                            {broken.map((item) => (
                                <li key={item.id}>
                                    «{item.name}»: {unknownCodesText(item.unknownCodes)}{' '}
                                    <button type="button" className="btn btn-link p-0" onClick={() => props.onQuery(item.name)}>Показать</button>
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>
            )}

            {items.length > 0 && (
                <section className="card vf-pl" aria-label="Категории ОПиУ">
                    <div className="vf-pl-bar">
                        <div className="input-icon vf-pl-search">
                            <span className="input-icon-addon"><i className="ti ti-search" aria-hidden="true" /></span>
                            <input
                                type="search"
                                className="form-control"
                                placeholder="Найти по названию или коду"
                                aria-label="Найти статью"
                                value={query}
                                onChange={(e) => props.onQuery(e.target.value)}
                            />
                        </div>
                        <button type="button" className="btn" disabled={searching || !props.hasBranches} onClick={props.onToggleAll}>
                            <i className={`ti ${props.hasBranches && props.allOpen ? 'ti-chevrons-up' : 'ti-chevrons-down'} me-1`} aria-hidden="true" />
                            {props.hasBranches && props.allOpen ? 'Свернуть все' : 'Развернуть все'}
                        </button>
                        <span className="vf-pl-total" role="status">{searching ? `Найдено: ${rows.filter((row) => row.hit).length}` : totalText(items)}</span>
                    </div>
                    {rows.length > 0 && (
                        <div
                            className="table-responsive"
                            aria-busy={props.busy}
                            // Пока список меняется, строки недоступны ни мышью, ни с клавиатуры (`inert` нет в типах React 18).
                            ref={(el) => el?.toggleAttribute('inert', props.busy)}
                        >
                            <table className="table card-table table-vcenter vf-pl-table">
                                <thead>
                                    <tr>
                                        <th>Статья</th>
                                        <th>Тип</th>
                                        <th>Движение</th>
                                        <th>Код</th>
                                        <th>Используется</th>
                                        <th className="vf-pl-act"><span className="visually-hidden">Действия</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((row) => (
                                        <CategoryRow
                                            key={row.item.id}
                                            row={row}
                                            searching={searching}
                                            canWrite={canWrite}
                                            onToggle={() => props.onToggle(row.item.id)}
                                            onMove={(direction) => props.onMove(row.item, direction)}
                                            onDelete={() => props.onDelete(row.item)}
                                        />
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    {rows.length === 0 && (
                        <div className="vf-pl-none">Ничего не найдено. <button type="button" className="btn btn-link p-0" onClick={() => props.onQuery('')}>Сбросить поиск</button></div>
                    )}
                    <div className="vf-pl-legend">
                        <span><i className="ti ti-file-text" aria-hidden="true" /><b>Статья</b> — сюда попадают суммы из документов ОПиУ</span>
                        <span><i className="ti ti-sum" aria-hidden="true" /><b>Итог</b> — сумма вложенных статей</span>
                        <span><i className="ti ti-math-function" aria-hidden="true" /><b>Показатель</b> — считается по формуле из кодов статей</span>
                    </div>
                </section>
            )}
        </>
    );
}
