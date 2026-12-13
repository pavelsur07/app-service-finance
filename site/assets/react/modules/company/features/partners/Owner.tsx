import { useState } from 'react';
import { Confirm, History, Level } from './Shared';
import { levels, type Cabinet, type Command, type Invite } from './model';
import { initialPermissions, invitationToken } from './owner';
interface OwnerProps {
    data: Cabinet;
    run: Command;
    token: string;
}
interface ConsentProps extends OwnerProps {
    invite?: Invite;
}
function Consent({ data, run, token, invite }: ConsentProps) {
    const contract = invite ? null : data.contract;
    const [until, date] = useState(contract?.until ?? '');
    const [rights, set] = useState(() => initialPermissions(data.companies, invite ? [] : data.scopes));
    const selected = Object.entries(rights).filter(([, v]) => v !== 'none');
    const team = invite?.kind === 'team';
    const partner = invite?.email ?? contract?.email;
    const heading = team ? 'Вступить в команду' : invite ? 'Подтвердить доступ' : 'Изменить согласие';
    return (
        <div className="card card-body gap-3">
            <h3 className="mb-0">
                {team ? 'Команда' : 'Аутсорсер'} · {partner}
            </h3>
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
                            Для начала <a href="/company/new">создайте собственную компанию</a>, затем откройте
                            приглашение снова.
                        </p>
                    )}
                    {Object.entries(data.companies).map(([id, name]) => {
                        const current = data.scopes.find((s) => s.company_id === id);
                        return (
                            <div key={id} className="row align-items-center g-2 border-top pt-3">
                                <div className="col-md-7">
                                    <strong>{name}</strong>
                                    {!invite && (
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
                disabled={!team && !selected.length}
                run={() =>
                    run(
                        invite ? 'accept' : 'update',
                        invite
                            ? { token, permissions: team ? {} : rights, until }
                            : {
                                  consent: contract?.consent_id,
                                  version: contract?.version,
                                  permissions: rights,
                                  until,
                              },
                    )
                }
            >
                <p>{partner}</p>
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
                            Руководитель аутсорсера может менять исполнителей в пределах этих прав. Ввод разрешает
                            добавление операций ДДС.
                        </p>
                        {contract?.suspended && <p>Пауза сохранится.</p>}
                    </>
                )}
            </Confirm>
        </div>
    );
}
export function Owner({ data, run, token }: OwnerProps) {
    const [value, set] = useState(token);
    const [preview, show] = useState<Invite | null>(null);
    const c = data.contract;
    const code = invitationToken(value);
    const active = c && !c.expired;
    return (
        <div className="vstack gap-4">
            <div>
                <h2>Мой аутсорсер</h2>
                <p className="text-secondary">
                    Доступ распространяется только на выбранные компании. Новые компании остаются закрыты.
                </p>
            </div>
            {c ? (
                <>
                    <div className="d-flex flex-wrap gap-2 align-items-center">
                        <strong className="me-auto">
                            {c.email} ·{' '}
                            {c.expired ? 'Договор истёк' : c.suspended ? 'На паузе' : 'Обслуживание активно'} ·{' '}
                            {c.until ? 'по ' + c.until + ' включительно' : 'бессрочно'}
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
                            Для {c.email} прекратится обслуживание всех ваших компаний. Назначения удалятся. Для
                            нового подключения понадобится новое согласие.
                        </Confirm>
                    </div>
                    {active && <Consent key={c.consent_id + c.version} data={data} run={run} token="" />}
                </>
            ) : (
                <p>Действующего договора нет</p>
            )}
            <div>
                <h3>Проверить приглашение</h3>
                <form
                    className="d-flex gap-2 flex-wrap"
                    onSubmit={(e) => {
                        e.preventDefault();
                        void run('preview', { token: code })
                            .then((result) => {
                                if ('kind' in result) show(result);
                            })
                            .catch(() => show(null));
                    }}
                >
                    <input
                        className="form-control flex-fill w-auto"
                        aria-label="Ссылка или код"
                        placeholder="Ссылка или код из письма"
                        autoComplete="off"
                        value={value}
                        onChange={(e) => {
                            show(null);
                            set(e.target.value);
                        }}
                    />
                    <button className="btn btn-primary" disabled={!code}>
                        Проверить код
                    </button>
                </form>
            </div>
            {preview && (
                <>
                    {active && preview.kind === 'client' ? (
                        <p>У вас уже есть действующий договор. Для смены партнёра сначала отзовите доступ.</p>
                    ) : (
                        <Consent
                            key={code}
                            data={data}
                            run={async (op, input) => {
                                const response = await run(op, input);
                                show(null);
                                set('');
                                return response;
                            }}
                            token={code}
                            invite={preview}
                        />
                    )}
                    <Confirm
                        title="Отказаться"
                        run={async () => {
                            await run('decline', { token: code });
                            show(null);
                            set('');
                        }}
                    >
                        Ссылка перестанет действовать. Права не будут выданы.
                    </Confirm>
                </>
            )}
            <h3>История доступа</h3>
            <History rows={data.history} />
        </div>
    );
}
