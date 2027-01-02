import { useMemo } from 'react';
import type { RefObject } from 'react';
import type { CategoryOption } from '@/react/shared/reference-picker/References';
import { cn } from '@/react/shared/lib/cn';
import { fromKopecks, money, plainMoney } from './amounts';
import type { FormOptions } from './document.api';
import type { DocumentState, FieldErrors, Flow, RowState, Totals } from './documentForm';
import type { CenterOption } from './fields';
import { OperationRow } from './OperationRow';

export interface OperationsSectionProps {
    options: FormOptions;
    centers: readonly CenterOption[];
    state: DocumentState;
    totals: Totals;
    errors: FieldErrors;
    currency: string;
    /** Остаток основания, копейки; null — основания нет. */
    rest: number | null;
    focusKey: number | null;
    addRef: RefObject<HTMLButtonElement>;
    onAdd: () => void;
    onDuplicate: (key: number) => void;
    onRemove: (key: number) => void;
    onPatch: (key: number, patch: Partial<RowState>) => void;
}

const PICKER_FLOWS: Readonly<Record<Flow, CategoryOption['flow']>> = { INCOME: 'in', EXPENSE: 'out', NONE: 'both' };

/** «Операции документа» с итогами. */
export function OperationsSection({ options, centers, state, totals, errors, currency, rest, focusKey, addRef, onAdd, onDuplicate, onRemove, onPatch }: OperationsSectionProps): JSX.Element {
    const categories = useMemo((): CategoryOption[] => options.categories.map((category) => ({ id: category.id, name: category.name, parent_id: category.parentId, selectable:category.selectable, flow: PICKER_FLOWS[category.flow] })), [options.categories]);

    return (
        <section className="card vf-card vf-docform-section vf-docform-ops" aria-labelledby="doc-section-ops">
            <div className="card-header">
                <h2 className="card-title" id="doc-section-ops">Операции документа <span className="cnt">{state.rows.length}</span></h2>
                <div className="card-actions">
                    <button type="button" className="btn btn-sm" ref={addRef} onClick={onAdd}><i className="ti ti-plus me-1" aria-hidden="true" />Добавить операцию</button>
                </div>
            </div>
            <div className="vf-docform-ops__head" aria-hidden="true">
                <span>Тип</span><span>Категория ОПиУ</span><span>Проект</span><span>ЦФО</span>
                <span className="text-end">Сумма{currency === 'RUB' && ', ₽'}<span className="vf-docform-req">*</span></span><span />
            </div>
            <div className="vf-docform-ops__list">
                {state.rows.map((row, index) => (
                    <OperationRow
                        key={row.key}
                        row={row}
                        index={index}
                        state={state}
                        nature={totals.rows.get(row.key)?.nature ?? null}
                        refund={totals.rows.get(row.key)?.refund ?? false}
                        categories={categories}
                        projects={options.projects}
                        centers={centers}
                        errors={errors}
                        focused={row.key === focusKey}
                        onPatch={(patch) => onPatch(row.key, patch)}
                        onDuplicate={() => onDuplicate(row.key)}
                        onRemove={() => onRemove(row.key)}
                    />
                ))}
            </div>
            {state.rows.length === 0 && <div className="vf-docform-ops__empty">Операций нет. Добавьте хотя бы одну: без операций документ не попадёт в ОПиУ.</div>}
            <div className="vf-bar vf-docform-ops__totals" aria-live="polite">
                <span>Доходы <strong>{money(totals.income, currency)}</strong></span>
                <span>Расходы <strong>{money(totals.expense, currency)}</strong></span>
                <span className="vf-docform-ops__result">Итого <strong>{money(totals.result, currency)}</strong></span>
                {totals.uncategorized > 0 && <span>{totals.uncategorized} без статьи — не входят в итог</span>}
                {rest !== null && <span className="ms-auto">Остаток по основанию <strong className={cn(rest < 0 && 'text-danger')}>{plainMoney(fromKopecks(rest), currency)}</strong></span>}
            </div>
        </section>
    );
}
