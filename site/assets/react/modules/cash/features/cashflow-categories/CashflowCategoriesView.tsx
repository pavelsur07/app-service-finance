import { CategoryTreeCard, CategoryTreeStatus } from '@/react/shared/category-tree/CategoryTreeCard';
import type { CategoryTree } from '@/react/shared/category-tree/useCategoryTree';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { ROUTES } from './cashflowCategories.api';
import type { Category } from './cashflowCategories.types';
import { CategoryRow } from './CategoryRow';
import { totalText } from './labels';

export interface CashflowCategoriesViewProps {
    canWrite: boolean;
    tree: CategoryTree<Category>;
}

/** Экран «Категории ДДС», только пропсы. */
export function CashflowCategoriesView({ canWrite, tree }: CashflowCategoriesViewProps): JSX.Element {
    const { items } = tree;
    const addButton = <a className="btn btn-primary" href={ROUTES.new}><i className="ti ti-plus me-1" aria-hidden="true" />Добавить статью</a>;

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Справочники</li>
                            <li className="breadcrumb-item active" aria-current="page">Категории ДДС</li>
                        </ol>
                    </nav>
                    <h1>Категории ДДС</h1>
                    <p className="vf-ops-head__lead">Статьи отчёта о движении денег: по ним распределяются поступления и выплаты.</p>
                </div>
                <div className="btn-list vf-cat-actions">
                    {canWrite && addButton}
                    <DropdownMenu label="Импорт и выгрузка" buttonClassName="btn dropdown-toggle">
                        {(close) => (
                            <>
                                {canWrite && (
                                    <a className="dropdown-item" role="menuitem" href={ROUTES.import}><i className="ti ti-file-import me-2" aria-hidden="true" />Импорт статей…</a>
                                )}
                                <a className="dropdown-item" role="menuitem" href={ROUTES.export} download onClick={close}><i className="ti ti-download me-2" aria-hidden="true" />Выгрузить в файл</a>
                                <a className="dropdown-item" role="menuitem" href={ROUTES.groupChart}><i className="ti ti-sitemap me-2" aria-hidden="true" />Эталон группы</a>
                            </>
                        )}
                    </DropdownMenu>
                </div>
            </div>

            <CategoryTreeStatus tree={tree} />

            {tree.loaded && items.length === 0 && (
                <div className="card vf-cat-empty">
                    <h2>Статей пока нет</h2>
                    <p>Добавьте статью вручную или загрузите дерево из файла другой компании.</p>
                    {canWrite && (
                        <div className="btn-list justify-content-center">
                            {addButton}
                            <a className="btn" href={ROUTES.import}>Импорт статей…</a>
                        </div>
                    )}
                </div>
            )}

            {items.length > 0 && (
                <CategoryTreeCard
                    tree={tree}
                    label="Категории ДДС"
                    columns={['Статья', 'Направление', 'Код', 'Статья ОПиУ', 'Используется']}
                    total={totalText(items)}
                    legend={
                        <>
                            <span><b>Системная</b> — создаётся автоматически, удалить и переместить нельзя</span>
                            <span><b>Статья ОПиУ</b> — подставляется в документ из операции; «—» — документ создавать нельзя</span>
                            <span><b>Связи</b> — платежи календаря и правила автокатегоризации</span>
                        </>
                    }
                    renderRow={(row, searching) => (
                        <CategoryRow
                            key={row.item.id}
                            row={row}
                            searching={searching}
                            canWrite={canWrite}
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
