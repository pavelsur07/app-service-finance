import { useState } from 'react';
import { periodLabel } from './filters';
import type { PlReportPageProps } from './pl-report.types';
import { PlReportFilterBar } from './PlReportFilterBar';
import { PlReportTable } from './PlReportTable';
import type { PlReportState } from './usePlReport';

export interface PlReportViewProps extends PlReportState, Pick<PlReportPageProps, 'presets' | 'taxProfile'> {
    xlsxHref: string;
    jsonHref: string;
    journalUrl: string;
}

/** Страница отчёта ОПиУ: шапка, фильтры, предупреждения расчёта, таблица. */
export function PlReportView(props: PlReportViewProps): JSX.Element {
    const { filters, report, loading, error } = props;
    // Здесь, а не в таблице: раскрытые статьи переживают ошибку загрузки.
    const [expanded, setExpanded] = useState<ReadonlySet<string>>(new Set());

    return (
        <>
            <header className="page-header mb-3">
                <div className="row g-2 align-items-start">
                    <div className="col">
                        <h2 className="page-title">Отчёт о прибылях и убытках</h2>
                        <p className="text-secondary mb-0">{periodLabel(filters.from, filters.to)}</p>
                        <TaxProfileLine {...props.taxProfile} />
                    </div>
                    <div className="col-auto ms-auto d-print-none">
                        <div className="btn-list">
                            <a href={props.xlsxHref} className="btn btn-outline-secondary" title="Скачать текущий отчёт в формате XLSX" data-testid="btn-export-xlsx">
                                <i className="ti ti-file-spreadsheet" aria-hidden="true" /> XLSX
                            </a>
                            <a href={props.jsonHref} className="btn btn-outline-secondary" title="Скачать отчёт в формате JSON для проверки">
                                <i className="ti ti-download" aria-hidden="true" /> JSON
                            </a>
                        </div>
                    </div>
                </div>
            </header>

            <fieldset disabled={props.stale}>
                <PlReportFilterBar filters={filters} projects={props.projects} centers={props.centers} presets={props.presets} onChange={props.change} />
            </fieldset>

            {error !== null && (
                <div className="alert alert-danger mb-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                    <span>{error}</span>
                    <button type="button" className="btn btn-sm" disabled={loading} onClick={props.reload}>Повторить</button>
                </div>
            )}

            {report === null && error === null && <div className="vf-ops-empty" role="status">Загрузка…</div>}

            {report !== null && (
                // Пока грузится новый отбор, прежняя таблица приглушена.
                <div className={loading ? 'opacity-50' : undefined} aria-busy={loading}>
                    {report.warnings.length > 0 && (
                        <div className="alert alert-warning mb-3">
                            <strong>Предупреждения:</strong>
                            <ul className="mb-0">
                                {report.warnings.map((warning) => <li key={warning}>{warning}</li>)}
                            </ul>
                        </div>
                    )}
                    {report.journal_hint !== null && (
                        <p className="text-secondary small mb-2" data-journal-hint>
                            <i className="ti ti-info-circle" aria-hidden="true" /> {report.journal_hint}
                        </p>
                    )}
                    <PlReportTable report={report} showMeta={filters.show_meta} expanded={expanded} onExpandedChange={setExpanded} journalUrl={props.journalUrl} />
                </div>
            )}
        </>
    );
}

/** Как `company/_tax_profile_line.html.twig` в отчёте ДДС. */
function TaxProfileLine({ label, editUrl }: PlReportPageProps['taxProfile']): JSX.Element {
    return (
        <div className="text-secondary small mt-1" data-tax-profile-line>
            {label !== null
                ? <>Налоговый режим: {label}{editUrl !== null && <> · <a href={editUrl}>изменить</a></>}</>
                : (
                    <>
                        <span className="text-warning"><i className="ti ti-alert-triangle" aria-hidden="true" /> Налоговый режим не выбран</span>
                        {editUrl !== null && <> — <a href={editUrl}>указать</a></>}
                    </>
                )}
        </div>
    );
}
