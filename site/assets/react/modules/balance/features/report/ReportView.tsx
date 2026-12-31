import '@/styles/components/category-tree.css';
import '@/styles/components/balance-totals.css';
import '../common/balance-screens.css';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { previousDay, previousMonthEnd, previousQuarterEnd, yearStart } from '../common/dates';
import { DatePill } from '../common/DatePill';
import type { Report } from './report.types';
import { ReportSummary } from './ReportSummary';
import { ReportTable } from './ReportTable';
import type { ReportTableProps } from './ReportTable';
import { ROUTES } from './reportUrl';

export interface ReportViewProps extends ReportTableProps {
    hideZero: boolean;
    onHideZero: (hide: boolean) => void;
    onDate: (date: string) => void;
    /** null — без сравнения. */
    onCompare: (date: string | null) => void;
    allOpen: boolean;
    onToggleAll: () => void;
}

const dateOptions = (base: string): { label: string; date: string }[] => [
    { label: 'Конец прошлого месяца', date: previousMonthEnd(base) },
    { label: 'Конец прошлого квартала', date: previousQuarterEnd(base) },
    { label: 'Начало года', date: yearStart(base) },
];

/** Содержимое карточки «Баланс». */
export function ReportView(props: ReportViewProps): JSX.Element {
    const { report, hideZero, onHideZero, onDate, onCompare, allOpen, onToggleAll } = props;
    if (!report.initialized) {
        return <NotStarted report={report} />;
    }
    const { today, date, startDate, compare, started } = report;
    const future = date > today;

    return (
        <>
            <div className="vf-br-bar">
                <DatePill
                    label={`На ${formatDateRu(date)}`}
                    active
                    icon="ti-calendar"
                    dialogLabel="Дата баланса"
                    options={[{ label: 'Сегодня', date: today }, ...dateOptions(today)]}
                    selected={date}
                    max={today}
                    maxHint="Дата не позже сегодняшней."
                    onPick={(picked) => onDate(picked ?? today)}
                />
                {started && (
                    <>
                        <DatePill
                            label={compare === null ? 'Сравнить' : `Сравнить с ${formatDateRu(compare.date)}`}
                            active={compare !== null}
                            dialogLabel="Дата для сравнения"
                            options={dateOptions(date)}
                            selected={compare?.date ?? ''}
                            noneLabel="Без сравнения"
                            max={future ? today : previousDay(date)}
                            maxHint={future ? 'Дата не позже сегодняшней.' : `Выберите дату раньше ${formatDateRu(date)}.`}
                            onPick={onCompare}
                        />
                        <button type="button" className="btn" disabled={!props.sections.some((section) => section.rows.some((row) => row.childCount > 0))} onClick={onToggleAll}>
                            <i className={`ti ${allOpen ? 'ti-chevrons-up' : 'ti-chevrons-down'} me-1`} aria-hidden="true" />{allOpen ? 'Свернуть все' : 'Развернуть все'}
                        </button>
                        <label className="form-check ms-auto">
                            <input type="checkbox" className="form-check-input" checked={hideZero} onChange={(e) => onHideZero(e.target.checked)} />
                            <span className="form-check-label">Скрыть нулевые</span>
                        </label>
                    </>
                )}
            </div>
            {started ? (
                <>
                    <ReportSummary report={report} sections={props.sections} />
                    <ReportTable report={report} sections={props.sections} onToggle={props.onToggle} />
                </>
            ) : startDate !== null && (
                <div className="vf-br-start">
                    <h2>{`На ${formatDateRu(date)} учёт ещё не начат`}</h2>
                    <p>{`Он ведётся с ${formatDateRu(startDate)}. Выберите более позднюю дату.`}</p>
                    <button type="button" className="btn" onClick={() => onDate(startDate)}>{`Показать на ${formatDateRu(startDate)}`}</button>
                </div>
            )}
        </>
    );
}

function NotStarted({ report: { permissions, currency } }: { report: Report }): JSX.Element {
    const canOpen = permissions.prepare && currency !== null;

    return (
        <div className="vf-br-start">
            <h2>Учёт ещё не начат</h2>
            <p>Укажите валюту и дату начала, затем введите начальные остатки. Статьи и типовые счета уже созданы.</p>
            {(permissions.manage || canOpen) && (
                <div className="btn-list justify-content-center">
                    {permissions.manage && <a className="btn btn-primary" href={ROUTES.setup}>Настроить учёт</a>}
                    {canOpen && <a className="btn" href={ROUTES.opening}>Ввести начальные остатки</a>}
                </div>
            )}
        </div>
    );
}
