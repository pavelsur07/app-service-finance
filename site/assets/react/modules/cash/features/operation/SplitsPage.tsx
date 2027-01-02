import { FieldError } from '@/react/shared/ui/FieldError';
import { useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError } from '@/api/client';
import { CategoryReference } from '@/react/shared/reference-picker/References';
import { cn } from '@/react/shared/lib/cn';
import { leaveNotice } from '@/react/shared/lib/nextNotice';
import { useResource } from '@/react/shared/lib/useResource';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { errorText } from '@/react/shared/ui/Notice';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import { ROUTES } from '../transactions-list/transactions.api';
import { Badges } from './CardParts';
import { money } from './money';
import { API_URLS, operationApi } from './operation.api';
import type { Card, FormOptions } from './operation.api';
import { formatAmount } from './operationForm';
import { commonErrors, fillLast, fromKopecks, isChanged, kopecks, rowError, toRows, totalOf } from './splits';
import type { SplitState } from './splits';
import type { OperationPageProps } from './types';
import { useLeaveGuard } from '@/react/shared/lib/useLeaveGuard';

const LIST = { href: ROUTES.index, label: 'К списку операций' };
const skeleton = <BlockSkeleton label="Загружаю разбивку" lines={6} />;

/** Разбивка операции по статьям ДДС. */
export function SplitsPage({ id, csrfToken, canWrite }: OperationPageProps): JSX.Element {
    const card = useResource<Card>(API_URLS.card(id));
    const options = useResource<FormOptions>(API_URLS.form);

    return (
        <LoadState resource={card} resetHref={ROUTES.splits(id)} notFound={LIST} skeleton={skeleton}>
            {(operation) => (
                <LoadState resource={options} resetHref={ROUTES.splits(id)} notFound={LIST} skeleton={skeleton}>
                    {(data) => <SplitsForm card={operation} categories={data.categories} csrfToken={csrfToken} editable={canWrite && operation.actions.edit} />}
                </LoadState>
            )}
        </LoadState>
    );
}

interface SplitsFormProps {
    card: Card;
    categories: FormOptions['categories'];
    csrfToken: string;
    editable: boolean;
}

function initialRows(card: Card): SplitState[] {
    const rows = card.splits.map((split, key) => ({ key, categoryId: split.category_id, amount: formatAmount(split.amount) }));

    return rows.length > 0 ? rows : [{ key: 0, categoryId: '', amount: '' }];
}

function SplitsForm({ card, categories, csrfToken, editable }: SplitsFormProps): JSX.Element {
    const api = useMemo(() => operationApi(csrfToken), [csrfToken]);
    const [initial] = useState(() => initialRows(card));
    const [rows, setRows] = useState(initial);
    const [saving, setSaving] = useState(false);
    const [failure, setFailure] = useState<{ messages: string[]; fields: Readonly<Record<string, string>> }>({ messages: [], fields: {} });
    const allowLeave = useLeaveGuard(isChanged(rows, initial));
    const formRef = useRef<HTMLFormElement>(null);
    useEffect(() => {
        formRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
    }, [failure]);
    const target = kopecks(card.amount);
    const total = totalOf(rows);
    const filled = fillLast(rows, target);

    // Номера строк в ошибках сервера — по отправленному набору: после правки состава они чужие.
    const replaceRows = (next: SplitState[]): void => {
        setRows(next);
        setFailure({ messages: [], fields: {} });
    };
    const change = (key: number, patch: Partial<SplitState>): void => setRows((current) => current.map((row) => (row.key === key ? { ...row, ...patch } : row)));
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (saving) {
            return;
        }
        setSaving(true);
        setFailure({ messages: [], fields: {} });
        api.saveSplits(card.id, toRows(rows)).then(() => {
            leaveNotice('Разбивка сохранена.');
            allowLeave();
            window.location.assign(ROUTES.show(card.id));
        }, (error: unknown) => {
            const fields = error instanceof ApiError ? (error.fields ?? {}) : {};
            setFailure({ messages: Object.keys(fields).length > 0 ? commonErrors(fields) : [errorText(error)], fields });
            setSaving(false);
        });
    };

    return (
        <div className="dds-op">
            <div className="dds-op__head">
                <div className="dds-op__heading">
                    <h1 className="dds-op__title">Разбивка операции от {formatDateRu(card.occurred_at)}</h1>
                    <Badges card={card} />
                </div>
            </div>
            {card.description !== null && <p className="text-break">{card.description}</p>}
            {failure.messages.length > 0 && <div className="alert alert-danger d-block" role="alert">{failure.messages.map((text) => <div key={text}>{text}</div>)}</div>}

            <div className="vf-cx-grid">
            <form ref={formRef} className="card" noValidate onSubmit={submit}>
                <div className="vf-cx-h"><h2>На какие статьи разбить {money(card.amount, card.currency)}</h2></div>
                <fieldset className="dds-splits__rows" disabled={!editable || saving}>
                    <table className="table card-table align-middle dds-splits">
                        <thead>
                            <tr>
                                <th>Статья ДДС</th>
                                <th className="text-end u-w-200">Сумма</th>
                                <th><span className="visually-hidden">Действия</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row, index) => {
                                const categoryError = rowError(failure.fields, index, 'cashflowCategoryId');
                                const amountError = rowError(failure.fields, index, 'amount');

                                return (
                                    <tr key={row.key}>
                                        <td>
                                            <CategoryReference
                                                cell
                                                categories={categories}
                                                value={row.categoryId}
                                                placeholder="Выберите статью"
                                                direction={card.direction === 'INFLOW' ? 'in' : 'out'}
                                                onChange={(categoryId) => change(row.key, { categoryId })}
                                                buttonProps={{
                                                    'aria-label': `Статья, строка ${index + 1}: ${categories.find((category) => category.id === row.categoryId)?.name ?? 'не выбрана'}`,
                                                    'aria-invalid': categoryError === undefined ? undefined : true,
                                                    'aria-describedby': categoryError === undefined ? undefined : `dds-split-${row.key}-category-error`,
                                                }}
                                            />
                                            {categoryError !== undefined && <FieldError id={`dds-split-${row.key}-category-error`}>{categoryError}</FieldError>}
                                        </td>
                                        <td>
                                            <input
                                                type="text"
                                                inputMode="decimal"
                                                autoComplete="off"
                                                className={cn('form-control text-end', amountError !== undefined && 'is-invalid')}
                                                aria-label={`Сумма, строка ${index + 1}`}
                                                aria-invalid={amountError === undefined ? undefined : true}
                                                aria-describedby={amountError === undefined ? undefined : `dds-split-${row.key}-amount-error`}
                                                value={row.amount}
                                                onChange={(e) => change(row.key, { amount: e.target.value })}
                                                onBlur={() => change(row.key, { amount: formatAmount(row.amount) })}
                                            />
                                            {amountError !== undefined && <FieldError id={`dds-split-${row.key}-amount-error`}>{amountError}</FieldError>}
                                        </td>
                                        <td className="text-end">
                                            <button type="button" className="btn btn-link text-danger p-0" disabled={rows.length === 1} aria-label={`Удалить строку ${index + 1}`} onClick={() => replaceRows(rows.filter((other) => other.key !== row.key))}>Удалить</button>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                        <tfoot>
                            <tr>
                                <td>
                                    <button type="button" className="btn btn-link p-0 me-3" onClick={() => replaceRows([...rows, { key: Math.max(...rows.map((row) => row.key)) + 1, categoryId: '', amount: '' }])}>Добавить строку</button>
                                    <button type="button" className="btn btn-link p-0" disabled={filled === null} onClick={() => filled !== null && setRows(filled)}>Остаток — в последнюю строку</button>
                                </td>
                                <td className="text-end">
                                    <div>Итого: <strong>{money(fromKopecks(total), card.currency)}</strong></div>
                                    <div className={total === target ? 'text-muted small' : 'text-danger small'} role="status">Не распределено: {money(fromKopecks(target - total), card.currency)}</div>
                                </td>
                                <td />
                            </tr>
                        </tfoot>
                    </table>
                </fieldset>
                <div className="d-flex justify-content-end gap-2 p-3">
                    <a href={ROUTES.show(card.id)} className="btn dds-op__btn">К операции</a>
                    {editable && <button type="submit" className="btn btn-primary dds-op__save" disabled={saving}>{saving ? 'Сохраняю…' : 'Сохранить разбивку'}</button>}
                </div>
            </form>
            <aside className="card">
                <div className="vf-cx-h"><h2>Операция</h2></div>
                <dl className="vf-cx-dl">
                    <div><dt>Дата</dt><dd>{formatDateRu(card.occurred_at)}</dd></div>
                    <div><dt>Контрагент</dt><dd>{card.counterparty?.name ?? '—'}</dd></div>
                    <div><dt>Счёт</dt><dd>{card.account.name}</dd></div>
                </dl>
            </aside>
            </div>
        </div>
    );
}
