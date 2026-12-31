import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { DeleteCategoryDialog } from '@/react/shared/category-tree/DeleteCategoryDialog';
import { creationKey } from '@/react/shared/lib/creationKey';
import { leaveNotice } from '@/react/shared/lib/nextNotice';
import { useLeaveGuard } from '@/react/shared/lib/useLeaveGuard';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { createCategory, deleteCategory, ROUTES, updateCategory } from './cashflowCategories.api';
import type { CashflowCategoriesPageProps, CategoryCard, FormOptions } from './cashflowCategories.types';
import { CategoryFields } from './CategoryFields';
import { cardState, isDirty, newState, NO_FAILURE, saveFailure, toRequest, validate } from './categoryForm';
import type { CategoryState, SaveFailure } from './categoryForm';
import { CategoryShell } from './CategoryShell';

export interface CategoryEditorProps extends Pick<CashflowCategoriesPageProps, 'canWrite' | 'csrfToken'> {
    /** null — новая статья. */
    card: CategoryCard | null;
    options: FormOptions;
}

/** Создание и правка статьи ДДС. После сохранения — список. */
export function CategoryEditor({ card, options, canWrite, csrfToken }: CategoryEditorProps): JSX.Element {
    const [initial] = useState<CategoryState>(() => (card === null ? newState(options) : cardState(card)));
    const [state, setState] = useState(initial);
    // Один ключ на открытую форму: повтор после обрыва связи не создаёт вторую статью.
    const [key] = useState(creationKey);
    const [failure, setFailure] = useState(NO_FAILURE);
    const [failures, setFailures] = useState(0);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const formRef = useRef<HTMLFormElement>(null);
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
    };
    const leave = (notice: string): void => {
        leaveNotice(notice);
        allowLeave();
        window.location.assign(ROUTES.index);
    };
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (saving || !canWrite) {
            return;
        }
        const fields = validate(state, card?.system ?? false);
        if (Object.keys(fields).length > 0) {
            fail({ message: null, fields });

            return;
        }
        setSaving(true);
        setFailure(NO_FAILURE);
        const body = toRequest(state, card, key);
        (card === null ? createCategory(body, csrfToken) : updateCategory(card.id, body, csrfToken)).then(
            // Кнопка остаётся выключенной до ухода со страницы.
            () => leave(card === null ? 'Статья добавлена.' : 'Статья сохранена.'),
            (error: unknown) => {
                fail(saveFailure(error));
                setSaving(false);
            },
        );
    };

    return (
        <CategoryShell
            title={card === null ? 'Новая статья ДДС' : card.name}
            actions={canWrite && (
                <>
                    {card !== null && !card.system && <button type="button" className="btn btn-ghost-danger" disabled={saving} onClick={() => setDeleting(true)}>Удалить</button>}
                    <a href={ROUTES.index} className="btn">Отмена</a>
                    <button type="submit" form="cashflow-category-form" className="btn btn-primary" disabled={saving}>{saving ? 'Сохраняю…' : 'Сохранить'}</button>
                </>
            )}
        >
            <form id="cashflow-category-form" ref={formRef} noValidate onSubmit={submit}>
                {!canWrite && <div className="alert alert-info">Изменять статьи могут сотрудники с правом изменять финансы.</div>}
                {failure.message !== null && <div className="alert alert-danger" role="alert" tabIndex={-1}>{failure.message}</div>}
                <CategoryFields
                    card={card}
                    options={options}
                    state={state}
                    errors={failure.fields}
                    disabled={!canWrite || saving}
                    onField={(patch) => {
                        setState((current) => ({ ...current, ...patch }));
                        setFailure((current) => ({ message: null, fields: Object.fromEntries(Object.entries(current.fields).filter(([name]) => !(name in patch))) }));
                    }}
                />
            </form>
            {deleting && card !== null && (
                <DeleteCategoryDialog
                    blocked={card.blockedReason === null ? null : `«${card.name}». ${card.blockedReason}`}
                    exitLinks={card.transactions > 0 ? [{ href: ROUTES.transactions(card.id), label: 'Операции со статьёй' }] : []}
                    onDelete={() => deleteCategory(card.id, csrfToken).then(() => leave('Статья удалена.'))}
                    onClose={() => setDeleting(false)}
                >
                    <p className="mb-0">«{card.name}» будет удалена без возможности восстановления.</p>
                </DeleteCategoryDialog>
            )}
        </CategoryShell>
    );
}
