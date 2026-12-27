import { useState } from 'react';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import { count, money } from '../../shared/format';
import type { ImportPreview } from './plan.types';

export interface ImportModalProps {
    maxRows: number;
    preview: (file: File) => Promise<ImportPreview>;
    onApply: (preview: ImportPreview) => Promise<void>;
    onClose: () => void;
}

/** «Загрузить план»: файл → что изменится и строки с ошибками → «Применить». До подтверждения ничего не пишется. */
export function ImportModal({ maxRows, preview, onApply, onClose }: ImportModalProps): JSX.Element {
    const [file, setFile] = useState<File | null>(null);
    const [result, setResult] = useState<ImportPreview | null>(null);
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);
    const run = <T,>(request: Promise<T>, done: (value: T) => void): void => {
        setBusy(true);
        setFailure(null);
        request.then(done, (e: unknown) => setFailure(errorText(e))).finally(() => setBusy(false));
    };

    return (
        <Modal
            title={result === null ? 'Загрузить план по дням' : 'Загрузка плана из файла'}
            onClose={onClose}
            busy={busy}
            scrollable
            size={result === null ? undefined : 'xl'}
            footer={(
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    {result === null ? (
                        <button type="button" className="btn btn-primary" disabled={busy || file === null} onClick={() => file !== null && run(preview(file), setResult)}>
                            {busy ? 'Проверяем…' : 'Проверить файл'}
                        </button>
                    ) : (
                        <>
                            <button type="button" className="btn" disabled={busy} onClick={() => { setResult(null); setFile(null); setFailure(null); }}>Другой файл</button>
                            <button type="button" className="btn btn-primary" disabled={busy || result.changes_total === 0} onClick={() => run(onApply(result), onClose)}>
                                {busy ? 'Записываем…' : 'Применить'}
                            </button>
                        </>
                    )}
                </>
            )}
        >
            {failure !== null && <div className="alert alert-danger" role="alert"><div>{failure}</div></div>}
            {result === null ? (
                <>
                    <input type="file" className="form-control" accept=".xlsx" aria-label="Файл xlsx" disabled={busy} onChange={(event) => setFile(event.target.files?.[0] ?? null)} />
                    <p className="text-secondary small mt-2 mb-0">
                        Файл из «Скачать план», до {count(maxRows)} строк и 10 МБ.
                        Пустые «Продажи, шт» день не меняют, 0 удаляет день из плана. Перед записью покажем, что изменится.
                    </p>
                </>
            ) : <PreviewResult result={result} />}
        </Modal>
    );
}

interface PreviewResultProps {
    result: ImportPreview;
}

function PreviewResult({ result }: PreviewResultProps): JSX.Element {
    return (
        <>
            <p className="text-secondary small">{result.file_name} · строк с продажами: {count(result.rows_count)}</p>
            <p role="status">
                <span className="me-3">Новых дней: <strong>{count(result.counts.created)}</strong></span>
                <span className="me-3">Изменённых: <strong>{count(result.counts.changed)}</strong></span>
                <span className="me-3">Удаляемых: <strong>{count(result.counts.deleted)}</strong></span>
                <span className="text-secondary">Без изменений: {count(result.unchanged)}</span>
            </p>
            {result.errors_total > 0 && (
                <>
                    <h4 className="text-danger">Строки с ошибками не применятся: {count(result.errors_total)}</h4>
                    <div className="table-responsive mb-3">
                        <table className="table table-sm">
                            <thead><tr><th className="w-1">Строка</th><th>Ошибка</th></tr></thead>
                            <tbody>
                                {result.errors.map((error, index) => (
                                    <tr key={`${error.row}-${index}`}><td className="text-secondary">{error.row}</td><td>{error.message}</td></tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {result.errors_total > result.errors.length && <p className="text-secondary small">Показаны первые {result.errors.length}.</p>}
                </>
            )}
            {result.changes_total > 0 && (
                <>
                    <div className="table-responsive">
                        <table className="table table-sm">
                            <thead>
                                <tr>
                                    <th className="w-1">Строка</th>
                                    <th>Товар</th>
                                    <th>Дата</th>
                                    <th className="text-end">Было, шт</th>
                                    <th className="text-end">Станет, шт</th>
                                    <th className="text-end">Продажи, ₽</th>
                                    <th className="text-end">Себестоимость, ₽</th>
                                </tr>
                            </thead>
                            <tbody>
                                {result.changes.map((change) => (
                                    <tr key={change.row}>
                                        <td className="text-secondary">{change.row}</td>
                                        <td>{change.name}</td>
                                        <td>{formatDateRu(change.date)}</td>
                                        <td className="text-end text-secondary">{count(change.old_qty)}</td>
                                        <td className="text-end">{change.kind === 'deleted' ? 'удалить' : count(change.qty)}</td>
                                        <td className="text-end">{change.kind === 'deleted' ? '—' : money(change.amount, 2)}</td>
                                        <td className="text-end">{change.kind === 'deleted' ? '—' : money(change.cost, 2)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {result.changes_total > result.changes.length && <p className="text-secondary small mb-0">Показаны первые {result.changes.length} изменений.</p>}
                </>
            )}
        </>
    );
}
