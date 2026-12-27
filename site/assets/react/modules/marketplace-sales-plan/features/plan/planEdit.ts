import { count } from '../../shared/format';
import type { FactRow } from '../../shared/types';
import type { BaseMonth, FillResult, MonthValues, PlanChanges, PlanRow } from './plan.types';

/** Поля «Месяц целиком» из плана строки. */
export function monthValues({ plan }: PlanRow): MonthValues {
    return { qty: String(plan.qty), check: plan.average_check ?? '', cost: plan.unit_cost ?? '' };
}

/** Факт месяца-основы для полей месяца; 0 шт не подставляется — раскладка нулём убрала бы план. */
export function prefill(base: BaseMonth): MonthValues | null {
    return base.qty > 0 ? { qty: String(base.qty), check: base.check ?? '', cost: base.unit_cost ?? '' } : null;
}

/** План дней текстом: нет плана — пусто. */
export function dayValues(days: readonly FactRow[]): Record<string, string> {
    return Object.fromEntries(days.map((day) => [day.from ?? '', day.cell.plan.qty === 0 ? '' : String(day.cell.plan.qty)]));
}

export interface SaveDaysBody {
    month: string;
    qty: string;
    was_qty: string;
    check: string;
    was_check: string;
    cost: string;
    was_cost: string;
    days: { date: string; qty: string; was: string }[];
}

/** Введённое и показанное до правки: сервер сохранит только изменённые дни и не затрёт чужую правку. */
export function saveDaysBody(month: string, values: MonthValues, was: MonthValues, days: Readonly<Record<string, string>>, wasDays: Readonly<Record<string, string>>): SaveDaysBody {
    return {
        month,
        qty: values.qty,
        was_qty: was.qty,
        check: values.check,
        was_check: was.check,
        cost: values.cost,
        was_cost: was.cost,
        days: Object.entries(days).map(([date, qty]) => ({ date, qty, was: wasDays[date] ?? '' })),
    };
}

export function filledText({ month_label, listings, cells }: FillResult): string {
    return `План на ${month_label} записан: листингов ${count(listings)}, записей «листинг × день» ${count(cells)}.`;
}

function changesText({ created, changed, deleted }: PlanChanges): string | null {
    return created + changed + deleted === 0 ? null : `новых дней ${count(created)}, изменённых ${count(changed)}, удалённых ${count(deleted)}.`;
}

export function savedText(monthLabel: string, changes: PlanChanges): string {
    const text = changesText(changes);

    return text === null ? 'Изменений по дням нет. Месяц целиком раскладывает кнопка «Разложить по дням».' : `План на ${monthLabel} сохранён: ${text}`;
}

export function appliedText(changes: PlanChanges): string {
    const text = changesText(changes);

    return text === null ? 'Изменений нет: план уже совпадает с файлом.' : `План обновлён: ${text}`;
}
