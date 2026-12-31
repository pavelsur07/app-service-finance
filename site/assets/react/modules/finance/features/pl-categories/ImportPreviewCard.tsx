import { useState } from 'react';
import { previewView } from './importPlan';
import { ROUTES } from './plCategories.api';
import type { ImportPlan, ImportPreview } from './plCategories.types';

export interface ImportPreviewCardProps {
    /** «файл tree.json», «базовый шаблон», «компания …». */
    source: string;
    template?: boolean;
    preview: ImportPreview;
    canWrite: boolean;
    applying: boolean;
    onApply: (updateExisting: boolean, plan: ImportPlan) => void;
}

/** Предпросмотр импорта: что создастся, чем отличаются существующие статьи, применение. */
export function ImportPreviewCard({ source, template = false, preview, canWrite, applying, onApply }: ImportPreviewCardProps): JSX.Element | null {
    const [chosen, setChosen] = useState(false);
    const view = previewView(preview);
    if (view === null) {
        return null;
    }
    const { shown, forcedUpdate, updates, updateCodes } = view;
    const updateExisting = forcedUpdate || (chosen && updates.length > 0);
    // На экране — выбранный режим: обновление родителя меняет и пути новых статей.
    const plan = updateExisting ? (preview.update ?? shown) : shown;
    const counters: [string, number | string][] = [
        ['Будет создано', plan.created.length],
        ...(template ? [] : [['Отличаются у существующих', preview.update === null ? '—' : updates.length] as [string, number | string]]),
        ['Без изменений', view.unchanged],
    ];

    return (
        <section className="card" aria-label="Предпросмотр">
            <div className="card-header"><h2 className="card-title text-break">Предпросмотр — {source}</h2></div>
            <div className="card-body">
                {forcedUpdate && (
                    <div className="alert alert-warning">
                        Только добавить недостающие статьи нельзя: {preview.keepError} Импорт возможен только с обновлением существующих статей — проверьте изменения ниже.
                    </div>
                )}
                {plan.unresolvedFormulaCodes.length > 0 && <UnresolvedCodes intro="После импорта в формулах категорий этой компании останутся ссылки на обозначения, которых в ней не будет:" codes={plan.unresolvedFormulaCodes} />}
                <Similar plan={plan} mappingLink />
                <dl className="row g-3 mb-3">
                    {counters.map(([label, value]) => (
                        <div className="col-auto" key={label}>
                            <dt className="text-secondary fw-normal">{label}</dt>
                            <dd className="h2 mb-0">{value}</dd>
                        </div>
                    ))}
                </dl>
                {view.empty && <div className="alert alert-secondary mb-0" role="status">Изменений нет — импортировать нечего.</div>}
                {!view.empty && plan.created.length === 0 && <div className="alert alert-secondary">Новых статей нет{forcedUpdate ? '' : ' — без отметки «Также обновить» импорт ничего не изменит'}.</div>}
                {plan.created.length > 0 && <><h3>Будут созданы</h3><CreatedRows rows={plan.created} /></>}
                {preview.updateError !== null && (
                    <div className="alert alert-secondary">Обновить существующие статьи этим источником нельзя: {preview.updateError} Недостающие статьи добавить можно.</div>
                )}
                {updates.length > 0 && (
                    <>
                        <h3>Существующие статьи отличаются от источника</h3>
                        <p className="text-secondary">
                            {forcedUpdate
                                ? 'Импорт перезапишет поля ниже значениями источника.'
                                : 'По умолчанию импорт их не меняет — только добавляет недостающие статьи. Отметьте «Также обновить», чтобы перезаписать поля ниже значениями источника.'}
                            {' '}Изменения с пометкой «Меняет отчёт» влияют на расчёт ОПиУ: место статьи в дереве, знак, формулы и итоги.
                        </p>
                        {!updateExisting && updateCodes !== null && <UnresolvedCodes intro="Если обновить существующие статьи, в формулах категорий этой компании останутся ссылки на обозначения, которых в ней не будет:" codes={updateCodes} />}
                        <UpdatedRows rows={updates} />
                    </>
                )}
            </div>
            {canWrite && !view.empty && (
                <div className="card-footer d-flex flex-wrap gap-3 align-items-center justify-content-end">
                    {!forcedUpdate && updates.length > 0 && (
                        <label className="form-check mb-0 me-auto">
                            <input type="checkbox" className="form-check-input" checked={chosen} disabled={applying} onChange={(e) => setChosen(e.target.checked)} />
                            <span className="form-check-label">Также обновить существующие статьи ({updates.length})</span>
                        </label>
                    )}
                    <button type="button" className="btn btn-primary" disabled={applying || (plan.created.length === 0 && !updateExisting)} onClick={() => onApply(updateExisting, plan)}>{applying ? 'Импортирую…' : 'Импортировать'}</button>
                </div>
            )}
        </section>
    );
}

function UnresolvedCodes({ intro, codes }: { intro: string; codes: readonly string[] }): JSX.Element {
    return (
        <div className="alert alert-warning">
            {intro} <strong>{codes.join(', ')}</strong>. Это могут быть как переносимые формулы, так и формулы категорий, которых в источнике нет — импорт способен
            освободить код, на который они ссылаются. Формулы не правятся автоматически, проверьте их вручную. Среди перечисленного могут быть имена функций.
        </div>
    );
}

/** Статьи источника, которые не создаются из-за похожих статей компании. */
export function Similar({ plan, mappingLink = false }: { plan: Pick<ImportPlan, 'similar' | 'skippedWithSimilar'>; mappingLink?: boolean }): JSX.Element | null {
    if (plan.similar.length === 0) {
        return null;
    }

    return (
        <div className="alert alert-warning">
            <p>
                Эти статьи не будут созданы: у вас есть статьи с похожими названиями.
                {mappingLink && <> Чтобы шаблон считал их своими, <a href={ROUTES.mapping}>сопоставьте их с шаблоном</a>.</>}
            </p>
            <ul className="mb-0">{plan.similar.map((row, index) => <li key={index}>{row.path} <code>{row.code}</code> — у вас «{row.existingName}»</li>)}</ul>
            {plan.skippedWithSimilar.length > 0 && (
                <>
                    <p className="mt-2 mb-1">Вместе с ними не будут созданы вложенные статьи:</p>
                    <ul className="mb-0">{plan.skippedWithSimilar.map((row, index) => <li key={index}>{row.path} <code>{row.code}</code></li>)}</ul>
                </>
            )}
            {mappingLink && <p className="mt-2 mb-0 small">Сопоставить можно статью того же типа и уровня; иначе переименуйте свою статью, если это не дубль.</p>}
        </div>
    );
}

export function CreatedRows({ rows }: { rows: ImportPlan['created'] }): JSX.Element {
    return (
        <div className="table-responsive mb-3">
            <table className="table table-vcenter">
                <thead><tr><th scope="col">Путь</th><th scope="col">Код</th></tr></thead>
                <tbody>{rows.map((row, index) => <tr key={index}><td className="text-break">{row.path}</td><td>{row.code !== null && <code>{row.code}</code>}</td></tr>)}</tbody>
            </table>
        </div>
    );
}

function UpdatedRows({ rows }: { rows: ImportPlan['updated'] }): JSX.Element {
    return (
        <div className="table-responsive">
            <table className="table table-vcenter mb-0">
                <thead><tr><th scope="col">Статья</th><th scope="col">Поле</th><th scope="col">Сейчас</th><th scope="col">Станет</th></tr></thead>
                <tbody>
                    {rows.flatMap((row, index) => row.changes.map((change, position) => (
                        <tr key={`${index}-${change.field}`}>
                            {position === 0 && <td rowSpan={row.changes.length}>{row.path}{row.code !== null && <div className="small"><code>{row.code}</code></div>}</td>}
                            <td>{change.label}{change.affectsReport && <span className="badge bg-red-lt ms-1">Меняет отчёт</span>}</td>
                            <td className="text-break">{change.from}</td>
                            <td className="text-break">{change.to}</td>
                        </tr>
                    )))}
                </tbody>
            </table>
        </div>
    );
}
