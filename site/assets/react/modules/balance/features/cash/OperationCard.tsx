import { useState } from 'react';
import { currencySymbol } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { useResource } from '@/react/shared/lib/useResource';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { AccountPicker } from '../common/AccountPicker';
import { AccountHint } from './AccountHint';
import { operationUrl, PAGES } from './cash.api';
import type { ActiveRule, AssignRequest, CashGroup, CashAccount, CashOperation, CashPart, Money, Scope } from './cash.types';
import { amountText, effectText, operationsText, replaceText, scopesOf } from './reviewModel';

export interface OperationCardProps {
    id: string;
    accounts: readonly CashAccount[];
    rules: readonly ActiveRule[];
    /** Группы «Разбора»: сколько операций статьи ждут счёта. */
    groups: readonly CashGroup[];
    money: Money;
    /** Запись; `false` — не сохранено, причина уже показана. */
    onAssign: (request: Omit<AssignRequest, 'revision'>, account: CashAccount | null) => Promise<boolean>;
    onClose: () => void;
}

/** Одна операция ДДС (`?source=`) над списком «Разбора». */
export function OperationCard({ id, accounts, rules, groups, money, onAssign, onClose }: OperationCardProps): JSX.Element {
    const resource = useResource<CashOperation>(operationUrl(id));
    // Перечитываем и после отказа: при 409 карточка показывает уже новые данные, выбор остаётся.
    const save = async (part: CashPart, scope: Scope, account: CashAccount | null): Promise<boolean> => {
        const operation = resource.data;
        if (operation === null) {
            return false;
        }
        const saved = await onAssign({ scope, inflow: operation.inflow, categoryId: part.categoryId, partyId: operation.partyId, sourceIds: [operation.id], accountId: account?.id ?? null }, account);
        resource.reload();

        return saved;
    };

    return (
        <section className="vf-bk-one" aria-label="Одна операция">
            <LoadState resource={resource} resetHref={PAGES.cash} notFound={{ href: PAGES.cash, label: 'Все операции' }} skeleton={<BlockSkeleton label="Загружаю операцию" />}>
                {(operation) => <Content operation={operation} accounts={accounts} rules={rules} groups={groups} money={money} onSave={save} onClose={onClose} />}
            </LoadState>
        </section>
    );
}

interface ContentProps extends Pick<OperationCardProps, 'accounts' | 'rules' | 'groups' | 'money' | 'onClose'> {
    operation: CashOperation;
    onSave: (part: CashPart, scope: Scope, account: CashAccount | null) => Promise<boolean>;
}

function Content({ operation, accounts, rules, groups, money, onSave, onClose }: ContentProps): JSX.Element {
    const own: Money = { digits: operation.digits, symbol: currencySymbol(operation.currency) };
    const transfer = operation.target !== null;

    return (
        <>
            <div className="vf-bk-one__head">
                <div>
                    <div className="vf-bk-t">{transfer ? 'Перевод' : operation.inflow ? 'Поступление' : 'Расход'} · {formatDateRu(operation.date)} · {transfer ? '' : operation.inflow ? '+' : '−'}{amountText(operation.amount, own)}</div>
                    <div className="vf-bk-s">{[transfer ? `${operation.account} → ${operation.target}` : operation.account, operation.party, operation.description].filter(Boolean).join(' · ')}</div>
                    <div className="vf-bk-s">Состояние: <b>{operation.status}</b></div>
                </div>
                <div className="btn-list">
                    <a className="btn btn-sm" href={PAGES.transaction(operation.transactionId)}>Операция ДДС</a>
                    {operation.targetTransactionId !== null && <a className="btn btn-sm" href={PAGES.transaction(operation.targetTransactionId)}>Зачисление</a>}
                    {operation.documentId !== null && <a className="btn btn-sm" href={PAGES.document(operation.documentId)}>Документ баланса</a>}
                    <button type="button" className="btn btn-sm" onClick={onClose}>Все операции</button>
                </div>
            </div>
            {operation.lines.map((line, index) => <div key={index} className="vf-bk-s">{line.account} · {line.direction === 'increase' ? '+' : '−'}{amountText(line.amount, money)}</div>)}
            {operation.documentId !== null && operation.editable && <div className="vf-bk-s">Документ не изменится сам, замену предложит «Сверка».</div>}
            {operation.editable && operation.parts.map((part, index) => <Part key={index} operation={operation} part={part} accounts={accounts} rules={rules} groups={groups} money={money} onSave={onSave} />)}
        </>
    );
}

const LEVELS: Record<Scope, string> = { operation: 'Назначен этой операции', party: 'По исключению для контрагента', category: 'По правилу статьи' };
const SCOPES: Record<Scope, string> = { operation: 'Только эта операция', party: 'Контрагент и статья, включая новые', category: 'Вся статья, включая новые' };

function Part({ operation, part, accounts, rules, groups, money, onSave }: Omit<ContentProps, 'onClose'> & { part: CashPart }): JSX.Element {
    const [picked, setPicked] = useState<string | null>(null);
    const [wanted, setWanted] = useState<Scope>(part.broken && part.level !== null ? part.level : 'operation');
    const [busy, setBusy] = useState(false);
    const account = accounts.find(({ id }) => id === (picked ?? part.accountId ?? part.suggested)) ?? null;
    const row = { categoryId: part.categoryId, partyId: operation.partyId };
    const scope = scopesOf(row, account).find((item) => item === wanted) ?? 'operation';
    const replaced = replaceText({ ...row, inflow: operation.inflow }, scope, account, rules, accounts, money);
    const waiting = groups.find((group) => group.inflow === operation.inflow && group.categoryId === part.categoryId);
    const save = (level: Scope, target: CashAccount | null): void => {
        setBusy(true);
        void onSave(part, level, target).then((saved) => {
            setBusy(false);
            if (saved) {
                setPicked(null);
            }
        });
    };
    const label = part.category ?? 'Без статьи';

    return (
        <div className="vf-bk-one__part">
            <div>
                <div className="vf-bk-t">{label}</div>
                <div className="vf-bk-s">{amountText(part.amount, money)}</div>
                {part.level !== null && !part.broken && <div className="vf-bk-s">{LEVELS[part.level]}</div>}
                {part.categoryId === null && <div className="vf-bk-s"><a href={PAGES.transaction(operation.id)}>Укажите статью в ДДС</a>, чтобы создать правило</div>}
            </div>
            <div>
                <AccountPicker accounts={accounts} account={account} recommended={part.options} label={label} onSelect={setPicked} />
                <AccountHint row={part} account={account} accounts={accounts} onPick={setPicked} />
                {account !== null && <span className="vf-bk-hint">{effectText(operation.inflow, account, BigInt(part.amount), money)}</span>}
            </div>
            <div>
                <select className="form-select" aria-label={`Для чего действует: ${label}`} value={scope} onChange={(event) => setWanted(event.target.value as Scope)}>
                    {scopesOf(row, account).map((item) => <option key={item} value={item}>{SCOPES[item]}</option>)}
                </select>
                {scope === 'category' && waiting !== undefined && <span className="vf-bk-hint">Без счёта по этой статье: {operationsText(waiting.articleCount)} на {amountText(waiting.articleAmount, money)}</span>}
                {replaced !== null && <span className="vf-bk-hint is-bad">{replaced}</span>}
                {part.level === 'operation' && scope !== 'operation' && !part.broken && <span className="vf-bk-hint is-bad">Сначала уберите назначение операции: оно важнее правила</span>}
            </div>
            <div className="btn-list">
                <button type="button" className="btn btn-primary" disabled={busy || account === null || (account.id === part.accountId && scope === part.level)} onClick={() => save(scope, account)}>Назначить</button>
                {part.level === 'operation' && <button type="button" className="btn" disabled={busy} onClick={() => save('operation', null)}>Убрать назначение</button>}
            </div>
        </div>
    );
}
