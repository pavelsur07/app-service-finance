import { useState } from 'react';
import { ApiError } from '@/api/client';
import { Amount } from '@/react/shared/ui/Amount';
import { Modal } from '@/react/shared/ui/Modal';
import { day } from './format';
import { PURPOSES, importItems, listingTitle } from './selfBuyouts';
import type { SaveItem, SelfBuyoutPreview } from './self-buyouts.types';

export interface SelfBuyoutImportModalProps {
    channelLabels: Readonly<Record<string, string>>;
    /** Шаблон xlsx: заголовки и список товаров компании. */
    templateHref: string;
    preview: (file: File) => Promise<SelfBuyoutPreview>;
    onSave: (items: SaveItem[]) => Promise<void>;
    onClose: () => void;
}

/** Загрузка отметок из xlsx: проверка файла с ошибками по строкам, запись только исправных строк. */
export function SelfBuyoutImportModal({ channelLabels, templateHref, preview, onSave, onClose }: SelfBuyoutImportModalProps): JSX.Element {
    const [file, setFile] = useState<File | null>(null);
    const [result, setResult] = useState<SelfBuyoutPreview | null>(null);
    const [failure, setFailure] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const items = result === null ? [] : importItems(result.rows);
    const fail = (fallback: string) => (e: unknown): void => {
        setFailure(e instanceof ApiError ? e.message : fallback);
        setBusy(false);
    };

    const check = (): void => {
        if (file === null) {
            setFailure('Выберите файл .xlsx.');

            return;
        }
        setBusy(true);
        setFailure(null);
        preview(file).then((data) => {
            setResult(data);
            setBusy(false);
        }, fail('Не удалось проверить файл.'));
    };
    const save = (): void => {
        setBusy(true);
        setFailure(null);
        onSave(items).then(onClose, fail('Не удалось записать отметки.'));
    };

    return (
        <Modal
            title="Загрузить самовыкупы из файла"
            onClose={onClose}
            busy={busy}
            scrollable
            footer={(
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    {result === null ? (
                        <button type="button" className="btn btn-primary" disabled={busy || file === null} onClick={check}>{busy ? 'Проверяем…' : 'Проверить файл'}</button>
                    ) : (
                        <>
                            <button type="button" className="btn" disabled={busy} onClick={() => { setResult(null); setFile(null); }}>Другой файл</button>
                            <button type="button" className="btn btn-primary" disabled={busy || items.length === 0} onClick={save}>
                                {busy ? 'Записываем…' : `Записать ${items.length}`}
                            </button>
                        </>
                    )}
                </>
            )}
        >
            {failure !== null && <div className="alert alert-danger" role="alert">{failure}</div>}
            {result === null ? (
                <>
                    <p className="mb-2">
                        Первая строка — заголовки. Обязательные колонки: «Дата», «Артикул» (SKU маркетплейса или артикул продавца), «Штук».
                        Необязательные: «Цена продажи, ₽» (цена продавца за штуку, если в этот день были продажи по другой цене), «Маркетплейс» (Ozon или WB — если артикул есть на обоих), «Вознаграждение, ₽», «Цель» («Продвижение» или «Возврат товара»).
                        {' '}<a href={templateHref} download>Скачать шаблон</a> — с колонками и списком ваших товаров.
                    </p>
                    <p className="text-secondary small mb-3">Отметка за тот же товар, день, цену и цель заменяет прежнюю; без цели у прежней отметки она не меняется, новая — продвижение; цена уточняет отметку без цены. Колонка «Товар вернулся» из прежнего шаблона не учитывается: себестоимость возвращается всегда. Ничего не записывается до подтверждения.</p>
                    <input
                        type="file"
                        className="form-control"
                        accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        aria-label="Файл .xlsx"
                        onChange={(event) => setFile(event.target.files?.[0] ?? null)}
                    />
                </>
            ) : (
                <>
                    <p className="mb-2" role="status">
                        Готово к записи: {result.valid}.{result.invalid > 0 && <> С ошибками: {result.invalid} — они не запишутся, исправьте файл и загрузите снова.</>}
                    </p>
                    <div className="table-responsive">
                        <table className="table table-sm table-vcenter">
                            <thead>
                                <tr>
                                    <th className="text-end">Строка</th>
                                    <th>Товар</th>
                                    <th>Дата</th>
                                    <th>Цель</th>
                                    <th className="text-end">Штук</th>
                                    <th className="text-end">Цена, ₽</th>
                                    <th className="text-end">Вознагр., ₽</th>
                                </tr>
                            </thead>
                            <tbody>
                                {result.rows.map((row) => {
                                    const { title, meta } = listingTitle(row.listing, channelLabels);

                                    return (
                                        <tr key={row.row}>
                                            <td className="text-end text-secondary">{row.row}</td>
                                            <td>
                                                {row.listing === null ? row.article : title}
                                                {row.listing !== null && meta !== '' && <div className="text-secondary small">{meta}</div>}
                                                {row.error !== null && <div className="text-danger small">{row.error}</div>}
                                            </td>
                                            <td>{day(row.date)}</td>
                                            <td>{row.purpose === null ? <span className="text-secondary" title="У прежней отметки цель не изменится, новая — продвижение">не указана</span> : PURPOSES[row.purpose]}</td>
                                            <td className="text-end">{row.quantity ?? '—'}</td>
                                            <td className="text-end">{row.sale_price === null ? 'средняя' : <Amount value={row.sale_price} />}</td>
                                            <td className="text-end">{row.agent_fee === null ? '—' : <Amount value={row.agent_fee} />}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </>
            )}
        </Modal>
    );
}
