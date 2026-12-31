import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { DeleteCategoryDialog } from '@/react/shared/category-tree/DeleteCategoryDialog';
import { creationKey } from '@/react/shared/lib/creationKey';
import { leaveNotice } from '@/react/shared/lib/nextNotice';
import { useLeaveGuard } from '@/react/shared/lib/useLeaveGuard';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { AdviceSection } from './AdviceSection';
import { compareImpact } from './assistant';
import type { Impact, Period } from './assistant';
import { CategoryFields } from './CategoryFields';
import { cardState, CHOICES, isDirty, newState, NO_FAILURE, saveFailure, toRequest, validate } from './categoryForm';
import type { CategoryState, SaveFailure } from './categoryForm';
import { CategoryShell } from './CategoryShell';
import { DeleteCategoryText } from './DeleteCategoryText';
import { FormulaSection } from './FormulaSection';
import { ImpactSection } from './ImpactSection';
import { createCategory, deleteCategory, ROUTES, updateCategory } from './plCategories.api';
import type { CategoryCard, FormOptions, PlCategoriesPageProps } from './plCategories.types';
import { useFormRequest } from './useFormRequest';
import { VariablesCard } from './VariablesCard';

export interface CategoryEditorProps extends Pick<PlCategoriesPageProps, 'canWrite' | 'csrfToken'> {
    /** null — новая статья. */
    card: CategoryCard | null;
    options: FormOptions;
}

const TYPE_BADGES = { LEAF_INPUT: 'bg-secondary-lt', SUBTOTAL: 'bg-blue-lt', KPI: 'bg-purple-lt' } as const;

function thisMonth(): Period {
    const now = new Date();
    const month = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;

    return { from: month, to: month };
}

/** Создание и правка статьи ОПиУ. После сохранения — список. */
export function CategoryEditor({ card, options, canWrite, csrfToken }: CategoryEditorProps): JSX.Element {
    const id = card?.id ?? '';
    const [initial] = useState<CategoryState>(() => (card === null ? newState(options) : cardState(card)));
    const [state, setState] = useState(initial);
    // Один ключ на открытую форму: повтор после обрыва связи не создаёт вторую статью.
    const [key] = useState(creationKey);
    const [period, setPeriod] = useState(thisMonth);
    const [failure, setFailure] = useState(NO_FAILURE);
    const [failures, setFailures] = useState(0);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const impactBody = { id, fields: state, ...period };
    const impact = useFormRequest<Impact>(JSON.stringify(impactBody));
    /** Отпечаток расчёта, который обновился перед самым сохранением. */
    const [changedRevision, setChangedRevision] = useState<string | null>(null);
    const formRef = useRef<HTMLFormElement>(null);
    const formulaRef = useRef<HTMLTextAreaElement>(null);
    const allowLeave = useLeaveGuard(isDirty(state, initial));
    useReloadOnReturn(saving);

    // После отказа — на первое поле с ошибкой, без ошибок у полей — на сводку.
    useEffect(() => {
        if (failures > 0) {
            const target = formRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]') ?? formRef.current?.querySelector<HTMLElement>('[role="alert"]');
            target?.focus();
            target?.scrollIntoView({ block: 'center' });
        }
    }, [failures]);

    const fail = (next: SaveFailure): void => {
        setFailure(next);
        setFailures((count) => count + 1);
        setSaving(false);
    };
    const leave = (notice: string): void => {
        leaveNotice(notice);
        allowLeave();
        window.location.assign(ROUTES.index);
    };
    const patch = (fields: Partial<CategoryState>): void => {
        setState((current) => ({ ...current, ...fields }));
        setFailure((current) => ({ message: null, fields: Object.fromEntries(Object.entries(current.fields).filter(([name]) => !(name in fields))) }));
    };
    const compare = (): Promise<Impact | null> => {
        setChangedRevision(null);

        return impact.start((signal) => compareImpact(impactBody, csrfToken, signal), 'Повторите проверку.');
    };
    const insert = (code: string): void => {
        const input = formulaRef.current;
        const start = input?.selectionStart ?? state.formula.length;
        const end = input?.selectionEnd ?? state.formula.length;
        patch({ formula: state.formula.slice(0, start) + code + state.formula.slice(end) });
        // Курсор — после вставки, когда поле получит новое значение.
        window.requestAnimationFrame(() => {
            input?.focus();
            input?.setSelectionRange(start + code.length, start + code.length);
        });
    };
    const submit = async (event: FormEvent): Promise<void> => {
        event.preventDefault();
        if (saving || impact.busy || !canWrite) {
            return;
        }
        const fields = validate(state);
        if (Object.keys(fields).length > 0) {
            fail({ message: null, fields });

            return;
        }
        setSaving(true);
        setFailure(NO_FAILURE);
        // Показанное влияние сверяется заново: сохраняется то, что пользователь видел.
        const shown = impact.data?.revision;
        if (shown !== undefined) {
            const fresh = await compare();
            if (fresh?.revision !== shown) {
                setChangedRevision(fresh?.revision ?? null);
                fail({ message: 'Статья не сохранена: проверьте расчёт влияния на ОПиУ.', fields: {} });

                return;
            }
        }
        const body = toRequest(state, card === null ? key : null);
        try {
            await (card === null ? createCategory(body, csrfToken) : updateCategory(card.id, body, csrfToken));
            // Кнопка остаётся выключенной до ухода со страницы.
            leave(card === null ? 'Статья добавлена.' : 'Статья сохранена.');
        } catch (error) {
            fail(saveFailure(error));
        }
    };
    const disabled = !canWrite || saving;

    return (
        <CategoryShell
            title={card === null ? 'Новая статья ОПиУ' : card.name}
            actions={canWrite && (
                <>
                    {card !== null && <button type="button" className="btn btn-ghost-danger" disabled={saving} onClick={() => setDeleting(true)}>Удалить</button>}
                    <a href={ROUTES.index} className="btn">Отмена</a>
                    <button type="submit" form="pl-category-form" className="btn btn-primary" disabled={saving || impact.busy}>{saving ? 'Сохраняю…' : 'Сохранить'}</button>
                </>
            )}
        >
            <form id="pl-category-form" ref={formRef} noValidate onSubmit={(event) => void submit(event)}>
                {!canWrite && <div className="alert alert-info">Изменять статьи могут сотрудники с правом изменять финансы.</div>}
                {failure.message !== null && <div className="alert alert-danger" role="alert" tabIndex={-1}>{failure.message}</div>}
                <fieldset disabled={disabled} className="row row-cards">
                    <div className="col-lg-8">
                        <div className="card">
                            <div className="card-header">
                                <h2 className="card-title">Основные данные</h2>
                                <div className="card-actions"><span className={`badge ${TYPE_BADGES[state.type]}`}>{CHOICES.type.find((item) => item.value === state.type)?.label}</span></div>
                            </div>
                            <div className="card-body">
                                <CategoryFields isNew={card === null} options={options} state={state} errors={failure.fields} onField={patch} />
                            </div>
                            <FormulaSection id={id} state={state} error={failure.fields.formula} csrfToken={csrfToken} inputRef={formulaRef} onChange={(formula) => patch({ formula })} />
                            {canWrite && (
                                <>
                                    <AdviceSection
                                        id={id}
                                        state={state}
                                        options={options}
                                        period={period}
                                        csrfToken={csrfToken}
                                        onApply={(next, report) => {
                                            patch(next);
                                            if (report !== null) {
                                                impact.show(JSON.stringify({ id, fields: next, ...period }), report);
                                            }
                                        }}
                                    />
                                    <ImpactSection
                                        period={period}
                                        busy={impact.busy}
                                        report={impact.data}
                                        error={impact.error}
                                        changed={impact.data !== null && impact.data.revision === changedRevision}
                                        onPeriod={setPeriod}
                                        onCompare={() => void compare()}
                                        onClose={impact.clear}
                                    />
                                </>
                            )}
                        </div>
                    </div>
                    <div className="col-lg-4">
                        <VariablesCard variables={options.variables} disabled={disabled || state.type === 'LEAF_INPUT'} onInsert={insert} />
                    </div>
                </fieldset>
            </form>
            {deleting && card !== null && (
                <DeleteCategoryDialog
                    blocked={card.blockedReason === null ? null : `«${card.name}» используется: ${card.blockedReason}`}
                    exitLinks={card.exitLinks}
                    onDelete={() => deleteCategory(card.id, csrfToken).then(() => leave('Статья удалена.'))}
                    onClose={() => setDeleting(false)}
                >
                    <DeleteCategoryText item={card} />
                </DeleteCategoryDialog>
            )}
        </CategoryShell>
    );
}
