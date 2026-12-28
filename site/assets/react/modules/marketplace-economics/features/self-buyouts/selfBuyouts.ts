import { formatDecimal } from '@/react/shared/format/amount';
import type { SaveItem, SelfBuyout, SelfBuyoutHint, SelfBuyoutHistory, SelfBuyoutListing, SelfBuyoutPreviewRow, SelfBuyoutPurpose, SelfBuyoutSale } from './self-buyouts.types';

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
    /** Изменяемая отметка; null — новая. */
    id: string | null;
    listing: SelfBuyoutListing | null;
    date: string;
    quantity: string;
    agentFee: string;
    /** Цена продавца за штуку; пусто — средняя дня. */
    salePrice: string;
    purpose: SelfBuyoutPurpose;
}

/** Зачем выкупали: только «Продвижение» входит в продвижение, ДРР и CAC отчётов. */
export const PURPOSES: Readonly<Record<SelfBuyoutPurpose, string>> = { promotion: 'Продвижение', goods_return: 'Возврат товара' };

export type FormErrors = Partial<Record<'listing' | 'date' | 'quantity' | 'agentFee' | 'salePrice', string>>;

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
    const price = parseRub(values.salePrice);
    const hasPrice = values.salePrice.trim() !== '';
    if (hasPrice && (price === null || price === '0.00')) {
        errors.salePrice = 'Рубли больше нуля, например 390 или 390,50.';
    }
    if (Object.keys(errors).length > 0 || values.listing === null || fee === null) {
        return { errors, item: null };
    }

    return {
        errors,
        item: {
            listing_id: values.listing.id,
            date: values.date,
            quantity,
            agent_fee: fee,
            sale_price: hasPrice ? price : null,
            purpose: values.purpose,
            ...(values.id === null ? {} : { id: values.id }),
        },
    };
}

/** Значения формы правки: товар и дата — ключ отметки, их не меняют. */
export function formFromRow(row: SelfBuyout): FormValues {
    return {
        id: row.id,
        listing: row.listing,
        date: row.date,
        quantity: String(row.quantity),
        agentFee: row.agent_fee === '0.00' ? '' : row.agent_fee.replace('.', ','),
        salePrice: row.sale_price === null ? '' : priceInput(row.sale_price),
        purpose: row.purpose,
    };
}

/** Форма новой отметки из подсказки: остаётся проверить и сохранить. */
export function formFromHint(hint: SelfBuyoutHint): FormValues {
    return { id: null, listing: hint.listing, date: hint.date, quantity: String(hint.quantity), agentFee: '', salePrice: priceInput(hint.price), purpose: 'promotion' };
}

/** Цена API («390.00») в поле ввода («390», «390,50»). */
export function priceInput(price: string): string {
    return price.replace(/\.00$/, '').replace('.', ',');
}

/** Подсказка под ценой: что будет с отметкой при такой цене и продажах дня; продажи не загружены — null. */
export function priceHint(sales: readonly SelfBuyoutSale[] | null, input: string): { text: string; warn: boolean } {
    const plain = { text: 'Цена продавца, до скидки маркетплейса. Без неё берётся средняя цена дня.', warn: false };
    if (sales === null) {
        return plain;
    }
    if (sales.length === 0) {
        return { text: 'Продаж товара за этот день в данных пока нет: цену можно ввести вручную.', warn: false };
    }
    if (input.trim() === '') {
        return sales.length === 1 ? plain : { text: 'В этот день товар продавали по разным ценам. Выберите цену самовыкупа, иначе возьмём среднюю.', warn: true };
    }
    const price = parseRub(input);
    if (price !== null && !sales.some((sale) => sale.price === price)) {
        return { text: 'Продажи по такой цене в этот день нет: самовыкуп не будет учтён.', warn: true };
    }

    return plain;
}

/** Исправные строки предпросмотра — пакет на запись. */
export function importItems(rows: readonly SelfBuyoutPreviewRow[]): SaveItem[] {
    const items: SaveItem[] = [];
    for (const row of rows) {
        if (row.error === null && row.listing !== null && row.date !== null && row.quantity !== null) {
            items.push({ listing_id: row.listing.id, date: row.date, quantity: row.quantity, agent_fee: row.agent_fee ?? '0.00', sale_price: row.sale_price, purpose: row.purpose });
        }
    }

    return items;
}

/** Сколько отмеченных штук попало в экономику дня. */
export function matchedText(row: Pick<SelfBuyout, 'quantity' | 'matched_quantity' | 'pending' | 'day_counted' | 'sale_price' | 'sold_quantity' | 'averaged'>): { text: string; warn: boolean } {
    if (!row.day_counted) {
        return { text: 'День ещё не посчитан', warn: false };
    }
    if (row.pending) {
        return { text: 'Пересчитывается', warn: false };
    }
    if (row.matched_quantity === 0) {
        return { text: row.sold_quantity === 0 ? 'Нет продаж в этот день' : row.sale_price === null ? 'Продажи дня учтены другой отметкой' : 'Продажа по этой цене не найдена или учтена другой отметкой', warn: true };
    }
    if (row.matched_quantity < row.quantity) {
        return { text: `Учтено ${row.matched_quantity} из ${row.quantity}: продаж меньше`, warn: true };
    }

    if (row.averaged) {
        return { text: 'Учтено, цена усреднена: уточните', warn: true };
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

const ACTIONS: Readonly<Record<SelfBuyoutHistory['action'], string>> = { create: 'Добавлена', update: 'Изменена', delete: 'Удалена' };

/** Действие записи журнала по-русски. */
export function historyAction(entry: Pick<SelfBuyoutHistory, 'action'>): string {
    return ACTIONS[entry.action];
}

/**
 * Что изменилось, одной строкой: у добавления — новое значение, у удаления — прежнее, у изменения — «было → стало»
 * только по изменившимся полям. «Товар вернулся» подразумевается, поэтому «да» у добавления и удаления не пишем.
 */
export function historyChanges(entry: Pick<SelfBuyoutHistory, 'action' | 'quantity' | 'agent_fee' | 'goods_returned' | 'sale_price' | 'purpose'>): string {
    const rub = (value: string | null | undefined): string => (value === null || value === undefined ? '—' : `${formatDecimal(value, 2)} ₽`);
    const yes = (value: boolean | null | undefined): string => (value === null || value === undefined ? '—' : value ? 'да' : 'нет');
    const purpose = (value: SelfBuyoutPurpose | null | undefined): string => (value === null || value === undefined ? '—' : PURPOSES[value]);
    const qty = (value: number | null | undefined): string => (value === null || value === undefined ? '—' : `${value} шт.`);
    const fields: Array<[string, string, string] | null> = [
        entry.quantity === null ? null : ['Штук', qty(entry.quantity.before), qty(entry.quantity.after)],
        entry.sale_price === null ? null : ['Цена продажи', rub(entry.sale_price.before), rub(entry.sale_price.after)],
        entry.purpose === null ? null : ['Цель', purpose(entry.purpose.before), purpose(entry.purpose.after)],
        entry.agent_fee === null ? null : ['Вознаграждение', rub(entry.agent_fee.before), rub(entry.agent_fee.after)],
        entry.goods_returned === null || (entry.action !== 'update' && (entry.goods_returned.after ?? entry.goods_returned.before) !== false) ? null : ['Товар вернулся', yes(entry.goods_returned.before), yes(entry.goods_returned.after)],
    ];
    const present = fields.filter((field): field is [string, string, string] => field !== null);
    if (entry.action === 'update') {
        return present.map(([label, before, after]) => `${label}: ${before} → ${after}`).join('; ');
    }

    return present.map(([label, before, after]) => `${label}: ${entry.action === 'delete' ? before : after}`).join('; ');
}
