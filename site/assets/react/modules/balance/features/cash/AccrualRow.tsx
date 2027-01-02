import { cn } from '@/react/shared/lib/cn';
import { FieldError } from '@/react/shared/ui/FieldError';
import { AccountCell } from '../common/AccountCell';
import { PAGES } from './cash.api';
import type { AccrualRule, CashAccount } from './cash.types';
import type { RuleEdits } from './rulesModel';
import { changedMeanwhile, valueOf } from './rulesModel';

export interface AccrualRowProps {
    onReload: () => void;
    rule: AccrualRule;
    accounts: readonly CashAccount[];
    edits: RuleEdits;
    error: string | undefined;
    disabled: boolean;
    /** Счёт или null — убрать. */
    onEdit: (value: string | null) => void;
}

/** Строка правила начисления: счёт расчётов площадки или статьи. */
export function AccrualRow({ onReload, rule, accounts, edits, error, disabled, onEdit }: AccrualRowProps): JSX.Element {
    const value = valueOf(rule, edits);
    const changed = rule.key in edits;
    const account = accounts.find(({ id }) => id === value) ?? null;
    const [text, tone] = changed ? ['Не сохранено', 'bg-blue-lt'] : value === null ? ['Без счёта', 'bg-yellow-lt'] : account === null ? ['Недоступно', 'bg-yellow-lt'] : ['Назначен', 'bg-secondary-lt'];

    return (
        <tr className={cn('vf-bk-row', changed && 'is-new')}>
            <td>
                <div>{rule.name}</div>
                {changedMeanwhile(rule, edits) && <div className="vf-bk-s is-bad">Пока вы меняли строку, сохранили другой счёт. Сохранение заменит его вашим выбором</div>}
            </td>
            <td className="vf-bk-r-acc">
                <AccountCell
                    accounts={accounts}
                    account={account}
                    placeholder={value === null ? undefined : 'Счёт недоступен'}
                    recommended={rule.suggested === null ? [] : [rule.suggested]}
                    label={rule.name}
                    disabled={disabled}
                    invalid={error !== undefined}
                    describedBy={error === undefined ? undefined : `rule-${rule.key}`}
                    create={{ href: PAGES.newAccount, onOpen: () => window.addEventListener('focus', onReload, { once: true }) }}
                    onSelect={onEdit}
                />
                {error !== undefined && <FieldError id={`rule-${rule.key}`} role="alert">{error}</FieldError>}
            </td>
            <td className="vf-bk-r-src"><span className={`badge vf-status ${tone}`}>{text}</span></td>
            <td className="vf-bk-r-act">
                {!disabled && value !== null && <button type="button" className="btn vf-ops-icon" aria-label={`Убрать счёт: ${rule.name}`} title="Убрать счёт" onClick={() => onEdit(null)}><i className="ti ti-x" aria-hidden="true" /></button>}
            </td>
        </tr>
    );
}
