import { useEffect, useMemo } from 'react';
import { createPortal } from 'react-dom';
import { defaultOpen, parentIds } from '@/react/shared/category-tree/tree';
import { useOpenBranches } from '@/react/shared/category-tree/useOpenBranches';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { LoadState } from '@/react/shared/ui/LoadState';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import type { Report, ReportPageProps, ReportUrl } from './report.types';
import { sections, toNodes, withoutZero } from './reportTree';
import { NO_COMPARE, readUrl, reportTabs, reportUrl, ROUTES, toSearch, withDate } from './reportUrl';
import { ReportView } from './ReportView';

export interface ReportWidgetProps extends ReportPageProps {
    /** Места серверной страницы: подзаголовок и кнопки шапки. */
    slots: { lead: HTMLElement | null; actions: HTMLElement | null };
}

const leadOf = ({ initialized, date, startDate }: Report): string => (initialized && startDate !== null
    ? `На конец дня ${formatDateRu(date)}. Учёт ведётся с ${formatDateRu(startDate)}.`
    : 'Активы и обязательства компании на выбранную дату.');

/** Экран «Баланс»: даты и скрытие нулей — в адресе, раскрытие — в браузере. */
export function ReportWidget({ companyId, slots }: ReportWidgetProps): JSX.Element {
    const { state: url, navigate } = useUrlState<ReportUrl>(readUrl, toSearch);
    const resource = useResource<Report>(reportUrl(url));
    const branches = useOpenBranches(`vf.balance-report.open.${companyId}`);
    const report = resource.data;
    useEffect(() => {
        const current = document.querySelector<HTMLAnchorElement>('[data-balance-nav] [aria-current="page"]');
        if (current) {
            current.search = toSearch(url);
        }
        const tabs = report !== null && resource.dataUrl === reportUrl(url)
            ? reportTabs(report.date, report.compare?.date ?? NO_COMPARE)
            : reportTabs(url.date, url.compare);
        for (const page of ['statement', 'compare'] as const) {
            const link = document.querySelector<HTMLAnchorElement>(`[data-balance-nav] a[href^="/balance/${page}"]`);
            if (link) {
                link.search = tabs?.[page] ?? '';
            }
        }
    }, [report, resource.dataUrl, url]);
    const all = useMemo(() => toNodes(report?.rows ?? []), [report]);
    const nodes = useMemo(() => (url.hideZero ? withoutZero(all) : all), [all, url.hideZero]);
    const open = useMemo(() => new Set(branches.ids ?? defaultOpen(all)), [branches.ids, all]);
    const groups = useMemo(() => parentIds(nodes), [nodes]);
    const allOpen = groups.length > 0 && groups.every((id) => open.has(id));

    return (
        <>
            {slots.lead !== null && report !== null && createPortal(leadOf(report), slots.lead)}
            {slots.actions !== null && report !== null && report.started && report.permissions.manage && createPortal(
                <a className="btn" href={ROUTES.cash(report.date)}><i className="ti ti-arrows-exchange me-1" aria-hidden="true" />Сверить с ДДС</a>,
                slots.actions,
            )}
            <LoadState
                resource={resource}
                inCard
                resetHref={ROUTES.index}
                resetLabel="Показать на сегодня"
                notFound={{ href: ROUTES.index, label: 'Обновить страницу' }}
                skeleton={<TableSkeleton label="Загружаю баланс" columns={['Статья', 'Остаток']} />}
            >
                {(loaded) => (
                    <ReportView
                        report={loaded}
                        sections={sections(loaded, nodes, open)}
                        hideZero={url.hideZero}
                        onHideZero={(hideZero) => navigate({ ...url, hideZero })}
                        onDate={(date) => navigate(withDate(url, date))}
                        onCompare={(date) => navigate({ ...url, compare: date ?? NO_COMPARE })}
                        allOpen={allOpen}
                        onToggleAll={() => branches.set(allOpen ? [...open].filter((id) => !groups.includes(id)) : [...new Set([...open, ...groups])])}
                        onToggle={(id) => branches.set(open.has(id) ? [...open].filter((item) => item !== id) : [...open, id])}
                    />
                )}
            </LoadState>
        </>
    );
}
