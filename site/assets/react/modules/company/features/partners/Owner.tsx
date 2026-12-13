import { useState } from 'react';
import { Confirm, History, Level } from './Shared';
import { levels, type Cabinet, type Command } from './model';
import { initialPermissions } from './owner';
interface OwnerProps {
    data: Cabinet;
    run: Command;
    linked?: string;
}
interface ConsentProps extends OwnerProps {
    invite?: Cabinet['inbox'][number];
    propose?: boolean;
}
function Consent({ data, run, propose, invite }: ConsentProps) {
    const [email, setEmail] = useState('');
    const contract = invite || propose ? null : data.contract;
    const [until, date] = useState(contract?.until ?? '');
    const [rights, set] = useState(() => initialPermissions(data.companies, contract ? data.scopes : []));
    const selected = Object.entries(rights).filter(([, v]) => v !== 'none');
    const team = invite?.kind === 'team';
    const partner = propose ? email.trim() : (invite?.email ?? contract?.email);
    const heading = propose
        ? 'Отправить заявку'
        : team
          ? 'Вступить в команду'
          : invite
            ? 'Подтвердить доступ'
            : 'Изменить согласие';
    return (
        <div className="card card-body gap-3">
            {propose && (
                <label className="form-label">
                    Email аутсорсера
                    <input
                        className="form-control mt-2"
                        type="email"
                        autoComplete="off"
                        maxLength={180}
                        value={email}
                        onChange={(e) => setEmail(e.target.value)}
                    />
                </label>
            )}
            {invite && (
                <p>
                    Приглашение действует до {invite.expires_at}.{' '}
                    {invite.suggestion && <>Пожелания отправителя — {invite.suggestion}</>}
                </p>
            )}
            {!team && (
                <>
                    {!Object.keys(data.companies).length && (
                        <p>
                            Для начала <a href="/company/new">создайте собственную компанию</a>, затем
                            откройте этот раздел снова.
                        </p>
                    )}
                    {Object.entries(data.companies).map(([id, name]) => {
                        const current = data.scopes.find((s) => s.company_id === id);
                        return (
                            <div key={id} className="row align-items-center g-2 border-top pt-3">
                                <div className="col-md-7">
                                    <strong>{name}</strong>
                                    {contract && (
                                        <p className="text-secondary mb-0">
                                            {levels[current?.permission ?? 'none']} ·{' '}
                                            {current?.employees || 'Нет исполнителей'}
                                        </p>
                                    )}
                                </div>
                                <div className="col-md-5">
                                    <Level
                                        label={name}
                                        value={rights[id]}
                                        onChange={(level) => set({ ...rights, [id]: level })}
                                    />
                                </div>
                            </div>
                        );
                    })}
                    <label>
                        Доступ по дату включительно
                        <input
                            type="date"
                            className="form-control"
                            value={until}
                            onChange={(e) => date(e.target.value)}
                        />
                        <small>Без даты доступ действует до отзыва.</small>
                    </label>
                </>
            )}
            <Confirm
                title={heading}
                disabled={
                    (!team && !selected.length) ||
                    (propose && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email.trim()))
                }
                run={() => {
                    if (propose) return run('propose', { email: email.trim(), permissions: rights, until });
                    if (invite)
                        return run('acceptInbox', {
                            digest: invite.digest,
                            permissions: team ? {} : rights,
                            until,
                        });
                    return run('update', {
                        consent: contract?.consent_id,
                        version: contract?.version,
                        permissions: rights,
                        until,
                    });
                }}
            >
                <p className="text-break">{partner}</p>
                {propose && <p>Доступ появится только после принятия заявки аутсорсером.</p>}
                {invite && !team && data.outgoing && (
                    <p>При подключении ваша исходящая заявка будет отменена.</p>
                )}
                {team ? (
                    <p>
                        Руководитель сможет назначать вам клиентские компании. Собственные компании останутся
                        закрыты.
                    </p>
                ) : (
                    <>
                        {Object.entries(rights).map(([id, value]) => (
                            <p key={id}>
                                {data.companies[id]} · {levels[value]}
                            </p>
                        ))}
                        <strong>{until ? 'По ' + until + ' включительно' : 'Без ограничения срока'}</strong>
                        <p>
                            Руководитель аутсорсера может менять исполнителей в пределах этих прав. Ввод
                            разрешает добавление операций ДДС.
                        </p>
                        {contract?.suspended && <p>Пауза сохранится.</p>}
                    </>
                )}
            </Confirm>
        </div>
    );
}
export function Owner({ data, run, linked }: OwnerProps) {
    const [opened, open] = useState('');
    const pending = data.outgoing;
    const c = data.contract;
    const active = c && !c.expired;
    return (
        <div className="vstack gap-4">
            <div>
                <h2>Доступ к моим компаниям</h2>
                <p className="text-secondary">
                    Доступ распространяется только на выбранные компании. Новые компании остаются закрыты.
                </p>
            </div>
            {c ? (
                <>
                    <div className="d-flex flex-wrap gap-2 align-items-center">
                        <strong className="me-auto">
                            {c.email} ·{' '}
                            {c.expired ? 'Договор истёк' : c.suspended ? 'На паузе' : 'Обслуживание активно'}{' '}
                            · {c.until ? 'по ' + c.until + ' включительно' : 'бессрочно'}
                        </strong>
                        {active && (
                            <Confirm
                                title={c.suspended ? 'Возобновить' : 'Приостановить'}
                                run={() =>
                                    run(c.suspended ? 'resume' : 'pause', {
                                        consent: c.consent_id,
                                        version: c.version,
                                    })
                                }
                            >
                                {c.suspended
                                    ? 'Назначенные сотрудники снова получат доступ в пределах согласия.'
                                    : 'Доступ ко всем вашим компаниям временно закроется. Назначения сохранятся.'}
                            </Confirm>
                        )}
                        <Confirm
                            title="Отозвать доступ"
                            run={() => run('revoke', { consent: c.consent_id, version: c.version })}
                        >
                            Для {c.email} прекратится обслуживание всех ваших компаний. Назначения удалятся.
                            Для нового подключения понадобится новое согласие.
                        </Confirm>
                    </div>
                    {active && <Consent key={c.consent_id + c.version} data={data} run={run} />}
                </>
            ) : pending ? null : (
                <p>Аутсорсер пока не подключён.</p>
            )}
            {pending && (
                <div className="card card-body gap-2">
                    <h3 className="text-break">{pending.email} · Ожидает подтверждения</h3>
                    <p>
                        Компаний с правом чтения — {pending.readers}, с правом ввода — {pending.writers}.
                        Доступ {pending.until ? 'по ' + pending.until : 'до отзыва'}.
                    </p>
                    <p>Заявка действует до {pending.expires_at}. Доступ пока закрыт.</p>
                    <Confirm title="Отменить заявку" run={() => run('withdraw', { id: pending.id })}>
                        Аутсорсер больше не сможет принять заявку.
                    </Confirm>
                </div>
            )}
            {linked && data.verified && !data.inbox.some((i) => i.digest === linked) && (
                <p role="status">Приглашение не найдено. Проверьте адрес входа и срок приглашения.</p>
            )}
            {data.inbox.length > 0 && <h3>Входящие приглашения</h3>}
            {data.inbox.map((invite) => (
                <div key={invite.digest} className="card card-body gap-3">
                    {invite.digest === linked && <strong>Приглашение по ссылке</strong>}
                    <div className="text-break">
                        <strong>{invite.email}</strong>{' '}
                        {invite.kind === 'team' ? 'приглашает вас в команду' : 'предлагает обслуживание'}
                    </div>
                    {active && invite.kind === 'client' ? (
                        <p>У вас уже есть аутсорсер. Перед сменой отзовите текущий доступ.</p>
                    ) : opened === invite.digest || invite.kind === 'team' ? (
                        <Consent data={data} run={run} invite={invite} />
                    ) : (
                        <button className="btn btn-primary" onClick={() => open(invite.digest)}>
                            Выбрать компании
                        </button>
                    )}
                    <Confirm
                        title="Отклонить приглашение"
                        run={() => run('declineInbox', { digest: invite.digest })}
                    >
                        Доступ не будет предоставлен.
                    </Confirm>
                </div>
            ))}
            {!active && !pending && data.verified && (
                <div>
                    {opened === 'new' ? (
                        <>
                            <h3>Подключить аутсорсера</h3>
                            <p>
                                Укажите почту руководителя и права для каждой компании. На ответ даётся до
                                семи дней.
                            </p>
                            <Consent data={data} run={run} propose />
                            <button className="btn mt-2" onClick={() => open('')}>
                                Отмена
                            </button>
                        </>
                    ) : (
                        <button className="btn btn-primary" onClick={() => open('new')}>
                            Подключить аутсорсера
                        </button>
                    )}
                </div>
            )}
            <h3>История доступа</h3>
            <History rows={data.history} />
        </div>
    );
}
