import { creationKey } from '@/react/shared/lib/creationKey';
import { formatShort, parseMinor, toDecimal, withSymbol } from '../common/money';
import type { Direction, DocAccount, DocumentPageProps, Kind, SaveRequest } from './document.types';

export interface Line {
    /** Ключ строки на экране. */
    key: string;
    accountId: string;
    direction: Direction;
    /** Сумма, как ввёл пользователь. */
    sum: string;
}

export interface DocumentForm {
    kind: Kind;
    date: string;
    reason: string;
    lines: Line[];
}

/** Что нужно знать о книге, чтобы проверить форму. */
export interface Rules {
    accounts: ReadonlyMap<string, DocAccount>;
    today: string;
    startDate: string;
    closedMonths: ReadonlySet<string>;
    digits: number;
    symbol: string;
}

export const KINDS: Readonly<Record<Kind, string>> = { opening: 'Начальные остатки', operation: 'Операция', correction: 'Корректировка', reversal: 'Сторно' };
/** Виды, которые выбирают при создании. */
export const NEW_KINDS: readonly Kind[] = ['operation', 'correction'];
export const DIRECTIONS: readonly { id: Direction; label: string; icon: string }[] = [
    { id: 'increase', label: 'Увеличение', icon: 'ti-plus' },
    { id: 'decrease', label: 'Уменьшение', icon: 'ti-minus' },
];

export const rulesOf = ({ accounts, today, book, closedMonths }: DocumentPageProps, symbol: string): Rules => ({
    accounts: new Map(accounts.map((account) => [account.id, account])),
    today,
    startDate: book.startDate,
    closedMonths: new Set(closedMonths),
    digits: book.digits,
    symbol,
});

export const emptyLine = (): Line => ({ key: creationKey(), accountId: '', direction: 'increase', sum: '' });

/** Сохранённое состояние документа; у нового — пустая форма. */
export function storedForm({ document, today, book }: DocumentPageProps): DocumentForm {
    if (document !== null) {
        return {
            kind: document.kind,
            date: document.date,
            reason: document.reason,
            lines: document.lines.map((line) => ({ key: line.accountId, accountId: line.accountId, direction: line.direction, sum: formatShort(BigInt(line.amount), book.digits) })),
        };
    }

    return book.initialized
        ? { kind: 'operation', date: today, reason: '', lines: [emptyLine(), emptyLine()] }
        : { kind: 'opening', date: book.startDate, reason: '', lines: [] };
}

/** Дата начальных остатков всегда равна началу учёта: его могли перенести после сохранения черновика. */
export const initialForm = (props: DocumentPageProps): DocumentForm => {
    const stored = storedForm(props);

    return stored.kind === 'opening' ? { ...stored, date: props.book.startDate } : stored;
};

const isStarted = (line: Line): boolean => line.accountId !== '' || line.sum.trim() !== '';

const snapshot = (form: DocumentForm, digits: number): string => JSON.stringify([
    form.kind, form.date, form.reason, form.lines.filter(isStarted).map((line) => [line.accountId, line.direction, parseMinor(line.sum, digits)?.toString() ?? line.sum]),
]);

/** Пустые строки и вид записи суммы изменением не считаются. */
export const isChanged = (form: DocumentForm, saved: DocumentForm, digits: number): boolean => snapshot(form, digits) !== snapshot(saved, digits);

export function lineDelta(line: Line, digits: number): bigint | null {
    const minor = parseMinor(line.sum, digits);

    return minor === null ? null : line.direction === 'increase' ? minor : -minor;
}

export interface Balance {
    asset: bigint;
    passive: bigint;
    /** Актив − пассив. */
    difference: bigint;
    /** Начатые строки и те из них, где есть счёт и сумма. */
    started: Line[];
    filled: Line[];
}

export function balanceOf(form: DocumentForm, { accounts, digits }: Rules): Balance {
    const started = form.lines.filter(isStarted);
    const filled = started.filter((line) => accounts.has(line.accountId) && parseMinor(line.sum, digits) !== null);
    const side = (type: DocAccount['side']): bigint => filled
        .filter((line) => accounts.get(line.accountId)?.side === type)
        .reduce((total, line) => total + (lineDelta(line, digits) ?? 0n), 0n);
    const asset = side('asset');
    const passive = side('passive');

    return { asset, passive, difference: asset - passive, started, filled };
}

/** Остаток счёта сейчас; у начальных остатков база — ноль. */
export const balanceNow = (form: DocumentForm, account: DocAccount): bigint => (form.kind === 'opening' ? 0n : BigInt(account.balance));

export function balanceAfter(form: DocumentForm, line: Line, { accounts, digits }: Rules): bigint | null {
    const account = accounts.get(line.accountId);
    const delta = lineDelta(line, digits);

    return account === undefined || delta === null ? null : balanceNow(form, account) + delta;
}

/** Строки, после которых остаток уйдёт ниже нуля. Только предупреждение: решает сервер. */
export const negativeLines = (form: DocumentForm, rules: Rules): Line[] => form.lines.filter((line) => {
    const after = balanceAfter(form, line, rules);

    return after !== null && after < 0n && rules.accounts.get(line.accountId)?.allowNegative === false;
});

export interface Fill {
    line: Line;
    direction: Direction;
    sum: string;
}

/** Строка со счётом без суммы, которая закроет разницу. */
export function fillOf(form: DocumentForm, rules: Rules, lockedAccountId: string | null = null): Fill | null {
    const { difference } = balanceOf(form, rules);
    const line = form.lines.find((item) => item.accountId !== '' && item.sum.trim() === '' && item.accountId !== lockedAccountId);
    const account = line === undefined ? undefined : rules.accounts.get(line.accountId);
    if (line === undefined || account === undefined || difference === 0n) {
        return null;
    }
    const need = account.side === 'asset' ? -difference : difference;

    return { line, direction: need > 0n ? 'increase' : 'decrease', sum: formatShort(need < 0n ? -need : need, rules.digits) };
}

export const showDate = (iso: string): string => iso.split('-').reverse().join('.');

/** Первый день ближайшего открытого месяца после `month`, если он уже наступил. */
function nextOpen(month: string, { closedMonths, today }: Rules): string | null {
    let [year = 0, number = 0] = month.split('-').map(Number);
    let next = month;
    while (closedMonths.has(next)) {
        [year, number] = number === 12 ? [year + 1, 1] : [year, number + 1];
        next = `${year}-${String(number).padStart(2, '0')}`;
    }

    return `${next}-01` <= today ? `${next}-01` : null;
}

export function dateProblem(form: DocumentForm, rules: Rules): string | null {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(form.date)) {
        return 'Укажите дату.';
    }
    if (form.date > rules.today) {
        return form.kind === 'opening' ? 'Дата начала учёта ещё не наступила.' : 'Дата не может быть позже сегодняшней.';
    }
    if (form.date < rules.startDate) {
        return `Учёт начат ${showDate(rules.startDate)} — выберите дату не раньше.`;
    }
    if (rules.closedMonths.has(form.date.slice(0, 7))) {
        const open = nextOpen(form.date.slice(0, 7), rules);

        return `Период закрыт. Выберите дату в открытом периоде${open === null ? '' : ` — с ${showDate(open)}`}.`;
    }

    return null;
}

/** Что проверено: ничего, сохранение черновика или проведение. */
export type Attempt = 'none' | 'draft' | 'post';

export interface Errors {
    /** Пункты сводки над формой. */
    summary: string[];
    date: string | null;
    reason: string | null;
    lines: Record<string, { account?: string; sum?: string }>;
}

/** Мало ли заполненных счетов; у начальных остатков строк может не быть. */
const isShort = (form: DocumentForm, { filled }: Balance): boolean => form.kind !== 'opening' && filled.length < 2;

/** Ошибки, которые не дают отправить. Для черновика — только то, что сервер не сможет сохранить. */
export function errorsOf(form: DocumentForm, rules: Rules, attempt: Attempt): Errors {
    const balance = balanceOf(form, rules);
    const posting = attempt === 'post';
    const problem = dateProblem(form, rules);
    const date = posting || (problem !== null && form.date === '') ? problem : null;
    const reason = posting && form.reason.trim() === '' ? 'Укажите основание — без него документ не провести.' : null;
    const short = posting && isShort(form, balance);
    const lines: Errors['lines'] = {};
    form.lines.forEach((line) => {
        const required = attempt !== 'none' && (short || balance.started.includes(line));
        const wrong = parseMinor(line.sum, rules.digits) === null;
        const account = required && line.accountId === '' ? 'Выберите счёт.' : undefined;
        const sum = !wrong ? undefined
            : line.sum.trim() !== '' ? (rules.digits === 0 ? 'Целая сумма больше нуля.' : `Сумма больше нуля, знаков после запятой — не больше ${rules.digits}.`)
                : required ? 'Укажите сумму.' : undefined;
        if (account !== undefined || sum !== undefined) {
            lines[line.key] = { ...(account === undefined ? {} : { account }), ...(sum === undefined ? {} : { sum }) };
        }
    });
    const summary: string[] = [];
    if (attempt !== 'none') {
        if (date !== null) {
            summary.push(`Дата: ${date.charAt(0).toLowerCase()}${date.slice(1)}`);
        }
        if (reason !== null) {
            summary.push('Основание: не указано.');
        }
        if (short) {
            summary.push('Строки: заполните минимум два счёта.');
        } else if (balance.filled.length < balance.started.length) {
            summary.push('Строки: заполните счёт и сумму в каждой строке.');
        }
        if (posting && balance.difference !== 0n) {
            summary.push(`Актив и пассив не равны, разница ${differenceText(balance, rules)}.`);
        }
    }

    return { summary, date, reason, lines };
}

export const differenceText = ({ difference }: Balance, { digits, symbol }: Rules): string => withSymbol(formatShort(difference < 0n ? -difference : difference, digits), symbol);

export interface Check {
    state: 'ok' | 'bad' | 'idle';
    title: string;
    hint: string | null;
}

/** Карточка «Проверка»: правила проведения в порядке `BalanceLedgerService::postLocked`. */
export function checksOf(form: DocumentForm, rules: Rules, attempt: Attempt): Check[] {
    const balance = balanceOf(form, rules);
    const { started, filled, difference } = balance;
    const opening = form.kind === 'opening';
    const empty = opening && started.length === 0;
    const posting = attempt === 'post';
    const date = dateProblem(form, rules);
    const negative = negativeLines(form, rules);
    const complete = filled.length === started.length && (filled.length > 0 || empty);
    const check = (ok: boolean, bad: boolean, title: string, failed: string, hint: string | null): Check => ({ state: ok ? 'ok' : bad ? 'bad' : 'idle', title: !ok && bad ? failed : title, hint });

    return [
        check(date === null, true, opening ? 'Дата начала учёта' : 'Дата в открытом периоде', 'Дата не подходит', date),
        check(form.reason.trim() !== '', posting, 'Основание указано', 'Нет основания', form.reason.trim() === '' ? 'Напишите, на чём основан документ.' : null),
        opening
            ? check(empty || filled.length > 0, posting, 'Есть остатки по счетам', 'Мало счетов', empty ? 'Строк нет: учёт начнётся с нулевых остатков.' : null)
            : check(filled.length >= 2, posting, 'Не меньше двух счетов', 'Мало счетов', filled.length < 2 ? `Заполнено: ${filled.length} из 2.` : null),
        check(complete && difference === 0n, difference !== 0n, 'Актив и пассив равны', 'Актив и пассив не равны', empty ? null
            : filled.length === 0 ? 'Сравним, когда появятся суммы.'
                : difference !== 0n ? `Разница ${differenceText(balance, rules)}.`
                    : complete ? null : 'Заполните все начатые строки.'),
        check((filled.length > 0 || empty) && negative.length === 0, negative.length > 0, 'Остатки не уходят в минус', 'Остаток уходит в минус', negative.length === 0 ? null
            : negative.map((line) => `${rules.accounts.get(line.accountId)?.name ?? ''}: ${withSymbol(formatShort(balanceAfter(form, line, rules) ?? 0n, rules.digits), rules.symbol)}`).join('; ')),
    ];
}

export interface SaveOptions {
    requestKey: string;
    /** null — новый документ. */
    version: number | null;
    post: boolean;
    confirmZero: boolean;
}

/** Тело запроса: пустые строки не отправляются, суммы — точные десятичные строки. */
export const toRequest = (form: DocumentForm, digits: number, options: SaveOptions): SaveRequest => ({
    ...options,
    kind: form.kind as SaveRequest['kind'],
    date: form.date,
    reason: form.reason,
    lines: form.lines.filter(isStarted).map((line) => ({ accountId: line.accountId, direction: line.direction, amount: toDecimal(parseMinor(line.sum, digits) ?? 0n, digits) })),
});
