import type { RefObject } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { checkFormula } from './assistant';
import { control, Field } from './CategoryFields';
import type { CategoryState } from './categoryForm';
import { useFormRequest } from './useFormRequest';

export interface FormulaSectionProps {
    /** Пусто — новая статья. */
    id: string;
    state: CategoryState;
    error: string | undefined;
    csrfToken: string;
    inputRef: RefObject<HTMLTextAreaElement>;
    onChange: (formula: string) => void;
}

/** Формула и её проверка по дереву статей; проверка ничего не сохраняет. */
export function FormulaSection({ id, state, error, csrfToken, inputRef, onChange }: FormulaSectionProps): JSX.Element {
    const leaf = state.type === 'LEAF_INPUT';
    const check = useFormRequest<string>(JSON.stringify(state));

    return (
        <div className="card-body border-top">
            <Field
                name="formula"
                label="Формула для показателей и особых итогов"
                error={error}
                hint={leaf ? 'Формула недоступна для строк типа «Лист» — значения берутся напрямую из фактов.' : 'Вставляйте коды статей ОПиУ. Пример: CM1 / REV_TOTAL_SPP * 100.'}
            >
                <textarea {...control('formula', error)} ref={inputRef} rows={3} className={cn('form-control font-monospace', error !== undefined && 'is-invalid')} disabled={leaf} value={state.formula} onChange={(e) => onChange(e.target.value)} />
            </Field>
            <button type="button" className="btn btn-sm mt-2" disabled={leaf || check.busy} onClick={() => void check.start((signal) => checkFormula(id, state, csrfToken, signal), 'Не удалось проверить формулу. Повторите проверку.')}>Проверить формулу</button>
            <div role="status" className="mt-1 text-break" data-formula-check>
                {check.busy ? 'Проверяем дерево с этой формулой…' : check.error ?? (check.data === null ? '' : check.data || 'Ошибок синтаксиса и ссылок в дереве не найдено. Изменения не сохранены.')}
            </div>
        </div>
    );
}
