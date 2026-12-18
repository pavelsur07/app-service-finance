import { Amount } from '@/react/shared/ui/Amount';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { BudgetTabs } from '../../shared/BudgetTabs';
import { ActionMenuItem, StatusBadge } from '../../shared/BudgetVersionActions';
import { archiveAction, READ_ONLY_HINT, statusAction } from '../../shared/version-actions';
import type { StatusAction } from '../../shared/version-actions';
import { versionUrl, yearUrl } from '../../shared/budget-routes';
import type { BudgetVersion, NewVersionForm, VersionsPageProps } from '../../shared/budget-page.types';

export interface VersionsViewProps {
    data: VersionsPageProps;
    archiveOpen: boolean;
    onArchiveToggle: () => void;
    onNew: (initial: NewVersionForm) => void;
    onStatus: (version: BudgetVersion, action: StatusAction) => void;
}

export function VersionsView({ data, archiveOpen, onArchiveToggle, onNew, onStatus }: VersionsViewProps): JSX.Element {
    const { year, years, versions, archived, canWrite, isOwner, yearTotals, hasLastYearFact } = data;
    const empty = versions.length + archived.length === 0;
    const prev = years.filter((y) => y < year).at(-1);
    const next = years.find((y) => y > year);
    const columns = yearTotals === null ? 4 : 5;
    const yearStep = (value: number | undefined, previous: boolean): JSX.Element => {
        const icon = <i className={`ti ti-chevron-${previous ? 'left' : 'right'}`} aria-hidden="true" />;
        return value === undefined ? (
            <span className="budget-year__step disabled" aria-hidden="true">
                {icon}
            </span>
        ) : (
            <a
                className="budget-year__step"
                href={yearUrl(value)}
                aria-label={`${previous ? 'Предыдущий' : 'Следующий'} год, ${value}`}
            >
                {icon}
            </a>
        );
    };
    const row = (version: BudgetVersion): JSX.Element => {
        const actions = [statusAction(version, canWrite, isOwner)];
        if (version.status === 'draft') actions.push(archiveAction(version, canWrite));
        const copiedFrom = version.copiedFromId === null ? undefined : data.names[version.copiedFromId];
        const total = yearTotals?.[version.id];
        return (
            <tr
                key={version.id}
                className={`budget-versions__row${version.status === 'archived' ? ' vf-row-muted' : ''}`}
            >
                <td className="budget-versions__name">
                    <a className="budget-versions__link" href={versionUrl(version.id)}>
                        {version.name}
                    </a>
                    {copiedFrom !== undefined && <div className="small text-secondary">копия «{copiedFrom}»</div>}
                </td>
                <td className="budget-versions__status">
                    <StatusBadge version={version} />
                </td>
                {yearTotals !== null && (
                    <td className="text-end text-nowrap budget-versions__total">
                        {total === undefined ? '—' : <Amount value={total} />}
                        <span className="budget-versions__total-unit"> ₽ за год</span>
                    </td>
                )}
                <td className="text-secondary text-nowrap budget-versions__updated">{version.updatedAt}</td>
                <td className="text-end budget-versions__menu">
                    <DropdownMenu
                        label={<i className="ti ti-dots" aria-hidden="true" />}
                        buttonClassName="btn btn-ghost-secondary btn-icon btn-sm"
                        ariaLabel={`Действия с вариантом «${version.name}»`}
                    >
                        {(close) => (
                            <>
                                <a className="dropdown-item" role="menuitem" href={versionUrl(version.id)}>
                                    Открыть
                                </a>
                                <ActionMenuItem
                                    label="Копировать"
                                    reason={canWrite ? null : READ_ONLY_HINT}
                                    onClick={() => {
                                        close();
                                        onNew({ method: 'copy', copyFrom: version.id });
                                    }}
                                />
                                {actions.map((action) => (
                                    <ActionMenuItem
                                        key={action.target}
                                        label={action.label}
                                        reason={action.reason}
                                        onClick={() => {
                                            close();
                                            onStatus(version, action);
                                        }}
                                    />
                                ))}
                            </>
                        )}
                    </DropdownMenu>
                </td>
            </tr>
        );
    };

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Доходы и расходы</li>
                            <li className="breadcrumb-item active" aria-current="page">
                                Бюджет ОПиУ
                            </li>
                        </ol>
                    </nav>
                    <h1>Бюджет ОПиУ</h1>
                    <p className="vf-ops-head__lead">
                        Плановые показатели по статьям ОПиУ на год. Утверждённый вариант — основа для сравнения
                        план–факт.
                    </p>
                </div>
                <div className="budget-head-actions d-print-none">
                    <div className="budget-year" role="group" aria-label="Год бюджета">
                        {yearStep(prev, true)}
                        <select
                            aria-label="Год"
                            className="budget-year__select"
                            value={year}
                            onChange={(event) => window.location.assign(yearUrl(Number(event.target.value)))}
                        >
                            {years.map((y) => (
                                <option key={y} value={y}>
                                    {y}
                                </option>
                            ))}
                        </select>
                        {yearStep(next, false)}
                    </div>
                    <div className="budget-disabled">
                        <button
                            type="button"
                            className="btn btn-primary"
                            disabled={!canWrite}
                            aria-describedby={!canWrite ? 'budget-new-reason' : undefined}
                            onClick={() => onNew({ method: 'empty' })}
                        >
                            <i className="ti ti-plus me-1" aria-hidden="true" />
                            Новый вариант
                        </button>
                        {!canWrite && (
                            <span className="budget-disabled__reason" id="budget-new-reason">
                                {READ_ONLY_HINT}
                            </span>
                        )}
                    </div>
                </div>
            </div>
            <div className="card vf-card mb-4">
                <BudgetTabs year={year} active="versions" count={versions.length} />
                {empty ? (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">На {year} год вариантов нет</div>
                        <div className="vf-ops-empty__hint">
                            Создайте вариант и заполните план по статьям ОПиУ на 12 месяцев.
                        </div>
                        <div className="btn-list justify-content-center">
                            <button
                                type="button"
                                className="btn btn-primary"
                                disabled={!canWrite}
                                aria-describedby={!canWrite ? 'budget-fact-reason' : undefined}
                                onClick={() => onNew({ method: 'empty' })}
                            >
                                Создать пустой
                            </button>
                            <button
                                type="button"
                                className="btn"
                                disabled={!canWrite || !hasLastYearFact}
                                aria-describedby={!canWrite || !hasLastYearFact ? 'budget-fact-reason' : undefined}
                                onClick={() => onNew({ method: 'fact' })}
                            >
                                Заполнить из факта {year - 1}
                            </button>
                        </div>
                        <p className="small text-secondary mt-2 mb-0" id="budget-fact-reason">
                            {!canWrite
                                ? READ_ONLY_HINT
                                : !hasLastYearFact
                                  ? `За ${year - 1} год нет факта ОПиУ — заполнять нечем.`
                                  : `План каждого месяца = факт ОПиУ того же месяца ${year - 1} года во всех парах «проект × ЦФО».`}
                        </p>
                    </div>
                ) : (
                    <>
                        <div className="table-responsive position-relative">
                            <table className="table card-table table-vcenter vf-table budget-versions">
                                <thead>
                                    <tr>
                                        <th>Название</th>
                                        <th>Статус</th>
                                        {yearTotals !== null && (
                                            <th className="text-end text-nowrap">Чистая прибыль, ₽</th>
                                        )}
                                        <th className="budget-versions__updated">Изменён</th>
                                        <th className="text-end">
                                            <span className="visually-hidden">Действия</span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {versions.map(row)}
                                    {versions.length === 0 && (
                                        <tr className="budget-versions__none">
                                            <td colSpan={columns} className="text-secondary">
                                                Активных вариантов нет — все в архиве.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                                {archived.length > 0 && (
                                    <>
                                        <tbody className="budget-versions__archive">
                                            <tr className="budget-versions__archive-toggle">
                                                <td colSpan={columns}>
                                                    <button
                                                        type="button"
                                                        className="budget-archive-toggle"
                                                        aria-expanded={archiveOpen}
                                                        aria-controls="budget-archive-rows"
                                                        onClick={onArchiveToggle}
                                                    >
                                                        <i className="ti ti-chevron-right" aria-hidden="true" />
                                                        Архив ({archived.length})
                                                    </button>
                                                </td>
                                            </tr>
                                        </tbody>
                                        <tbody id="budget-archive-rows" hidden={!archiveOpen}>
                                            {archived.map(row)}
                                        </tbody>
                                    </>
                                )}
                            </table>
                        </div>
                        <div className="card-footer text-secondary small">
                            Утверждённый вариант показан первым.
                            {yearTotals !== null && ' «Чистая прибыль» — строка NET_PROFIT дерева ОПиУ за год.'}
                        </div>
                    </>
                )}
            </div>
        </>
    );
}
