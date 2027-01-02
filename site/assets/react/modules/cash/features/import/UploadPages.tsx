import { ReferenceField } from '@/react/shared/reference-picker';
import { useId, useMemo, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import type { Notice } from '@/react/shared/ui/Notice';
import type { PageProps } from '../operation/types';
import type { Option } from '../operations-pages/types';
import { uploadError } from './import';
import { IMPORT_ROUTES, importApi } from './import.api';
import { ImportShell } from './ImportShell';

/** «Импорт выписки 1С»: счёт определяется по самой выписке. */
export function Bank1CUploadPage({ csrfToken, canWrite }: PageProps): JSX.Element {
    const api = useMemo(() => importApi(csrfToken), [csrfToken]);

    return (
        <UploadForm
            title="Импорт выписки 1С"
            lead="Файл обмена с банком в формате 1С. Счёт определим по выписке, операции запишем после предпросмотра."
            canWrite={canWrite}
            nextHref={IMPORT_ROUTES.bank1cPreview}
            upload={api.uploadStatement}
        />
    );
}

/** «Импорт операций из файла»: касса и файл xlsx, xls или csv. */
export function FileUploadPage({ csrfToken, canWrite, accounts }: PageProps & { accounts: Option[] }): JSX.Element {
    const api = useMemo(() => importApi(csrfToken), [csrfToken]);
    const [accountId, setAccountId] = useState('');
    const id = useId();

    return (
        <UploadForm
            title="Импорт операций из файла"
            lead="Файл Excel или CSV. Колонки выберете на следующем шаге, операции запишем после предпросмотра."
            actions={<><a href={IMPORT_ROUTES.profiles} className="btn">Профили</a><a href={IMPORT_ROUTES.template} className="btn" download>Шаблон</a></>}
            accept=".csv,.xls,.xlsx"
            hint="CSV, XLS или XLSX до 32 МБ"
            canWrite={canWrite}
            nextHref={IMPORT_ROUTES.mapping}
            ready={!!accountId}
            upload={(file) => api.uploadFile(accountId, file)}
        >
            <div className="mb-3">
                <label className="form-label required" htmlFor={id}>Касса или счёт</label>
                <ReferenceField
                    buttonProps={{ id }}
                    items={accounts}
                    dictionary="accounts"
                    placeholder={accounts.length ? 'Выберите кассу или счёт' : 'Нет доступных касс'}
                    value={accountId}
                    onChange={setAccountId}
                />
            </div>
        </UploadForm>
    );
}

interface UploadFormProps {
    title: string;
    lead: string;
    actions?: ReactNode;
    accept?: string;
    hint?: string;
    canWrite: boolean;
    ready?: boolean;
    nextHref: string;
    upload: (file: File) => Promise<void>;
    children?: ReactNode;
}

function UploadForm({ title, lead, actions, accept, hint, canWrite, ready=true, nextHref, upload, children }: UploadFormProps): JSX.Element {
    const [file, setFile] = useState<File | null>(null);
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState<Notice | null>(null);
    const id = useId();
    useReloadOnReturn(busy);

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (!ready || busy || file === null) {
            return;
        }
        setBusy(true);
        setNotice(null);
        upload(file).then(
            // Кнопка остаётся выключенной до ухода со страницы.
            () => window.location.assign(nextHref),
            (error: unknown) => {
                setNotice({ variant: 'danger', text: uploadError(error) });
                setBusy(false);
            },
        );
    };

    return (
        <ImportShell title={title} lead={lead} actions={actions} notice={notice} onNoticeClose={() => setNotice(null)}>
            <form className="card" onSubmit={submit}>
                <fieldset className="card-body" disabled={!canWrite || busy}>
                    {!canWrite && <div className="alert alert-info">Импорт доступен сотрудникам с правом изменять финансы.</div>}
                    {children}
                    <label className="form-label required" htmlFor={id}>Файл</label>
                    <input id={id} type="file" className="form-control" required accept={accept} onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
                    {hint !== undefined && <div className="form-hint">{hint}</div>}
                </fieldset>
                <div className="card-footer text-end">
                    <button type="submit" className="btn btn-primary" disabled={!canWrite || busy || !ready}>{busy ? 'Загружаю…' : 'Далее'}</button>
                </div>
            </form>
        </ImportShell>
    );
}
