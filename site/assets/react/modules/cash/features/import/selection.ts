import type { Marks, Plan } from './import.api';

/** Отметки обновлений одного плана. */
export interface SelectionState {
    /** Страница плана, от которой взят счётчик. */
    page: Plan;
    /**
     * Всё, что отметили на этом экране, на любой странице. Уходит вместе с запуском: одновременное чтение
     * предпросмотра («Назад» сразу после клика) может вернуть в сессию прежний выбор.
     */
    touched: Readonly<Record<string, boolean>>;
    /** Выбрано во всём файле. */
    count: number;
    /** «Выбрать все» или «Снять»: до обновлённой страницы отметки экрана устарели — ни менять, ни запускать. */
    bulk: 'sending' | 'reloading' | null;
}

export const startSelection = (page: Plan): SelectionState => ({ page, touched: {}, count: page.selected_count, bulk: null });

/** Пришла другая страница: отметки того же плана остаются, другого — нет. */
export function withPage(state: SelectionState, page: Plan): SelectionState {
    if (state.page === page) {
        return state;
    }

    // Страница, прочитанная до ответа на массовое действие, блокировку не снимает.
    const bulk = state.bulk === 'sending' ? state.bulk : null;

    return { ...startSelection(page), touched: state.page.plan_id === page.plan_id ? state.touched : {}, bulk };
}

export const mark = (state: SelectionState, row: string, selected: boolean): SelectionState => ({ ...state, touched: { ...state.touched, [row]: selected } });

/** Сервер выполнил массовое действие: прежние отметки не действуют, ждём новую страницу. */
export const bulkDone = (state: SelectionState): SelectionState => ({ ...state, touched: {}, bulk: 'reloading' });

export const isMarked = (state: SelectionState, row: string): boolean => state.touched[row] ?? state.page.items.find((item) => item.row_id === row)?.selected ?? false;

/** Отметки для запуска: строки страницы и всё, что отмечали раньше. */
export function marksOf(state: SelectionState): Marks {
    const onPage = state.page.items.filter((item) => item.action === 'update_description').map((item) => item.row_id);
    const visible = [...new Set([...onPage, ...Object.keys(state.touched)])];

    return { plan_id: state.page.plan_id, visible, selected: visible.filter((row) => isMarked(state, row)) };
}
