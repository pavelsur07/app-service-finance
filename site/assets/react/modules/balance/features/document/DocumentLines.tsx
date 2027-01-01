import { FieldError } from '@/react/shared/ui/FieldError';
import { cn } from '@/react/shared/lib/cn';
import { formatShort, parseMinor } from '../common/money';
import { AccountPicker } from '../common/AccountPicker';
import { BalanceBar } from './BalanceBar';
import { PAGES } from './document.api';
import { balanceAfter, balanceNow, balanceOf, DIRECTIONS, emptyLine, fillOf, negativeLines } from './documentForm';
import type { DocumentForm, Errors, Line, Rules } from './documentForm';
import type { DocAccount } from './document.types';

export interface DocumentLinesProps {
    form: DocumentForm;
    rules: Rules;
    accounts: readonly DocAccount[];
    errors: Errors['lines'];
    /** Счёт корректировки до остатка: его строку задаёт расчёт. */
    lockedAccountId: string | null;
    canCreate: boolean;
    /** Строка, у которой сразу открыт выбор счёта. */
    justAdded: string | null;
    /** Правка от последнего состояния: две подряд не затирают друг друга. */
    onChange: (update: (lines: Line[]) => Line[]) => void;
    onAdd: (line: Line) => void;
    onCreate: () => void;
}

export const sideName = (side: DocAccount['side']): string => (side === 'asset' ? 'Актив' : 'Пассив');

/** Карточка «Изменения по счетам»: строки, остаток после проведения и равенство сторон. */
export function DocumentLines({ form, rules, accounts, errors, lockedAccountId, canCreate, justAdded, onChange, onAdd, onCreate }: DocumentLinesProps): JSX.Element {
    const { digits, symbol } = rules;
    const opening = form.kind === 'opening';
    const negative = negativeLines(form, rules);
    const fill = fillOf(form, rules, lockedAccountId);
    const patch = (key: string, next: Partial<Line>): void => onChange((lines) => lines.map((line) => (line.key === key ? { ...line, ...next } : line)));

    return (
        <section className="card vf-docform-section vf-bd-lines">
            <div className="card-header">
                <div>
                    <h2 className="card-title">Изменения по счетам</h2>
                    <div className="vf-bd-lead">{opening ? 'Перечислите остатки на начало учёта.' : 'Что изменилось в активе и пассиве. Каждый счёт — один раз.'}</div>
                </div>
            </div>
            {form.lines.length === 0 ? (
                <div className="vf-bd-empty">{opening ? 'Строк нет. Если на начало учёта остатков не было, документ можно провести пустым.' : 'Добавьте минимум два счёта.'}</div>
            ) : (
                <table className="table card-table vf-bd-table vf-bd-edit">
                    <thead>
                        <tr><th>Счёт</th><th>Изменение</th><th className="text-end">Сумма, {symbol}</th><th className="text-end">Остаток станет, {symbol}</th><th><span className="visually-hidden">Удалить</span></th></tr>
                    </thead>
                    <tbody>
                        {form.lines.map((line, index) => {
                            const account = rules.accounts.get(line.accountId) ?? null;
                            const locked = lockedAccountId !== null && line.accountId === lockedAccountId;
                            const label = `строка ${index + 1}`;
                            const error = errors[line.key];
                            const after = balanceAfter(form, line, rules);
                            const bad = negative.includes(line);

                            return (
                                <tr key={line.key}>
                                    <td className="vf-bd-c-acc">
                                        {locked ? <div className="vf-bd-static">{account?.name}<i className="ti ti-lock" aria-hidden="true" /></div> : (
                                            <AccountPicker
                                                accounts={accounts}
                                                account={account}
                                                taken={new Set(form.lines.filter((item) => item.key !== line.key).map((item) => item.accountId))}
                                                label={label}
                                                invalid={error?.account !== undefined}
                                                describedBy={error?.account === undefined ? undefined : `line-${line.key}-account`}
                                                balance={opening ? undefined : { digits, symbol }}
                                                autoOpen={line.key === justAdded}
                                                onSelect={(accountId) => patch(line.key, { accountId })}
                                                create={canCreate ? { href: PAGES.newAccount, onOpen: onCreate } : undefined}
                                            />
                                        )}
                                        {account !== null && <div className="vf-bd-sub"><span className="vf-bd-side">{sideName(account.side)}</span> · {account.article} · {account.code}</div>}
                                        {account?.archived === true && <div className="vf-bd-warn">Счёт в архиве: с ним документ не провести.</div>}
                                        {error?.account !== undefined && <FieldError id={`line-${line.key}-account`}>{error.account}</FieldError>}
                                    </td>
                                    <td className="vf-bd-c-dir">
                                        <div className="vf-seg vf-bd-dir" role="group" aria-label={`Изменение, ${label}`}>
                                            {DIRECTIONS.map((item) => <button key={item.id} type="button" className={item.id === line.direction ? 'active' : undefined} aria-pressed={item.id === line.direction} disabled={locked} onClick={() => patch(line.key, { direction: item.id })}>{item.label}</button>)}
                                        </div>
                                    </td>
                                    <td className="vf-bd-c-sum">
                                        <input
                                            type="text"
                                            inputMode="decimal"
                                            autoComplete="off"
                                            className={cn('form-control vf-bd-num', error?.sum !== undefined && 'is-invalid')}
                                            aria-label={`Сумма, ${label}`}
                                            aria-invalid={error?.sum !== undefined}
                                            aria-describedby={error?.sum === undefined ? undefined : `line-${line.key}-sum`}
                                            placeholder="0"
                                            value={line.sum}
                                            disabled={locked}
                                            onChange={(event) => patch(line.key, { sum: event.target.value })}
                                            onBlur={() => {
                                                const minor = parseMinor(line.sum, digits);
                                                if (minor !== null && formatShort(minor, digits) !== line.sum) {
                                                    patch(line.key, { sum: formatShort(minor, digits) });
                                                }
                                            }}
                                        />
                                        {error?.sum !== undefined && <FieldError id={`line-${line.key}-sum`}>{error.sum}</FieldError>}
                                    </td>
                                    <td className="vf-bd-c-bal">
                                        {account !== null && (
                                            <>
                                                <div className={cn('vf-bd-after', bad && 'is-bad')}><span className="vf-bd-mob">Остаток станет </span>{after === null ? '—' : formatShort(after, digits)}</div>
                                                <div className="vf-bd-now">сейчас {formatShort(balanceNow(form, account), digits)}</div>
                                                {bad && <div className="vf-bd-now"><b className="text-danger">уйдёт в минус</b></div>}
                                            </>
                                        )}
                                    </td>
                                    <td className="vf-bd-c-del">
                                        {!locked && <button type="button" className="btn vf-ops-icon" aria-label={`Удалить строку ${index + 1}`} title="Удалить строку" onClick={() => onChange((lines) => lines.filter((item) => item.key !== line.key))}><i className="ti ti-trash" aria-hidden="true" /></button>}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            )}
            <div className="vf-bd-add"><button type="button" className="btn btn-sm" onClick={() => onAdd(emptyLine())}><i className="ti ti-plus me-1" aria-hidden="true" />Добавить счёт</button></div>
            <BalanceBar balance={balanceOf(form, rules)} rules={rules} withDifference>
                {fill !== null && <button type="button" className="btn btn-sm" onClick={() => patch(fill.line.key, { direction: fill.direction, sum: fill.sum })}>Подставить разницу: {rules.accounts.get(fill.line.accountId)?.name}</button>}
            </BalanceBar>
        </section>
    );
}
