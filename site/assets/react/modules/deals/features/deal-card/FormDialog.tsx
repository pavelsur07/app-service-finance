import { useEffect, useId, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { ApiError } from '@/api/client';
import { Modal } from '@/react/shared/ui/Modal';

export type FieldErrors = Readonly<Record<string, string>>;

export interface FormDialogProps {
    title: string;
    submitLabel: string;
    busyLabel: string;
    submitClass?: string;
    /** Запрос; успех закрывает окно, ошибка остаётся в нём вместе с введённым. */
    onSubmit: () => Promise<void>;
    onClose: () => void;
    /** Поля, ошибка которых показана рядом с ними; без полей окно — вопрос. */
    fields?: readonly string[];
    children: (errors: FieldErrors) => ReactNode;
}

interface Failure {
    text: string | null;
    fields: FieldErrors;
}

const NONE: Failure = { text: null, fields: {} };

function toFailure(error: unknown, known: readonly string[]): Failure {
    if (!(error instanceof ApiError) || error.status === 0) {
        return { text: 'Не удалось выполнить запрос. Попробуйте ещё раз.', fields: {} };
    }
    const fields = error.fields ?? {};
    const names = Object.keys(fields);
    // Ошибка поля, которого нет в форме (ключ повтора), иначе осталась бы невидимой.
    const hidden = names.filter((name) => !known.includes(name)).map((name) => fields[name]);

    return { text: names.length === 0 ? error.message : hidden.join(' ') || null, fields };
}

/** Окно с формой или вопросом: одна отправка за раз, ошибки сервера — у полей. */
export function FormDialog({ title, submitLabel, busyLabel, submitClass = 'btn-primary', onSubmit, onClose, fields = [], children }: FormDialogProps): JSX.Element {
    const formId = useId();
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<Failure>(NONE);
    const formRef = useRef<HTMLFormElement>(null);
    const submitRef = useRef<HTMLButtonElement>(null);

    // Кнопка на время запроса отключена и теряет фокус: после отказа он идёт к первой ошибке или обратно на кнопку.
    useEffect(() => {
        if (failure !== NONE) {
            (formRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]') ?? submitRef.current)?.focus();
        }
    }, [failure]);

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (busy) {
            return;
        }
        setBusy(true);
        setFailure(NONE);
        onSubmit().then(onClose, (error: unknown) => {
            setBusy(false);
            setFailure(toFailure(error, fields));
        });
    };

    return (
        <Modal
            title={title}
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Закрыть</button>
                    <button ref={submitRef} type="submit" form={formId} className={`btn ${submitClass}`} disabled={busy} data-autofocus={fields.length === 0 ? true : undefined}>{busy ? busyLabel : submitLabel}</button>
                </>
            }
        >
            <form ref={formRef} id={formId} onSubmit={submit} noValidate>
                {children(failure.fields)}
                {failure.text !== null && <div className="alert alert-danger mt-3 mb-0" role="alert">{failure.text}</div>}
            </form>
        </Modal>
    );
}
