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

export const formatDate = (date: string): string => date.split('-').reverse().join('.');

/** Пока год набирают с клавиатуры, поле отдаёт 0002, 0020, 0202 — это ещё не выбор. */
export const isMonth = (value: string): boolean => /^[12]\d{3}-(0[1-9]|1[0-2])$/.test(value);

function monthEnd(month: string): string {
    const [year, number] = month.split('-').map(Number);

    return `${month}-${String(new Date(Date.UTC(year, number, 0)).getUTCDate()).padStart(2, '0')}`;
}

type Period = Pick<PlReportFilters, 'from' | 'to'>;

/** Месяц «С»: с первого числа; позже конца периода — период становится этим месяцем. */
export function withMonthFrom({ to }: Period, month: string): Period {
    const from = `${month}-01`;

    return { from, to: from > to ? monthEnd(month) : to };
}

/** Месяц «По»: по последнее число; раньше начала периода — период становится этим месяцем. */
export function withMonthTo({ from }: Period, month: string): Period {
    const to = monthEnd(month);

    return { from: to < from ? `${month}-01` : from, to };
}

/** Флажок списка. `null` — отмечены все: такой отчёт включает и суммы без проекта или ЦФО. */
export function toggleId(selected: readonly string[] | null, id: string, all: readonly NamedRef[]): string[] | null {
    const next = all.map((item) => item.id).filter((item) => (selected === null || selected.includes(item)) !== (item === id));

    return next.length === all.length ? null : next;
}

export const isFiltered = (filters: PlReportFilters): boolean => filters.project_ids !== null || filters.center_ids !== null || filters.show_meta;

/**
 * Адрес с прежними именами параметров: по нему же строятся XLSX и JSON. Списки пишутся целиком,
 * потому что маркер `*FiltersPresent` без id для сервера значит «не выбрано ничего».
 */
export function toSearch(filters: PlReportFilters, projects: readonly NamedRef[], centers: readonly NamedRef[]): string {
    const params = new URLSearchParams({ from: filters.from, to: filters.to, grouping: filters.grouping, layout: filters.layout });
    if (filters.show_meta) {
        params.set('show_meta', '1');
    }
    const list = (marker: string, name: string, selected: readonly string[] | null, all: readonly NamedRef[]): void => {
        if (selected === null && all.length === 0) {
            return;
        }
        params.set(marker, '1');
        (selected ?? all.map((item) => item.id)).forEach((id) => params.append(`${name}[]`, id));
    };
    list('projectFiltersPresent', 'projectDirectionIds', filters.project_ids, projects);
    list('responsibilityCenterFiltersPresent', 'responsibilityCenterIds', filters.center_ids, centers);

    return `?${params.toString()}`;
}

/** Тот же отчёт для другой компании: проекты и ЦФО прежней ей не подходят и дали бы пустой отбор. */
export function withoutDimensions(search: string): string {
    const params = new URLSearchParams(search);

    return `?${new URLSearchParams([...params].filter(([name]) => ['from', 'to', 'grouping', 'layout', 'show_meta'].includes(name))).toString()}`;
}

/** Адрес выгрузки — с датами экрана: период по умолчанию сервер считает от «сегодня», и завтра он будет другим. */
export function exportSearch(search: string, { from, to }: Period): string {
    const params = new URLSearchParams(search);
    params.set('from', from);
    params.set('to', to);

    return `?${params.toString()}`;
}
