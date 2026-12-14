import { useState } from 'react';
import { changes, levels, type Cabinet, type Command, type Matrix } from './model';
import { Confirm, Level } from './Shared';
interface InvitationsProps {
    data: Cabinet;
    run: Command;
}
export function AddContact({ run, team = false }: { run: Command; team?: boolean }) {
    const [opened, open] = useState(false);
    const [email, setEmail] = useState('');
    const [suggestion, setSuggestion] = useState('');
    const title = team ? 'Пригласить сотрудника' : 'Добавить клиента';
    if (!opened)
        return (
            <button className="btn btn-primary" onClick={() => open(true)}>
                {title}
            </button>
        );
    return (
        <form
            className="card card-body mb-3 gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                void run('invite', {
                    email: email.trim(),
                    kind: team ? 'team' : 'client',
                    send: true,
                    suggestion,
                })
                    .then(() => {
                        open(false);
                        setEmail('');
                        setSuggestion('');
                    })
                    .catch(() => {});
            }}
        >
            <label>
                {team ? 'Email сотрудника' : 'Email клиента'}
                <input
                    className="form-control mt-1"
                    autoFocus
                    required
                    maxLength={180}
                    type="email"
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                />
            </label>
            <div className="text-secondary">
                {team
                    ? 'Сотрудник увидит только назначенные ему компании.'
                    : 'Укажите почту владельца. Он сам выберет компании, права и срок в разделе «Мой аутсорсер».'}{' '}
                Приглашение появится в кабинете и придёт на почту. Срок действия — семь дней.
            </div>
            <details>
                <summary>Добавить сообщение</summary>
                <textarea
                    className="form-control mt-2"
                    aria-label="Сообщение"
                    maxLength={500}
                    value={suggestion}
                    onChange={(e) => setSuggestion(e.target.value)}
                />
            </details>
            <div className="btn-list">
                <button className="btn btn-primary" type="submit">
                    Отправить приглашение
                </button>
                <button className="btn" type="button" onClick={() => open(false)}>
                    Отмена
                </button>
            </div>
        </form>
    );
}

export function Requests({ data, run }: InvitationsProps) {
    if (!data.proposals.length) return null;
    return (
        <div className="vstack gap-2 mb-3">
            <h3>Заявки от клиентов</h3>
            {data.proposals.map((item) => (
                <div key={item.id} className="card card-body gap-2">
                    <strong className="text-break">{item.email}</strong>
                    <div>
                        Компаний с правом чтения — {item.readers}, с правом ввода — {item.writers}. Доступ{' '}
                        {item.until ? 'по ' + item.until : 'до отзыва'}.
                    </div>
                    <div className="btn-list">
                        <Confirm title="Принять клиента" run={() => run('approve', { id: item.id })}>
                            Принять заявку от {item.email}? После подключения назначьте исполнителя.
                        </Confirm>
                        <Confirm title="Отклонить" run={() => run('reject', { id: item.id })}>
                            Отклонить заявку от {item.email}?
                        </Confirm>
                    </div>
                </div>
            ))}
        </div>
    );
}

export function Invitations({ data, run }: InvitationsProps) {
    return (
        <div className="vstack gap-3">
            <h2>Приглашения</h2>
            <AddContact run={run} />
            <AddContact run={run} team />
            <Requests data={data} run={run} />
            <h3>Отправленные приглашения</h3>
            {!data.invites.length && <p>Пока нет приглашений</p>}
            {data.invites.map((i) => (
                <div key={i.digest} className="d-flex flex-wrap gap-2 align-items-center border-top pt-3">
                    <div className="me-auto text-break">
                        {i.email} · {i.kind === 'client' ? 'Клиент' : 'Сотрудник'}
                        <div className="text-secondary">
                            {i.expired ? 'Истекло' : 'Ожидает подтверждения'} · {i.expires_at}
                        </div>
                    </div>
                    <Confirm
                        title="Отправить повторно"
                        run={() =>
                            run('invite', {
                                kind: i.kind,
                                email: i.email,
                                suggestion: i.suggestion ?? '',
                                send: true,
                            })
                        }
                    >
                        Прежнее приглашение перестанет действовать.
                    </Confirm>
                    <Confirm title="Отменить" run={() => run('cancel', { digest: i.digest })}>
                        Закрыть приглашение для {i.email}?
                    </Confirm>
                </div>
            ))}
        </div>
    );
}

interface TeamProps {
    data: Cabinet;
    run: Command;
}
export function Team({ data, run }: TeamProps) {
    const [draft, set] = useState<Matrix>({});
    const [from, source] = useState('');
    const [to, target] = useState('');
    const members = Object.entries(data.team);
    const rows = data.clients.filter((r) => r.manageable && !r.suspended && !r.expired);
    const pending = changes(rows, draft).filter(
        (c) => (data.assignments[c.scope]?.[c.employee] ?? 'none') !== c.permission,
    );
    function transfer() {
        const next: Matrix = {};
        for (const row of rows) {
            const value = data.assignments[row.id]?.[from];
            if (value)
                next[row.id] = {
                    [from]: 'none',
                    [to]: data.assignments[row.id]?.[to] === 'write' ? 'write' : value,
                };
        }
        set(next);
    }
    return (
        <div className="vstack gap-3">
            <h2>Моя команда</h2>
            <AddContact run={run} team />
            {members.map(([id, email]) => (
                <div className="d-flex align-items-center justify-content-between gap-2 flex-wrap" key={id}>
                    {email}
                    {id === data.actor ? (
                        ' · Руководитель'
                    ) : (
                        <Confirm title="Исключить" run={() => run('dismiss', { employee: id })}>
                            У {email} будут сняты все назначения, включая другие страницы и приостановленные
                            договоры. На этой странице назначено компаний —{' '}
                            {data.clients.filter((r) => data.assignments[r.id]?.[id]).length}.
                        </Confirm>
                    )}
                </div>
            ))}
            <h3>Передача назначений на этой странице</h3>
            <div className="d-flex flex-wrap gap-2">
                {[from, to].map((id, i) => (
                    <select
                        key={i}
                        aria-label={i ? 'Кому' : 'От кого'}
                        className="form-select w-auto"
                        value={id}
                        onChange={(e) => (i ? target : source)(e.target.value)}
                    >
                        <option value="">{i ? 'Кому' : 'От кого'}</option>
                        {members.map(([key, email]) => (
                            <option key={key} value={key}>
                                {email}
                            </option>
                        ))}
                    </select>
                ))}
                <button
                    className="btn"
                    disabled={!from || !to || from === to || !!pending.length}
                    onClick={transfer}
                >
                    Подготовить передачу
                </button>
            </div>
            <div className="table-responsive">
                <table className="table partner-matrix">
                    <thead>
                        <tr>
                            <th>Компания</th>
                            {members.map(([id, email]) => (
                                <th key={id}>{email}</th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((r) => (
                            <tr key={r.id}>
                                <th>
                                    {r.client} · {r.name}
                                    <div className="text-secondary">{levels[r.permission]}</div>
                                </th>
                                {members.map(([id, email]) => (
                                    <td key={id}>
                                        <span className="d-md-none">{email}</span>
                                        <Level
                                            label={r.name + ' · ' + email}
                                            max={r.permission}
                                            value={
                                                draft[r.id]?.[id] ?? data.assignments[r.id]?.[id] ?? 'none'
                                            }
                                            onChange={(value) =>
                                                set({ ...draft, [r.id]: { ...draft[r.id], [id]: value } })
                                            }
                                        />
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {!rows.length && <p>Нет активных компаний для назначения</p>}
            <Confirm
                title={'Сохранить назначения (' + pending.length + ')'}
                disabled={!pending.length}
                run={() => run('assign', { changes: pending }).then(() => set({}))}
            >
                {pending.map((c) => (
                    <p key={c.employee + c.scope}>
                        {rows.find((r) => r.id === c.scope)?.client} ·{' '}
                        {rows.find((r) => r.id === c.scope)?.name} · {data.team[c.employee]} →{' '}
                        {levels[c.permission]}
                    </p>
                ))}
            </Confirm>
        </div>
    );
}
