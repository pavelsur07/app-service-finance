import { FieldError } from '@/react/shared/ui/FieldError';
import { cn } from '@/react/shared/lib/cn';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { AccountCell } from '../common/AccountCell';
import { PAGES } from './cash.api';
import type { CashRule, CashRules } from './cash.types';
import { number } from './reviewModel';
import type { RuleEdits } from './rulesModel';
import { accountsFor, changedMeanwhile, CREATE, valueOf } from './rulesModel';

export interface RuleRowProps {
    onReload: () => void;
    rule: CashRule;
    rules: CashRules;
    edits: RuleEdits;
    error: string | undefined;
    /** Идёт сохранение. */
    disabled: boolean;
    /** Счёт, `create` или null — убрать. */
    onEdit: (value: string | null) => void;
    onException: () => void;
}

const UNAVAILABLE: Record<NonNullable<CashRule['unavailable']>, string> = {
    account: 'Счёт баланса недоступен: выберите другой или уберите',
    category: 'Статья ДДС недоступна: правило не действует для новых операций, его можно убрать',
    party: 'Контрагент недоступен: исключение можно удалить',
    money: 'Счёт ДДС отключён: связь можно убрать',
};

function badge(rule: CashRule, value: string | null, changed: boolean): [string, string] {
    if (changed) {
        return ['Не сохранено', 'bg-blue-lt'];
    }
    if (rule.unavailable !== null) {
        return ['Недоступно', 'bg-yellow-lt'];
    }

    return value === null ? ['Без счёта', 'bg-yellow-lt'] : [rule.origin === 'preset' ? 'По шаблону' : 'Вручную', 'bg-secondary-lt'];
}

/** Строка «Правил»: счёт меняется на месте, остальное — в меню. */
export function RuleRow({ onReload, rule, rules, edits, error, disabled, onEdit, onException }: RuleRowProps): JSX.Element {
    const value = valueOf(rule, edits);
    const changed = rule.key in edits;
    const exception = rule.parent !== null;
    const category = rule.section !== 'money' && !exception;
    const account = rules.accounts.find(({ id }) => id === value) ?? null;
    // Для отключённой статьи или контрагента сервер новый счёт не примет: только убрать.
    const locked = rule.unavailable === 'category' || rule.unavailable === 'party';
    const [text, tone] = badge(rule, value, changed);
    const removed = changed && value === null;
    const saved = rules.accounts.find(({ id }) => id === rule.accountId)?.name;
    const notes = [exception && 'Исключение для контрагента', rule.unavailable !== null && !changed && UNAVAILABLE[rule.unavailable], removed && (exception ? 'Исключение будет удалено' : 'Счёт будет убран')].filter((note): note is string => typeof note === 'string');

    return (
        <tr className={cn('vf-bk-row', exception && 'vf-bk-ex', changed && 'is-new')}>
            <td>
                <div>{rule.name}</div>
                {notes.map((note) => <div key={note} className="vf-bk-s">{note}</div>)}
                {changedMeanwhile(rule, edits) && <div className="vf-bk-s is-bad">Пока вы меняли строку, сохранили другое: {rule.accountId === null ? 'счёт убран' : `«${saved ?? 'счёт недоступен'}»`}. Сохранение заменит его вашим выбором</div>}
                {category && rule.marketplaces && !locked && <div className="vf-bk-s">Для выплат Wildberries и Ozon добавьте исключение. <button type="button" className="vf-bk-link" onClick={onException}>Добавить исключение</button></div>}
            </td>
            <td className="vf-bk-r-acc">
                {locked ? <span>{account?.name ?? (value === null ? 'Без счёта' : 'Счёт недоступен')}</span> : (
                    <AccountCell
                        accounts={accountsFor(rule, rules.rows, rules.accounts, edits)}
                        account={account}
                        placeholder={value === CREATE ? `Новый счёт «${rule.name}»` : value === null ? undefined : 'Счёт недоступен'}
                        recommended={rule.suggested === null ? rule.options : [rule.suggested, ...rule.options]}
                        actions={rule.create ? [{ label: `Создать счёт «${rule.name}» и связать`, run: () => onEdit(CREATE) }] : []}
                        label={rule.name}
                        disabled={disabled}
                        invalid={error !== undefined}
                        describedBy={error === undefined ? undefined : `rule-${rule.key}`}
                        create={rule.section === 'money' ? undefined : { href: PAGES.newAccount, onOpen: () => window.addEventListener('focus', onReload, { once: true }) }}
                        onSelect={onEdit}
                    />
                )}
                {error !== undefined && <FieldError id={`rule-${rule.key}`} role="alert">{error}</FieldError>}
                {rule.hint && value === null && <span className="vf-bk-hint">Совпадение по названию, проверьте смысл</span>}
            </td>
            <td className="vf-bk-r-src"><span className={`badge vf-status ${tone}`}>{text}</span></td>
            <td className="vf-bk-r-n vf-num">{number(rule.operations)}</td>
            <td className="vf-bk-r-act vf-dl-act">
                {!disabled && (changed || value !== null || (category && !locked)) && (
                    <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn vf-ops-icon vf-dl-more" ariaLabel={`Действия: ${rule.name}`}>
                        {(close) => (
                            <>
                                {category && !locked && <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onException(); }}><i className="ti ti-user-plus me-2" aria-hidden="true" />Добавить исключение…</button>}
                                {value !== null && <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onEdit(null); }}><i className={`ti ${exception ? 'ti-trash' : 'ti-x'} me-2`} aria-hidden="true" />{exception ? 'Удалить исключение' : 'Убрать счёт'}</button>}
                                {changed && <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onEdit(rule.accountId); }}><i className="ti ti-arrow-back-up me-2" aria-hidden="true" />Вернуть сохранённое</button>}
                            </>
                        )}
                    </DropdownMenu>
                )}
            </td>
        </tr>
    );
}
