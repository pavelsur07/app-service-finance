import { useEffect, useMemo, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { useDelayedBusy } from '@/react/shared/lib/useDelayedBusy';
import { SkeletonBar } from '@/react/shared/ui/Skeleton';
import { API_URLS, autoRulesApi } from '../common/autoRules.api';
import type { RuleForm, RuleFormPreview, RuleFormRequest } from '../common/autoRules.api';
import { LoadState } from '../common/LoadState';
import { errorText } from '@/react/shared/ui/Notice';
import { PageHeader } from '../common/PageHeader';
import { qs, ROUTES } from '../common/routes';
import { useResource } from '@/react/shared/lib/useResource';
import type { FormPageProps } from '../types';
import {
    apiValues, categoryAfterDirection, categoryDirection, errorsByKey, formState, newCondition, normalizeCondition, summaryLines, updateCondition,
} from './conditions';
import type { FormState } from './conditions';
import { conditionControlId } from './ConditionsEditor';
import { RuleFormView } from './RuleFormView';
import type { RuleFormBusy } from './RuleFormView';

/** «Новое автоправило» / «Изменить автоправило»: форма с сервера (`query` — как в адресе страницы). */
export function RuleFormWidget({ csrfToken, canWrite, ruleId, query }: FormPageProps): JSX.Element {
    const resource = useResource<RuleForm>(API_URLS.form(qs({ id: ruleId, candidate: query.candidate, fromTransaction: query.fromTransaction, fromBatch: query.fromBatch, exclusion: query.exclusion })));

    return (
        <>
            <PageHeader title={resource.data?.title ?? (ruleId === undefined ? 'Новое автоправило' : 'Изменить автоправило')} />
            <div className="container-xl mt-3">
                <LoadState resource={resource} resetHref={ruleId === undefined ? ROUTES.newRule() : ROUTES.edit(ruleId)} skeleton={<FormSkeleton />}>
                    {(form) => <RuleFormEditor form={form} csrfToken={csrfToken} canWrite={canWrite && form.can_write} ruleId={ruleId} exclusion={query.exclusion} />}
                </LoadState>
            </div>
        </>
    );
}

/** Скелет формы: поля полосами той же сетки. */
function FormSkeleton(): JSX.Element {
    return (
        <div className="card" role="status" aria-busy="true" data-skeleton>
            <div className="card-body">
                <span className="visually-hidden">Загружаю форму правила…</span>
                {Array.from({ length: 6 }, (_, i) => (
                    <div key={i} className="mb-4" aria-hidden="true">
                        <div className="mb-2"><SkeletonBar width="short" /></div>
                        <SkeletonBar width={i % 2 === 0 ? 'full' : 'medium'} />
                    </div>
                ))}
            </div>
        </div>
    );
}

interface RuleFormEditorProps {
    form: RuleForm;
    csrfToken: string;
    canWrite: boolean;
    ruleId: string | undefined;
    /** `?exclusion` правки — уходит в проверку для сверки с текущей редакцией. */
    exclusion: string | undefined;
}

/**
 * Состояние формы: «Проверить» → предпросмотр и подпись; любое изменение снимает подпись до новой
 * проверки; «Подтвердить…» сохраняет по подписи (повтор той же подписи — успех, дубля нет).
 */
function RuleFormEditor({ form, csrfToken, canWrite, ruleId, exclusion }: RuleFormEditorProps): JSX.Element {
    const api = useMemo(() => autoRulesApi(csrfToken), [csrfToken]);
    const { options } = form;
    const [state, setState] = useState<FormState>(() => {
        const initial = formState(form.values);

        return { ...initial, conditions: initial.conditions.map((c) => normalizeCondition(c, options, initial.comparison_version)) };
    });
    const [counterpartyLabels, setCounterpartyLabels] = useState<ReadonlyMap<string, string>>(() => new Map(form.counterparties.map((o) => [o.value, o.label])));
    const [preview, setPreview] = useState<RuleFormPreview | null>(null);
    const [stale, setStale] = useState(false);
    const [busy, setBusy] = useState<RuleFormBusy | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [categoryNote, setCategoryNote] = useState<string | null>(null);
    const [status, setStatus] = useState('');
    const [focusKey, setFocusKey] = useState<number | null>(null);
    const [errorFocus, setErrorFocus] = useState(0);
    const nextKey = useRef(state.conditions.length);
    const rootRef = useRef<HTMLDivElement>(null);
    const alertRef = useRef<HTMLDivElement>(null);
    const checking = useDelayedBusy(busy === 'preview');
    const version = state.comparison_version;

    // Фокус на поле добавленного условия; после ошибок — на первое поле с ошибкой или общий текст.
    useEffect(() => {
        if (focusKey !== null) {
            document.getElementById(conditionControlId(focusKey, 'field'))?.focus();
        }
    }, [focusKey]);
    useEffect(() => {
        if (errorFocus > 0) {
            const target = rootRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]') ?? alertRef.current;
            target?.focus();
            target?.scrollIntoView({ block: 'center' });
        }
    }, [errorFocus]);

    /** Любая правка после проверки: подпись снята, нужна новая проверка. */
    const edit = (next: (current: FormState) => FormState): void => {
        setState(next);
        if (preview !== null) {
            setPreview(null);
            setStale(true);
        }
    };
    const onField = (change: Partial<Omit<FormState, 'conditions'>>): void => {
        let patch = change;
        if (change.operation_type !== undefined) {
            const reset = categoryAfterDirection(state.cashflow_category_id, options.categories, categoryDirection(change.operation_type));
            setCategoryNote(reset.note);
            patch = { ...change, cashflow_category_id: reset.categoryId };
        } else if (change.cashflow_category_id !== undefined) {
            setCategoryNote(null);
        }
        edit((current) => {
            const next = { ...current, ...patch };

            return patch.comparison_version === undefined ? next : { ...next, conditions: next.conditions.map((c) => normalizeCondition(c, options, next.comparison_version)) };
        });
    };
    const rememberCounterparty = (item: PickerItem | null): void => {
        if (item !== null) {
            setCounterpartyLabels((labels) => new Map(labels).set(item.id, item.label));
        }
    };
    const onConditionChange = (key: number, patch: Parameters<typeof updateCondition>[1]): void => edit((current) => ({
        ...current,
        conditions: current.conditions.map((c) => (c.key === key ? updateCondition(c, patch, options, current.comparison_version) : c)),
    }));

    /** Подпись и draft_id — только для сохранения: черновик нового правила получает тот же UUID, что подписан.
     *  У правила из назначения это ID назначения: второе такое же не создастся. */
    const request = (signed: RuleFormPreview | null): RuleFormRequest => ({
        rule_id: ruleId ?? null, draft_id: signed?.draft_id ?? form.source_batch?.id ?? null, confirmation: signed?.confirmation ?? null, values: apiValues(state),
        // Проверка заново сверяет предложение исключения с текущей редакцией правила.
        exclusion: exclusion ?? null,
    });
    const fail = (e: unknown, keepPreview: boolean): void => {
        if (e instanceof ApiError && e.code === 'validation_failed') {
            setErrors(errorsByKey(e.fields ?? {}, state.conditions));
        } else {
            setErrors({});
        }
        setMessage(errorText(e));
        if (!keepPreview) {
            setPreview(null);
        }
        setErrorFocus((n) => n + 1);
    };
    const onPreview = (): void => {
        if (busy !== null) {
            return;
        }
        setBusy('preview');
        setMessage(null);
        setStale(false);
        api.previewForm(request(null)).then(
            (result) => {
                setErrors({});
                setPreview(result);
                setBusy(null);
            },
            (e: unknown) => {
                fail(e, false);
                setBusy(null);
            },
        );
    };
    const onSave = (): void => {
        if (busy !== null || preview === null) {
            return;
        }
        setBusy('save');
        setMessage(null);
        api.saveForm(request(preview)).then(
            // Кнопки остаются выключенными до ухода со страницы.
            () => window.location.assign(ROUTES.index()),
            (e: unknown) => {
                // Сбой сети — подпись та же, повтор безопасен; отказ сервера — нужна новая проверка.
                fail(e, e instanceof ApiError && e.status === 0);
                setBusy(null);
            },
        );
    };

    return (
        <div ref={rootRef}>
            <RuleFormView
                form={form}
                state={state}
                canWrite={canWrite}
                message={message}
                alertRef={alertRef}
                errors={errors}
                categoryNote={categoryNote}
                preview={preview}
                stale={stale}
                busy={busy}
                checking={checking}
                counterpartyLabels={counterpartyLabels}
                summary={summaryLines(state.conditions, options, version, { counterparties: counterpartyLabels })}
                status={status}
                onField={onField}
                onCounterpartyPicked={(item) => {
                    rememberCounterparty(item);
                    onField({ counterparty_id: item?.id ?? '' });
                }}
                onConditionChange={onConditionChange}
                onConditionCounterparty={(key, item) => {
                    rememberCounterparty(item);
                    onConditionChange(key, { counterparty_id: item?.id ?? '' });
                }}
                onAdd={() => {
                    const key = nextKey.current;
                    nextKey.current += 1;
                    edit((current) => ({ ...current, conditions: [...current.conditions, newCondition(key, options, current.comparison_version)] }));
                    setFocusKey(key);
                    setStatus('Условие добавлено.');
                }}
                onRemove={(key) => {
                    edit((current) => ({ ...current, conditions: current.conditions.filter((c) => c.key !== key) }));
                    setStatus('Условие удалено.');
                }}
                onPreview={onPreview}
                onSave={onSave}
            />
        </div>
    );
}
