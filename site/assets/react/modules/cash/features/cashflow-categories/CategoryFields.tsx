import { FieldError } from '@/react/shared/ui/FieldError';
import { useMemo } from 'react';
import type { ReactNode } from 'react';
import { treeFromFlat } from '@/dds_tree_rows.js';
import { CategoryTreePicker } from '@/react/shared/filters/CategoryTreePicker';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { cn } from '@/react/shared/lib/cn';
import type { CategoryCard, FormOptions } from './cashflowCategories.types';
import { FLOW_KIND_OPTIONS } from './categoryForm';
import type { CategoryState, FieldErrors } from './categoryForm';

export interface CategoryFieldsProps {
    /** null — новая статья. */
    card: CategoryCard | null;
    options: FormOptions;
    state: CategoryState;
    errors: FieldErrors;
    disabled: boolean;
    onField: (patch: Partial<CategoryState>) => void;
}

export const fieldId = (name: keyof CategoryState): string => `cashflow-category-${name}`;

/** Поля статьи ДДС; закрытые у системной статьи и статьи базового дерева показаны выключенными. */
export function CategoryFields({ card, options, state, errors, disabled, onField }: CategoryFieldsProps): JSX.Element {
    const system = card?.system ?? false;
    const locked = card?.parentLocked ?? false;
    const inherits = state.parent !== '';
    // Вид нового родителя форма не знает: чужой прежний вид не показываем.
    const inheritsUnknown = inherits && state.parent !== (card?.parentId ?? '');
    const tree = useMemo(() => treeFromFlat(options.parents), [options.parents]);
    const parentName = inherits ? (options.parents.find((item) => item.id === state.parent)?.name ?? card?.parentName ?? 'Корневая статья') : 'Корневая статья';
    const control = (name: keyof CategoryState) => ({
        id: fieldId(name),
        'aria-invalid': errors[name] !== undefined,
        'aria-describedby': errors[name] === undefined ? undefined : `${fieldId(name)}-error`,
    });
    const field = (name: keyof CategoryState, label: string, input: ReactNode, hint?: string, required = false): JSX.Element => (
        <>
            <label className={cn('form-label', required && 'required')} htmlFor={fieldId(name)}>{label}</label>
            {input}
            {errors[name] !== undefined && <FieldError id={`${fieldId(name)}-error`}>{errors[name]}</FieldError>}
            {hint !== undefined && <div className="form-hint">{hint}</div>}
        </>
    );
    const inputClass = (name: keyof CategoryState): string => cn('form-control', errors[name] !== undefined && 'is-invalid');
    const selectClass = (name: keyof CategoryState): string => cn('form-select', errors[name] !== undefined && 'is-invalid');

    return (
        <fieldset disabled={disabled} className="row row-cards">
            <div className="col-lg-8">
                <div className="card">
                    <div className="card-header"><h2 className="card-title">Основные данные</h2></div>
                    <div className="card-body">
                        {system && <div className="alert alert-info">Системную категорию нельзя переименовать, переместить или удалить.</div>}
                        <div className="row g-3">
                            <div className="col-md-8">
                                {field('name', 'Наименование', <input {...control('name')} className={inputClass('name')} maxLength={255} disabled={system} value={state.name} onChange={(e) => onField({ name: e.target.value })} />, undefined, !system)}
                            </div>
                            <div className="col-md-4">
                                {field('code', 'Код', <input {...control('code')} className={inputClass('code')} maxLength={32} disabled={system} value={state.code} onChange={(e) => onField({ code: e.target.value })} />, system ? undefined : 'Латинские буквы, цифры и _, уникальный в компании')}
                            </div>
                            <div className="col-md-6">
                                {field('parent', 'Родитель', locked || disabled
                                    ? <input {...control('parent')} className="form-control" disabled value={parentName} />
                                    : (
                                        <FilterPill label={parentName} active={inherits} dialogLabel="Выбор родителя" buttonProps={control('parent')} wide>
                                            {(close) => (
                                                <CategoryTreePicker
                                                    tree={tree}
                                                    selectedId={state.parent}
                                                    allLabel="Корневая статья"
                                                    onSelect={(picked) => { close(); onField({ parent: picked?.id ?? '' }); }}
                                                />
                                            )}
                                        </FilterPill>
                                    ), locked && !system ? 'Статья базового дерева: перенос недоступен, переименовать можно.' : undefined)}
                            </div>
                            <div className="col-md-6">
                                {field('plCategory', 'Категория ОПиУ по умолчанию', (
                                    <select {...control('plCategory')} className={selectClass('plCategory')} value={state.plCategory} onChange={(e) => onField({ plCategory: e.target.value })}>
                                        <option value="">—</option>
                                        {options.plCategories.map((item) => <option key={item.id} value={item.id}>{`${'—'.repeat(item.level - 1)} ${item.name}`.trim()}</option>)}
                                    </select>
                                ))}
                            </div>
                            <div className="col-12">
                                {field('description', 'Описание', <textarea {...control('description')} className={inputClass('description')} rows={3} value={state.description} onChange={(e) => onField({ description: e.target.value })} />, 'Что входит в статью, что не входит и почему. По описанию ИИ подбирает статью для операций.')}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div className="col-lg-4">
                <div className="card">
                    <div className="card-header"><h2 className="card-title">Параметры</h2></div>
                    <div className="card-body">
                        <div className="mb-3">
                            {field('status', 'Статус', (
                                <select {...control('status')} className={selectClass('status')} value={state.status} onChange={(e) => onField({ status: e.target.value as CategoryState['status'] })}>
                                    <option value="active">Активна</option>
                                    <option value="disabled">Не активна</option>
                                </select>
                            ))}
                        </div>
                        <div className="mb-3">
                            {field('sort', 'Сортировка', <input {...control('sort')} type="number" step={1} className={inputClass('sort')} disabled={system} value={state.sort} onChange={(e) => onField({ sort: e.target.value })} />)}
                        </div>
                        <label className="form-check form-switch mb-3">
                            <input {...control('allowPlDocument')} type="checkbox" className="form-check-input" checked={state.allowPlDocument} onChange={(e) => onField({ allowPlDocument: e.target.checked })} />
                            <span className="form-check-label">Разрешено создавать документы ОПиУ из этой категории</span>
                        </label>
                        {field('flowKind', 'Вид деятельности', (
                            <select {...control('flowKind')} className={selectClass('flowKind')} disabled={locked || inherits} value={inheritsUnknown ? '' : state.flowKind} onChange={(e) => onField({ flowKind: e.target.value as CategoryState['flowKind'] })}>
                                {inheritsUnknown && <option value="">Как у корневой статьи</option>}
                                {state.flowKind === 'TECHNICAL' && <option value="TECHNICAL">Технические операции</option>}
                                {FLOW_KIND_OPTIONS.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
                            </select>
                        ), inherits ? 'Вложенная статья наследует вид деятельности корневой.' : undefined)}
                    </div>
                </div>
            </div>
        </fieldset>
    );
}
