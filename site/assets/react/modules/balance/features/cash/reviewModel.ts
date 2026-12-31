import { formatDecimal } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { formatMinor, sum, withSymbol } from '../common/money';
import type { ActiveRule, CashAccount, CashGroup, CashPart, Money, Scope } from './cash.types';

/** Выбор владельца в группе; чего нет — по умолчанию. */
export interface Choice {
    accountId?: string;
    scope?: Scope;
    /** Снятые операции. */
    off?: readonly string[];
}

export const number = (n: number): string => formatDecimal(String(n), 0);
export const operationsText = (n: number): string => `${number(n)} ${pluralRu(n, ['операция', 'операции', 'операций'])}`;
export const amountText = (minor: string | bigint, { digits, symbol }: Money): string => withSymbol(formatMinor(BigInt(minor), digits), symbol);

/** Заранее выбран только счёт, который предложил сервер. */
export const chosenAccount = (group: Pick<CashGroup, 'suggested'>, choice: Choice): string | null => choice.accountId ?? group.suggested;

/** Кому можно назначить: без статьи — только операциям, счёт площадки — не всей статье. */
export function scopesOf(row: Pick<CashGroup, 'categoryId' | 'partyId'>, account: CashAccount | null): Scope[] {
    const scopes: Scope[] = ['operation'];
    if (row.categoryId !== null) {
        if (row.partyId !== null) {
            scopes.push('party');
        }
        if (account?.marketplace !== true) {
            scopes.push('category');
        }
    }

    return scopes;
}

/** Недоступное назначение заменяют на его же уровне: более точное сломанное правило перекрыло бы новое. */
export function scopeOf(group: Pick<CashGroup, 'categoryId' | 'partyId' | 'broken'>, choice: Choice, account: CashAccount | null): Scope {
    const wanted = choice.scope ?? group.broken ?? 'operation';

    return scopesOf(group, account).find((scope) => scope === wanted) ?? 'operation';
}

export const selectedOf = (group: CashGroup, choice: Choice): CashGroup['operations'] => group.operations.filter(({ id }) => choice.off?.includes(id) !== true);

export function scopeLabel(group: CashGroup, scope: Scope, selected: number): string {
    if (scope === 'party') {
        return 'Контрагент и статья, включая новые';
    }
    if (scope === 'category') {
        return `Вся статья: ${number(group.articleCount)} и новые`;
    }

    return group.count === 1 ? 'Только эта операция' : `Только эти операции: ${number(selected)}`;
}

/** Что создаст назначение и кого ещё затронет. */
export function scopeHint(group: CashGroup, scope: Scope, account: CashAccount | null, money: Money): string {
    if (scope === 'party') {
        return 'Создаст исключение для контрагента';
    }
    if (scope === 'category') {
        const others = group.articleCount - group.count;

        return others === 0
            ? 'Создаст правило для статьи'
            : `Создаст правило для статьи. Затронет ещё ${operationsText(others)} других контрагентов на ${amountText(BigInt(group.articleAmount) - BigInt(group.amount), money)}`;
    }

    return account?.marketplace === true && group.categoryId !== null ? 'Правило не создаётся. Для выплат площадок правило на всю статью недоступно' : 'Правило не создаётся';
}

interface RuleTarget {
    inflow: boolean;
    categoryId: string | null;
    partyId: string | null;
}

/** Правило того же уровня уже действует: новое назначение заменит его у всех, не только у операций без счёта. */
export function replaceText({ inflow, categoryId, partyId }: RuleTarget, scope: Scope, account: CashAccount | null, rules: readonly ActiveRule[], accounts: readonly CashAccount[], money: Money): string | null {
    const suffix = `${inflow ? 'in' : 'out'}:${categoryId ?? ''}`;
    const key = scope === 'category' ? `category:${suffix}` : `party:${partyId ?? ''}:${suffix}`;
    const rule = scope === 'operation' ? undefined : rules.find((item) => item.key === key);
    if (rule === undefined || account === null || account.id === rule.accountId) {
        return null;
    }
    const used = rule.operations === 0 ? '' : ` Сейчас по нему идут ${operationsText(rule.operations)} на ${amountText(rule.amount, money)}, их документы «Сверка» предложит заменить.`;

    return `Заменит действующее правило: счёт «${accounts.find(({ id }) => id === rule.accountId)?.name ?? ''}».${used}`;
}

/** Сумма, на которую изменится счёт при выбранном охвате. */
export function affectedAmount(group: CashGroup, scope: Scope, choice: Choice): bigint {
    return scope === 'category' ? BigInt(group.articleAmount) : scope === 'party' ? BigInt(group.amount) : sum(selectedOf(group, choice).map(({ amount }) => BigInt(amount)));
}

/** Как `CashPostingLines`: расход увеличивает актив и уменьшает пассив, поступление — наоборот. */
export const effectText = (inflow: boolean, account: CashAccount, amount: bigint, money: Money): string =>
    `Остаток ${(account.side === 'asset') === inflow ? 'уменьшится' : 'вырастет'} на ${amountText(amount, money)}`;

const VARIANTS: Readonly<Record<number, string>> = { 2: 'два счёта', 3: 'три счёта', 4: 'четыре счёта' };

/** Подсказка под пустым полем; единственный вариант показывает кнопка. */
export function optionsText(row: Pick<CashPart, 'options'>): string | null {
    const count = row.options.length;

    return count === 0 ? 'В шаблоне счёта нет' : count === 1 ? null : `По шаблону подходят ${VARIANTS[count] ?? `${count} ${pluralRu(count, ['счёт', 'счёта', 'счетов'])}`} — выберите`;
}

/** Итог назначения без обещаний: в очереди только то, что поставил сервер. */
export function assignedText(account: string, { enabled, queued, past }: { enabled: boolean; queued: number; past: number }): string {
    const total = queued + past;
    const parts = [total === 0 ? `Назначен счёт «${account}».` : `${operationsText(total)}: назначен счёт «${account}».`];
    if (!enabled) {
        parts.push('Проведём после включения автопроведения: прошлые операции передайте в «Сверке».');
    } else {
        if (queued > 0) {
            parts.push(`В очереди: ${number(queued)}.`);
        }
        if (past > 0) {
            parts.push(`Прошлых операций: ${number(past)} — передайте их в «Сверке».`);
        }
    }

    return parts.join(' ');
}
