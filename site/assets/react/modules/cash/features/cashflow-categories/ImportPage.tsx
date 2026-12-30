import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError } from '@/api/client';
import { leaveNotice } from '@/react/shared/lib/nextNotice';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { applyImport, previewImport, ROUTES } from './cashflowCategories.api';
import type { CashflowCategoriesPageProps, ImportPreview } from './cashflowCategories.types';
import { CategoryShell } from './CategoryShell';

/** «Загрузка статей ДДС из JSON»: файл → предпросмотр → применение. */
export function ImportPage({ canWrite, csrfToken }: CashflowCategoriesPageProps): JSX.Element {
    const [file, setFile] = useState<File | null>(null);
    const [preview, setPreview] = useState<ImportPreview | null>(null);
    const [busy, setBusy] = useState<'preview' | 'apply' | null>(null);
    const [notice, setNotice] = useState<Notice | null>(null);
    const id = useId();
    useReloadOnReturn(busy === 'apply');

    const run = <T,>(kind: 'preview' | 'apply', request: Promise<T>, done: (result: T) => void): void => {
        setBusy(kind);
        setNotice(null);
        request.then(done, (error: unknown) => {
            setNotice({ variant: 'danger', text: errorText(error, 'Не удалось загрузить файл. Попробуйте ещё раз.') });
            setBusy(null);
            // Отказ по содержанию: дерево изменилось, прежний план повторять незачем.
            if (error instanceof ApiError && error.status === 422) {
                setPreview(null);
            }
        });
    };
    const show = (event: FormEvent): void => {
        event.preventDefault();
        if (busy === null && file !== null) {
            setPreview(null);
            run('preview', previewImport(file, csrfToken), (result) => {
                setPreview(result);
                setBusy(null);
            });
        }
    };
    const apply = (plan: ImportPreview): void => {
        if (busy === null) {
            // Кнопка остаётся выключенной до ухода со страницы.
            run('apply', applyImport(plan, csrfToken), ({ created, updated }) => {
                leaveNotice(created + updated === 0 ? 'Изменений нет: дерево статей уже соответствует файлу.' : `Дерево статей загружено: добавлено ${created}, изменено ${updated}.`);
                window.location.assign(ROUTES.index);
            });
        }
    };

    return (
        <CategoryShell title="Загрузка статей ДДС из JSON" notice={notice} onNoticeClose={() => setNotice(null)}>
            <form className="card mb-3" onSubmit={show}>
                <fieldset className="card-body" disabled={!canWrite || busy !== null}>
                    {!canWrite && <div className="alert alert-info">Загружать статьи могут сотрудники с правом изменять финансы.</div>}
                    <p className="text-secondary">
                        Выгрузите дерево («Импорт и выгрузка → Выгрузить в файл»), измените файл и загрузите его сюда. Статья с <code>id</code> из этой компании
                        обновляется; без <code>id</code> или с новым <code>id</code> — создаётся. Родителя задаёт вложенность <code>children</code>.
                        Статьи, которых нет в файле, не меняются и не удаляются. До кнопки «Применить» ничего не записывается.
                    </p>
                    <label className="form-label required" htmlFor={id}>Файл выгрузки (JSON, до 1 МБ)</label>
                    <input id={id} type="file" className="form-control" accept="application/json,.json" required onClick={(e) => { /* Иначе исправленный файл с тем же именем браузер не отдаст. */ e.currentTarget.value = ''; setFile(null); setPreview(null); }} onChange={(e) => { setFile(e.target.files?.[0] ?? null); setPreview(null); }} />
                </fieldset>
                <div className="card-footer text-end">
                    <button type="submit" className="btn btn-primary" disabled={!canWrite || busy !== null}>{busy === 'preview' ? 'Проверяю…' : 'Показать предпросмотр'}</button>
                </div>
            </form>
            {preview !== null && (preview.errors.length > 0
                ? (
                    <div className="alert alert-danger" role="alert">
                        <div className="fw-bold mb-1 text-break">Файл {preview.fileName} не загружен — исправьте и загрузите заново:</div>
                        <ul className="mb-0">{preview.errors.map((text) => <li key={text}>{text}</li>)}</ul>
                    </div>
                )
                : <PreviewCard preview={preview} busy={busy !== null} applying={busy === 'apply'} onApply={() => apply(preview)} />)}
        </CategoryShell>
    );
}

function PreviewCard({ preview, busy, applying, onApply }: { preview: ImportPreview; busy: boolean; applying: boolean; onApply: () => void }): JSX.Element {
    const { created, updated, unchanged } = preview;
    const empty = created.length + updated.length === 0;

    return (
        <section className="card" aria-label="Предпросмотр">
            <div className="card-header"><h2 className="card-title text-break">Предпросмотр — файл {preview.fileName}</h2></div>
            <div className="card-body">
                <dl className="row g-3 mb-3">
                    {([['Будет добавлено', created.length], ['Будет изменено', updated.length], ['Без изменений', unchanged]] as const).map(([label, value]) => (
                        <div className="col-auto" key={label}>
                            <dt className="text-secondary fw-normal">{label}</dt>
                            <dd className="h2 mb-0">{value}</dd>
                        </div>
                    ))}
                </dl>
                {empty && <div className="alert alert-secondary mb-0" role="status">Изменений нет — файл совпадает с деревом статей.</div>}
                {created.length > 0 && (
                    <>
                        <h3>Добавится</h3>
                        <ul>{created.map((item, index) => <li key={index} className="text-break">{item.path}{item.code !== null && <> <code>{item.code}</code></>}</li>)}</ul>
                    </>
                )}
                {updated.length > 0 && (
                    <>
                        <h3>Изменится</h3>
                        <div className="table-responsive">
                            <table className="table table-vcenter mb-0">
                                <thead><tr><th scope="col">Статья</th><th scope="col">Что меняется</th></tr></thead>
                                <tbody>
                                    {updated.map((item, index) => (
                                        <tr key={index}>
                                            <td>{item.path}</td>
                                            <td>{item.changes.map((change) => <div key={change.label}><span className="text-secondary">{change.label}:</span> {change.from} → {change.to}</div>)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </>
                )}
            </div>
            {!empty && (
                <div className="card-footer text-end">
                    <button type="button" className="btn btn-primary" disabled={busy} onClick={onApply}>{applying ? 'Применяю…' : 'Применить'}</button>
                </div>
            )}
        </section>
    );
}
