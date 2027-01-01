import { LoadingState } from '@/react/shared/ui/EmptyState';
import { useState } from 'react';
import { createPortal } from 'react-dom';
import { ReportToolbar } from '@/react/shared/report/ReportToolbar';
import { loadSetting, readBranches, saveSetting } from '@/react/shared/report/preferences';
import { branchIds } from './tree';
import { isFiltered, periodLabel } from './filters';
import type { PlReportPageProps } from './pl-report.types';
import { PlReportFilterBar } from './PlReportFilterBar';
import { PlReportTable } from './PlReportTable';
import type { PlReportState } from './usePlReport';

export interface PlReportViewProps extends PlReportState, Pick<PlReportPageProps, 'presets' | 'taxProfile' | 'companyId'> {
    toolbar: HTMLElement;
    viewport: HTMLElement;
    xlsxHref: string;
    jsonHref: string;
    journalUrl: string;
}

/** Страница отчёта ОПиУ: шапка, фильтры, предупреждения расчёта, таблица. */
export function PlReportView(props: PlReportViewProps): JSX.Element {
    const { filters, report, loading, error } = props;
    const key = 'vf.pl.expanded.' + props.companyId;
    const branches = branchIds(report?.rows ?? []);
    const [selection, setSelection] = useState<ReadonlySet<string> | null>(null);
    const expanded = selection ?? readBranches(loadSetting('sessionStorage', key), branches);
    const allExpanded = branches.every(id => expanded.has(id));
    const update = (next: ReadonlySet<string>): void => {
        setSelection(next);
        saveSetting('sessionStorage', key, JSON.stringify([...next]));
    };

    return (
        <>
            {createPortal(
                <>
                    <header className="vf-page-head mb-3">
                        <div className="vf-page-head__title">
                            <nav aria-label="Путь">
                                <ol className="breadcrumb">
                                    <li className="breadcrumb-item">Отчёты</li>
                                    <li className="breadcrumb-item active" aria-current="page">ОПиУ</li>
                                </ol>
                            </nav>
                            <h1>Отчёт о прибылях и убытках</h1>
                            <p className="text-secondary mb-0">{periodLabel(filters.from, filters.to)}</p>
                            <TaxProfileLine {...props.taxProfile} />
                        </div>
                        <div className="btn-list d-print-none">
                            <a href={props.xlsxHref} className="btn" title="Скачать текущий отчёт в формате XLSX" data-testid="btn-export-xlsx">
                                <i className="ti ti-file-spreadsheet" aria-hidden="true" /> XLSX
                            </a>
                            <a href={props.jsonHref} className="btn" title="Скачать отчёт в формате JSON для проверки">
                                <i className="ti ti-download" aria-hidden="true" /> JSON
                            </a>
                        </div>
                    </header>
                    <div className="d-print-none">
                        <ReportToolbar viewport={props.viewport} title="Фильтры ОПиУ" filtered={isFiltered(filters)}
                            columns={report?.columns} moreLabel={filters.layout === 'projects' ? 'Ещё проекты справа' : 'Ещё периоды справа'}
                            canExpand={branches.length > 0} allExpanded={allExpanded}
                            toggleAll={() => update(new Set(allExpanded ? [] : branches))}>
                            <fieldset disabled={props.stale} className="pl-report-controls">
                                <PlReportFilterBar filters={filters} projects={props.projects} centers={props.centers}
                                    presets={props.presets} onChange={props.change} />
                            </fieldset>
                        </ReportToolbar>
                    </div>
                </>,
                props.toolbar,
            )}

            {error !== null && (
                <div className="alert alert-danger mb-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                    <span>{error}</span>
                    <button type="button" className="btn btn-sm" disabled={loading} onClick={props.reload}>Повторить</button>
                </div>
            )}

            {report === null && error === null && <LoadingState />}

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
                    <PlReportTable report={report} showMeta={report.filters.show_meta} expanded={expanded} onExpandedChange={update} journalUrl={props.journalUrl} />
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
