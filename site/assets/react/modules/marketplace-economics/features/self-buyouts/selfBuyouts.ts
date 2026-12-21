import type { SaveItem, SelfBuyout, SelfBuyoutListing, SelfBuyoutPreviewRow } from './self-buyouts.types';

/** Состояние списка в адресе страницы. */
export interface ListState {
    /** Пусто — период по умолчанию. */
    from: string;
    to: string;
    page: number;
}

export function readListState(search: string): ListState {
    const params = new URLSearchParams(search);
    const date = (key: string): string => {
        const value = params.get(key) ?? '';

        return /^\d{4}-\d{2}-\d{2}$/.test(value) ? value : '';
    };
    const page = Number.parseInt(params.get('page') ?? '', 10);

    return { from: date('from'), to: date('to'), page: Number.isFinite(page) && page > 0 ? page : 1 };
}

export function listSearch(state: ListState): string {
    const params = new URLSearchParams();
    if (state.from !== '') {
        params.set('from', state.from);
    }
    if (state.to !== '') {
        params.set('to', state.to);
    }
    if (state.page > 1) {
        params.set('page', String(state.page));
    }
    const query = params.toString();

    return query === '' ? '' : `?${query}`;
}

/** Рубли из поля ввода («1 500,5») в строку API («1500.50»); пусто — ноль; не сумма — null. */
export function parseRub(text: string): string | null {
    // \s в JS включает и неразрывный пробел
    const value = text.replace(/\s/g, '').replace(',', '.');
    if (value === '') {
        return '0.00';
    }
    const match = /^(\d{1,8})(?:\.(\d{1,2}))?$/.exec(value);
    if (match === null) {
        return null;
    }

    return `${String(Number(match[1]))}.${(match[2] ?? '').padEnd(2, '0')}`;
}

export interface FormValues {
    listing: SelfBuyoutListing | null;
    date: string;
    quantity: string;
    agentFee: string;
    goodsReturned: boolean;
}

export type FormErrors = Partial<Record<'listing' | 'date' | 'quantity' | 'agentFee', string>>;

export const MAX_QUANTITY = 100000;

/** Проверка формы до запроса: те же правила, что у сервера, с понятными подписями. */
export function validateForm(values: FormValues, today: string): { errors: FormErrors; item: SaveItem | null } {
    const errors: FormErrors = {};
    if (values.listing === null) {
        errors.listing = 'Выберите товар.';
    }
    if (!/^\d{4}-\d{2}-\d{2}$/.test(values.date)) {
        errors.date = 'Укажите дату.';
    } else if (values.date > today) {
        errors.date = 'Дата самовыкупа не может быть в будущем.';
    }
    const quantity = /^\d+$/.test(values.quantity.trim()) ? Number(values.quantity.trim()) : NaN;
    if (!Number.isInteger(quantity) || quantity < 1 || quantity > MAX_QUANTITY) {
        errors.quantity = `Целое число от 1 до ${MAX_QUANTITY}.`;
    }
    const fee = parseRub(values.agentFee);
    if (fee === null) {
        errors.agentFee = 'Сумма в рублях, например 1500 или 1500,50.';
    }
    if (Object.keys(errors).length > 0 || values.listing === null || fee === null) {
        return { errors, item: null };
    }

    return {
        errors,
        item: { listing_id: values.listing.id, date: values.date, quantity, agent_fee: fee, goods_returned: values.goodsReturned },
    };
}

/** Значения формы правки: товар и дата — ключ отметки, их не меняют. */
export function formFromRow(row: SelfBuyout): FormValues {
    return {
        listing: row.listing,
        date: row.date,
        quantity: String(row.quantity),
        agentFee: row.agent_fee === '0.00' ? '' : row.agent_fee.replace('.', ','),
        goodsReturned: row.goods_returned,
    };
}

/** Исправные строки предпросмотра — пакет на запись. */
export function importItems(rows: readonly SelfBuyoutPreviewRow[]): SaveItem[] {
    const items: SaveItem[] = [];
    for (const row of rows) {
        if (row.error === null && row.listing !== null && row.date !== null && row.quantity !== null) {
            items.push({ listing_id: row.listing.id, date: row.date, quantity: row.quantity, agent_fee: row.agent_fee ?? '0.00', goods_returned: row.goods_returned });
        }
    }

    return items;
}

/** Сколько отмеченных штук попало в экономику дня. */
export function matchedText(row: Pick<SelfBuyout, 'quantity' | 'matched_quantity' | 'pending' | 'day_counted'>): { text: string; warn: boolean } {
    if (!row.day_counted) {
        return { text: 'День ещё не посчитан', warn: false };
    }
    if (row.pending) {
        return { text: 'Пересчитывается', warn: false };
    }
    if (row.matched_quantity === 0) {
        return { text: 'Нет продаж в этот день', warn: true };
    }
    if (row.matched_quantity < row.quantity) {
        return { text: `Учтено ${row.matched_quantity} из ${row.quantity}: продаж меньше`, warn: true };
    }

    return { text: 'Учтено', warn: false };
}

/** Подпись товара: название, SKU и артикул, канал. */
export function listingTitle(listing: SelfBuyoutListing | null, channelLabels: Readonly<Record<string, string>>): { title: string; meta: string } {
    if (listing === null) {
        return { title: 'Товар удалён', meta: '' };
    }
    const meta = [channelLabels[listing.channel] ?? listing.channel, listing.sku, listing.supplier_sku, listing.size].filter((part): part is string => part !== null && part !== '');

    return { title: listing.title ?? listing.sku, meta: meta.join(' · ') };
}
