import { UsagePeriod } from './UsagePeriod';
import { AuditPanel } from './AuditPanel';
import type { useAudit } from './useAudit';
import { CategoryTreeCard, CategoryTreeStatus } from '@/react/shared/category-tree/CategoryTreeCard';
import type { CategoryTree } from '@/react/shared/category-tree/useCategoryTree';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { CategoryRow } from './CategoryRow';
import { totalText, unknownCodesText } from './labels';
import { ROUTES } from './plCategories.api';
import type { Category } from './plCategories.types';

export interface PlCategoriesViewProps {
    canWrite: boolean;
    audit: ReturnType<typeof useAudit>;
    tree: CategoryTree<Category>;
}

/** Экран «Категории ОПиУ», только пропсы. */
export function PlCategoriesView({ canWrite, tree, audit }: PlCategoriesViewProps): JSX.Element {
    const { items } = tree;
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
                <div className="btn-list vf-cat-actions">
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

            <CategoryTreeStatus tree={tree} />
            {items.length > 0 && (
                <div className="btn-list mb-3">
                    <button type="button" className="btn" onClick={() => void audit.run(null)}>Проверить справочник</button>
                    <button type="button" className="btn" onClick={() => void audit.run(null, true)}>Найти дубли с ИИ</button>
                </div>
            )}
            <UsagePeriod audit={audit} />
            <AuditPanel audit={audit} canWrite={canWrite} />

            {tree.loaded && items.length === 0 && (
                <div className="card vf-cat-empty">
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
                <div className="alert alert-warning vf-cat-alert" role="alert">
                    <i className="ti ti-alert-triangle" aria-hidden="true" />
                    <div>
                        <strong>Формулы ссылаются на коды, которых нет.</strong> В отчёте вместо них подставляется ноль — эти строки посчитаны неверно.
                        <ul>
                            {broken.map((item) => (
                                <li key={item.id}>
                                    «{item.name}»: {unknownCodesText(item.unknownCodes)}{' '}
                                    <button type="button" className="btn btn-link p-0" onClick={() => tree.setQuery(item.name)}>Показать</button>
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>
            )}

            {items.length > 0 && (
                <CategoryTreeCard
                    tree={tree}
                    label="Категории ОПиУ"
                    columns={['Статья', 'Тип', 'Движение', 'Код', 'Используется']}
                    total={totalText(items)}
                    legend={
                        <>
                            <span><i className="ti ti-file-text" aria-hidden="true" /><b>Статья</b> — сюда попадают суммы из документов ОПиУ</span>
                            <span><i className="ti ti-sum" aria-hidden="true" /><b>Итог</b> — сумма вложенных статей</span>
                            <span><i className="ti ti-math-function" aria-hidden="true" /><b>Показатель</b> — считается по формуле из кодов статей</span>
                        </>
                    }
                    renderRow={(row, searching) => (
                        <CategoryRow
                            key={row.item.id}
                            row={row}
                            searching={searching}
                            canWrite={canWrite}
                            onExplain={() => void audit.run(row.item)}
                            onToggle={() => tree.toggle(row.item.id)}
                            onMove={(direction) => tree.move(row.item, direction)}
                            onDelete={() => tree.askDelete(row.item)}
                        />
                    )}
                />
            )}
        </>
    );
}
