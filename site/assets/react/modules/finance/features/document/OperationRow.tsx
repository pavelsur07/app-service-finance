import { ReferenceCell } from '@/react/shared/reference-picker';
import { FieldError } from '@/react/shared/ui/FieldError';
import { useEffect, useRef } from 'react';
import type { ReactNode } from 'react';
import { CategoryReference, DirectoryReference } from '@/react/shared/reference-picker/References';
import type { CategoryOption } from '@/react/shared/reference-picker/References';
import { formatAmount } from './amounts';
import type { FormOptions } from './document.api';
import { COMMENT_LIMIT, isOverridden, ROW_LABELS, rowErrorKey, rowFieldId } from './documentForm';
import type { DocumentState, FieldErrors, Inherited, Nature, RowField, RowState } from './documentForm';
import { errorId, fieldAttrs, inputClass } from './fields';
import type { CenterOption, FieldAttrs } from './fields';

export interface OperationRowProps {
    row: RowState;
    index: number;
    state: DocumentState;
    nature: Nature | null;
    refund: boolean;
    categories: readonly CategoryOption[];
    projects: FormOptions['projects'];
    centers: readonly CenterOption[];
    errors: FieldErrors;
    /** Только что добавлена: показать и поставить фокус на статью. */
    focused: boolean;
    onPatch: (patch: Partial<RowState>) => void;
    onDuplicate: () => void;
    onRemove: () => void;
}

const NATURES = { INCOME: 'Доход', EXPENSE: 'Расход' } as const;
/** Поле → модификатор ячейки в vf-custom-classes.css. */
const CELLS: Readonly<Record<RowField, string>> = { categoryId: 'category', projectDirectionId: 'projectDirection', responsibilityCenterId: 'responsibilityCenterId', amount: 'amount', comment: 'comment' };

/** Группы над статьёй: одноимённые статьи разных групп различаются. */
function categoryPath(categories: readonly CategoryOption[], id: string): string {
    const byId = new Map(categories.map((category) => [category.id, category]));
    const names: string[] = [];
    for (let parent = byId.get(byId.get(id)?.parent_id ?? ''); parent !== undefined; parent = byId.get(parent.parent_id ?? '')) {
        names.unshift(parent.name);
    }

    return names.join(' › ');
}

/** Операция документа: тип, статья, проект, ЦФО, сумма; второй строкой — описание. */
export function OperationRow({ row, index, state, nature, refund, categories, projects, centers, errors, focused, onPatch, onDuplicate, onRemove }: OperationRowProps): JSX.Element {
    const ref = useRef<HTMLDivElement>(null);
    const firstField = rowFieldId(row.key, 'categoryId');
    useEffect(() => {
        if (focused) {
            ref.current?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            document.getElementById(firstField)?.focus({ preventScroll: true });
        }
    }, [focused, firstField]);

    const path = categoryPath(categories, row.categoryId);
    const errorOf = (name: RowField): string | undefined => errors[rowErrorKey(row.key, name)];
    const attrs = (name: RowField): FieldAttrs => fieldAttrs(rowFieldId(row.key, name), errorOf(name));
    const cell = (name: RowField, control: ReactNode, after: ReactNode = null): JSX.Element => (
        <div className={`vf-docform-op__cell vf-docform-op__cell--${CELLS[name]}`}>
            <label className="visually-hidden" htmlFor={rowFieldId(row.key, name)}>{ROW_LABELS[name]}<span className="visually-hidden">, операция {index + 1}</span></label>
            {control}
            {errorOf(name) !== undefined && <FieldError id={errorId(rowFieldId(row.key, name))}>{errorOf(name)}</FieldError>}
            {after}
        </div>
    );
    const mark = (field: Inherited, name: RowField): ReactNode => isOverridden(state, row, field) && (
        <div className="vf-docform-op__mark">
            <span className="vf-docform-op__changed">Изменён</span>
            <button
                type="button"
                className="vf-docform-op__reset"
                aria-label={`${ROW_LABELS[name]}, операция ${index + 1}: как в шапке`}
                onClick={() => {
                    onPatch({ [field]: state[field] });
                    document.getElementById(rowFieldId(row.key, name))?.focus();
                }}
            >
                Как в шапке
            </button>
        </div>
    );

    return (
        <div className="vf-docform-op" role="group" aria-label={`Операция ${index + 1}`} ref={ref}>
            <div className="vf-docform-op__type">
                <span className="vf-docform-flow" data-flow={nature ?? ''}>{nature === null ? '—' : NATURES[nature]}{refund && ', возврат'}</span>
            </div>
            {cell('categoryId', <CategoryReference
                cell
                categories={categories}
                value={row.categoryId}
                placeholder="Выберите категорию"
                direction={null}
                dialogLabel="Выбор категории ОПиУ"
                clearLabel="Без категории"
                onChange={(id) => onPatch({ categoryId: id })}
                buttonProps={attrs('categoryId')}
            />, path !== '' && <div className="dds-field__path dds-field__path--below"><span>{path}</span></div>)}
            {cell('projectDirectionId', <DirectoryReference
                cell
                projects={projects}
                value={row.projectId}
                placeholder="—"
                onChange={(id) => onPatch({ projectId: id })}
                buttonProps={attrs('projectDirectionId')}
            />, mark('projectId', 'projectDirectionId'))}
            {cell('responsibilityCenterId', (
                <ReferenceCell
                    dictionary="centers"
                    items={centers}
                    buttonProps={attrs('responsibilityCenterId')}
                    value={row.centerId}
                    placeholder="Не указан"
                    allLabel="Не указан"
                    onChange={(centerId) => onPatch({ centerId })}
                />
            ), <>{row.centerId === '' && <div className="dds-field__note">Без ЦФО операция не попадёт в разрез по ЦФО</div>}{mark('centerId', 'responsibilityCenterId')}</>)}
            {cell('amount', (
                <input
                    {...attrs('amount')}
                    type="text"
                    className={`${inputClass(errorOf('amount'))} vf-num`}
                    inputMode="decimal"
                    autoComplete="off"
                    placeholder="0,00"
                    value={row.amount}
                    onChange={(e) => onPatch({ amount: e.target.value })}
                    onBlur={() => {
                        // Без изменений не трогаем: правка поля снимает его ошибку.
                        const formatted = formatAmount(row.amount);
                        if (formatted !== row.amount) {
                            onPatch({ amount: formatted });
                        }
                    }}
                />
            ))}
            <div className="vf-docform-op__actions">
                <button type="button" className="btn btn-ghost-secondary btn-icon btn-sm" title="Дублировать операцию" aria-label={`Дублировать операцию ${index + 1}`} onClick={onDuplicate}><i className="ti ti-copy" aria-hidden="true" /></button>
                {/* Единственную операцию не удалить: документ без операций не попадёт в ОПиУ. */}
                <button type="button" className="btn btn-ghost-secondary btn-icon btn-sm" title="Удалить операцию" aria-label={`Удалить операцию ${index + 1}`} disabled={state.rows.length === 1} onClick={onRemove}><i className="ti ti-trash" aria-hidden="true" /></button>
            </div>
            <div className="vf-docform-op__sublabel" aria-hidden="true">Описание</div>
            {cell('comment', <input {...attrs('comment')} type="text" className={inputClass(errorOf('comment'))} maxLength={COMMENT_LIMIT} placeholder="За что платим, например: аренда офиса, октябрь" value={row.comment} onChange={(e) => onPatch({ comment: e.target.value })} />)}
        </div>
    );
}
