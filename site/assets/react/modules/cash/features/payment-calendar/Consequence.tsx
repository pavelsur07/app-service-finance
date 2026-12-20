import { useEffect, useState } from 'react';
import { label, money } from './calendar';
import type { Actions } from './Panels';
import { preview } from './changes';
import type { Command, Effect } from './changes';
interface PreviewProps extends Pick<Actions, 'props' | 'accounts'> {
    command?: Command;
    offer?: (d: string) => void;
}
export function Consequence({ command, props, accounts, offer }: PreviewProps): JSX.Element | null {
    const [effect, set] = useState<Effect>();
    const [error, fail] = useState('');
    const json = command ? JSON.stringify({ ...command, accounts }) : '';
    useEffect(() => {
        set(undefined);
        fail('');
        if (!json) return;
        const abort = new AbortController();
        const timer = setTimeout(
            () =>
                preview(JSON.parse(json) as Command, props.csrfToken, abort.signal)
                    .then((result) => {
                        if (!abort.signal.aborted) set(result);
                    })
                    .catch((e) => {
                        if (!abort.signal.aborted) fail(e.message);
                    }),
            220,
        );
        return () => {
            clearTimeout(timer);
            abort.abort();
        };
    }, [json, props.csrfToken]);
    if (!json) return null;
    if (error)
        return (
            <div role="alert" className="vf-cal-err">
                {error}
            </div>
        );
    if (!effect) return <small role="status">Считаем последствия…</small>;
    const { before, after, best } = effect;
    return (
        <>
            <div
                role="status"
                className={
                    'vf-cal-effect ' +
                    (!after.gap
                        ? 'is-good'
                        : Number(after.amount) > Number(before.amount)
                          ? 'is-better'
                          : Number(after.amount) < Number(before.amount)
                            ? 'is-worse'
                            : '')
                }
            >
                <strong>
                    {after.gap
                        ? 'Нехватка составит ' + money(after.gap.worst.amount.slice(1))
                        : before.gap
                          ? 'Разрыв закроется'
                          : 'Разрыва нет'}
                </strong>
                <div>
                    Минимальный остаток: {money(before.amount)} ({label(before.date)}) →{' '}
                    <b className={after.gap ? 'is-neg' : 'is-in'}>{money(after.amount)}</b> ({label(after.date)})
                </div>
            </div>
            {best && offer && (
                <button type="button" className="btn btn-link" onClick={() => offer(best)}>
                    Лучше для остатка: {label(best)}
                </button>
            )}
        </>
    );
}
