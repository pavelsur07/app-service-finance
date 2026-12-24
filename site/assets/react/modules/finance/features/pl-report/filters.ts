import type { NamedRef, PlReportFilters } from './pl-report.types';

const MONTHS = ['Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'];

/** «Февраль – Июль 2026», «Декабрь 2025 – Февраль 2026». */
export function periodLabel(from: string, to: string): string {
    const [fromYear, toYear] = [from.slice(0, 4), to.slice(0, 4)];
    const [fromMonth, toMonth] = [from, to].map((date) => MONTHS[Number(date.slice(5, 7)) - 1]);
    if (fromYear !== toYear) {
        return `${fromMonth} ${fromYear} – ${toMonth} ${toYear}`;
    }

    return fromMonth === toMonth ? `${fromMonth} ${toYear}` : `${fromMonth} – ${toMonth} ${toYear}`;
}

/** Флажок списка. `null` — отмечены все: такой отчёт включает и суммы без проекта или ЦФО. */
export function toggleId(selected: readonly string[] | null, id: string, all: readonly NamedRef[]): string[] | null {
    const next = all.map((item) => item.id).filter((item) => (selected === null || selected.includes(item)) !== (item === id));

    return next.length === all.length ? null : next;
}

export const isFiltered = (filters: PlReportFilters): boolean => filters.project_ids !== null || filters.center_ids !== null || filters.show_meta;

/**
 * Адрес с прежними именами параметров: по нему же строятся XLSX и JSON. «Все» — без перечня id, иначе в старой
 * ссылке новый проект или ЦФО оказался бы не выбран. Маркер `=1` без id для сервера значит «не выбрано ничего»;
 * проектам нужен `=all`: без него «Итого» по проектам — сумма колонок, где вложенные посчитаны дважды.
 */
export function toSearch(filters: PlReportFilters): string {
    const params = new URLSearchParams({ from: filters.from, to: filters.to, grouping: filters.grouping, layout: filters.layout });
    if (filters.show_meta) {
        params.set('show_meta', '1');
    }
    params.set('projectFiltersPresent', filters.project_ids === null ? 'all' : '1');
    filters.project_ids?.forEach((id) => params.append('projectDirectionIds[]', id));
    if (filters.center_ids !== null) {
        params.set('responsibilityCenterFiltersPresent', '1');
        filters.center_ids.forEach((id) => params.append('responsibilityCenterIds[]', id));
    }

    return `?${params.toString()}`;
}

/** Тот же отчёт для другой компании: проекты и ЦФО прежней ей не подходят и дали бы пустой отбор. */
export function withoutDimensions(search: string): string {
    const params = new URLSearchParams(search);

    const kept = [...params].filter(([name]) => ['from', 'to', 'grouping', 'layout', 'show_meta'].includes(name));

    return `?${new URLSearchParams([...kept, ['projectFiltersPresent', 'all']]).toString()}`;
}

/** Адрес выгрузки — с датами экрана: период по умолчанию сервер считает от «сегодня», и завтра он будет другим. */
export function exportSearch(search: string, { from, to }: Pick<PlReportFilters, 'from' | 'to'>): string {
    const params = new URLSearchParams(search);
    params.set('from', from);
    params.set('to', to);

    return `?${params.toString()}`;
}
