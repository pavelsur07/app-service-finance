import { useState } from 'react';
import { changes, levels, type Cabinet, type Command, type Matrix } from './model';
import { Confirm, Level } from './Shared';
interface InvitationsProps {
    data: Cabinet;
    run: Command;
}
export function Invitations({ data, run }: InvitationsProps) {
    const [link, setLink] = useState('');
    const [sending, set] = useState(false);
    async function invite(input: Record<string, unknown>) {
        set(true);
        setLink('');
        try {
            const result = await run('invite', input);
            if ('token' in result) setLink(location.origin + '/partners#invite=' + result.token);
        } catch {
        } finally {
            set(false);
        }
    }
    return (
        <div className="vstack gap-3">
            <h2>Приглашения</h2>
            <form
                className="row g-2 align-items-end"
                onSubmit={(e) => {
                    e.preventDefault();
                    const form = new FormData(e.currentTarget);
                    void invite({
                        email: form.get('email'),
                        kind: form.get('kind'),
                        suggestion: form.get('suggestion'),
                        send: form.has('send'),
                    });
                }}
            >
                <label className="col-md-3">
                    Кого пригласить
                    <select name="kind" className="form-select">
                        <option value="client">Собственник клиента</option>
                        <option value="team">Сотрудник</option>
                    </select>
                </label>
                <label className="col-md-4">
                    Почта
                    <input required type="email" name="email" className="form-control" />
                </label>
                <label className="col-md-5">
                    Пожелания по правам и ответственному
                    <input className="form-control" name="suggestion" maxLength={500} />
                </label>
                <label className="col-auto">
                    <input type="checkbox" className="form-check-input me-2" name="send" />
                    Отправить на почту
                </label>
                <div className="col-auto">
                    <button disabled={sending} className="btn btn-primary">
                        Создать приглашение
                    </button>
                </div>
            </form>
            <p className="text-secondary">
                Ссылка действует семь дней. Повторная выдача отменяет старую ссылку. Пожелания сами по себе не дают
                доступа.
            </p>
            {link && (
                <label>
                    Ссылка для адресата
                    <input readOnly onFocus={(e) => e.target.select()} className="form-control" value={link} />
                </label>
            )}
            {!data.invites.length && <p>Ожидающих приглашений нет</p>}
            {data.invites.map((i) => (
                <div key={i.digest} className="d-flex flex-wrap gap-2 align-items-center border-top pt-3">
                    <div className="me-auto">
                        {i.email} · {i.kind === 'client' ? 'Клиент' : 'Команда'}
                        <div className="text-secondary">
                            {i.expired ? 'Истекло' : 'Ожидает ответа'} · {i.expires_at}
                        </div>
                    </div>
                    <Confirm
                        title="Перевыпустить"
                        run={() =>
                            invite({ kind: i.kind, email: i.email, suggestion: i.suggestion ?? '', send: false })
                        }
                    >
                        Прежняя ссылка для {i.email} перестанет действовать.
                    </Confirm>
                    <Confirm
                        title="Отменить"
                        run={() => {
                            setLink('');
                            return run('cancel', { digest: i.digest });
                        }}
                    >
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
            <h2>Команда</h2>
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
                                            value={draft[r.id]?.[id] ?? data.assignments[r.id]?.[id] ?? 'none'}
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
                        {rows.find((r) => r.id === c.scope)?.client} · {rows.find((r) => r.id === c.scope)?.name} ·{' '}
                        {data.team[c.employee]} → {levels[c.permission]}
                    </p>
                ))}
            </Confirm>
        </div>
    );
}
