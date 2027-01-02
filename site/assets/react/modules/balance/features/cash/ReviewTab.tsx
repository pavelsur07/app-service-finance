import type { CashAccount, CashGroup, CashView, Money, Scope } from './cash.types';
import { PAGES } from './cash.api';
import { ReviewGroup } from './ReviewGroup';
import type { Choice } from './reviewModel';
import { number, operationsText } from './reviewModel';

export interface ReviewTabProps {
    onReload: () => void;
    view: CashView;
    money: Money;
    choices: Readonly<Record<string, Choice>>;
    /** Группа, которую сейчас сохраняем. */
    saving: string | null;
    onChoice: (group: CashGroup, choice: Choice) => void;
    onAssign: (group: CashGroup, account: CashAccount, scope: Scope, sourceIds: string[]) => void;
    onMore: () => void;
    onRules: () => void;
    onReconcile: () => void;
}

const UNLINKED = 3;

/** Вкладка «Разбор»: операции без счёта, похожие собраны вместе. */
export function ReviewTab({ onReload, view, money, choices, saving, onChoice, onAssign, onMore, onRules, onReconcile }: ReviewTabProps): JSX.Element {
    const { groups, unlinked, failed } = view;
    const counters = view.accounts.filter(({ use }) => use === 'counter');
    const rest = unlinked.length - UNLINKED;

    return (
        <>
            {groups.length === 0 ? (
                <div className="vf-br-start">
                    <h2>Всё разобрано</h2>
                    <p>У каждой операции ДДС есть счёт баланса. Осталось проверить, что остатки сходятся.</p>
                    <button type="button" className="btn" onClick={onReconcile}>Перейти к сверке</button>
                </div>
            ) : (
                <table className="table card-table vf-bk-table">
                    <thead>
                        <tr>
                            <th>Платежи</th>
                            <th className="vf-bk-c-sum">Сумма, {money.symbol}</th>
                            <th className="vf-bk-c-acc">Счёт баланса</th>
                            <th className="vf-bk-c-for">Для чего действует</th>
                            <th className="vf-bk-c-go"><span className="visually-hidden">Назначить</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {groups.map((group) => (
                            <ReviewGroup
                                onReload={onReload}
                                key={group.id}
                                group={group}
                                accounts={counters}
                                rules={view.rules}
                                money={money}
                                choice={choices[group.id] ?? {}}
                                saving={saving === group.id}
                                disabled={saving !== null}
                                onChoice={(choice) => onChoice(group, choice)}
                                onAssign={(account, scope, ids) => onAssign(group, account, scope, ids)}
                            />
                        ))}
                    </tbody>
                </table>
            )}
            {view.groupsTotal > groups.length && (
                <div className="vf-bk-more"><button type="button" className="btn" onClick={onMore}>Показать ещё</button><div className="vf-bk-s">Показано {number(groups.length)} из {number(view.groupsTotal)}</div></div>
            )}
            {unlinked.slice(0, UNLINKED).map((account) => (
                <Line key={account.id} title={`«${account.name}» не связан со счётом баланса`} text={account.operations === 0 ? 'Операций по счёту пока нет' : `Из-за этого ${account.operations % 10 === 1 && account.operations % 100 !== 11 ? 'ждёт' : 'ждут'} ${operationsText(account.operations)}`}>
                    <button type="button" className="btn btn-sm" onClick={onRules}>Связать в «Правилах»</button>
                </Line>
            ))}
            {rest > 0 && <Line title={`Ещё без связи со счётом баланса: ${number(rest)}`} text="Все денежные счета — в «Правилах»"><button type="button" className="btn btn-sm" onClick={onRules}>Открыть «Правила»</button></Line>}
            {failed > 0 && <Line title={`Не провелись из-за ошибки: ${operationsText(failed)}`} text="Причины и повтор — в «Синхронизации»"><a className="btn btn-sm" href={PAGES.sync}>Открыть «Синхронизацию»</a></Line>}
        </>
    );
}

function Line({ title, text, children }: { title: string; text: string; children: JSX.Element }): JSX.Element {
    return <div className="vf-bk-li"><div><div className="vf-bk-t">{title}</div><div className="vf-bk-s">{text}</div></div>{children}</div>;
}
