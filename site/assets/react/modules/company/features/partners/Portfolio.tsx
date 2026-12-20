import { apiFetch } from '@/api/client';
import { useEffect, useState } from 'react';
import { groupClients, levels, visibleIds, type Cabinet, type Command, type Scope } from './model';
import { Modal } from '@/react/shared/ui/Modal';
import { Confirm, History } from './Shared';
import { AddContact, Invitations, Requests, Team } from './Team';

const status = (row: Scope) =>
    row.expired
        ? 'Истекло'
        : row.suspended
          ? 'Пауза'
          : row.expiring
            ? 'Истекает'
            : row.vacant
              ? 'Нет исполнителя'
              : 'Активно';
function load(key: string): string[] {
    try {
        const ids: unknown = JSON.parse(localStorage.getItem(key) ?? '[]');
        return Array.isArray(ids) ? ids.filter((i) => typeof i === 'string') : [];
    } catch {
        return [];
    }
}
function save(key: string, ids: string[]) {
    try {
        localStorage.setItem(key, JSON.stringify(ids));
    } catch {
        return;
    }
}
interface OwnProps {
    items: [string, string][];
    switchCsrf: string;
}
function Own({ items, switchCsrf }: OwnProps) {
    return (
        <div className="vstack gap-2">
            <h3>Мои компании</h3>
            {items.map(([id, name]) => (
                <form action="/company/active" method="post" key={id}>
                    <input type="hidden" name="_token" value={switchCsrf} />
                    <button className="btn btn-outline-primary" name="company_id" value={id}>
                        {name}
                    </button>
                </form>
            ))}
            <a href="/company/">Управлять компаниями</a>
            <a href="/finance/cash-transactions/">Перейти к ДДС выбранной компании</a>
        </div>
    );
}
interface PortfolioProps {
    data: Cabinet;
    run: Command;
    switchCsrf: string;
}
function ClientHistory({ id }: { id: string }) {
    const [rows, set] = useState<Cabinet['events'] | null>(null);
    const [failed, fail] = useState(false);
    useEffect(() => {
        const controller = new AbortController();
        const { signal } = controller;
        apiFetch<Cabinet>('/api/partners?client=' + encodeURIComponent(id), { signal })
            .then((d) => {
                if (!signal.aborted) set(d.events);
            })
            .catch(() => {
                if (!signal.aborted) fail(true);
            });
        return () => controller.abort();
    }, [id]);
    if (failed) return <p role="alert">История недоступна</p>;
    return rows ? <History rows={rows} /> : <p role="status">Загрузка…</p>;
}
export function Portfolio({ data, run, switchCsrf }: PortfolioProps) {
    const params = new URLSearchParams(location.search);
    const screen = params.get('view') ?? 'clients';
    const groups = groupClients(data.clients);
    const [card, open] = useState('');
    const [picker, pick] = useState(false);
    const [needle, find] = useState('');
    const [detail, show] = useState('Обзор');
    const key = 'vf.partners.' + data.actor;
    const [favorites, star] = useState(() => load(key));
    const recent = visibleIds(load(key + '.recent'), data.clients);
    const chosen = groups.get(card);
    const own = Object.entries(data.companies);
    const match = (v: string) => v.toLowerCase().includes(needle.trim().toLowerCase());
    useEffect(() => {
        const handle = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                pick(true);
            }
        };
        window.addEventListener('keydown', handle);
        return () => window.removeEventListener('keydown', handle);
    }, []);
    function row(r: Scope) {
        const canOpen = r.assigned && !r.expired && !r.suspended;
        return (
            <div key={r.id} className="d-flex align-items-center flex-wrap gap-3 py-3 border-top">
                <div className="me-auto">
                    <strong>{r.name}</strong>
                    <div className="text-secondary">
                        {r.client} · {status(r)} · {levels[r.permission]} {r.until && '· по ' + r.until}
                    </div>
                </div>
                {canOpen ? (
                    <>
                        <button
                            className="btn btn-icon"
                            aria-label={'Избранное · ' + r.name}
                            aria-pressed={favorites.includes(r.id)}
                            onClick={() => {
                                const next = favorites.includes(r.id)
                                    ? favorites.filter((x) => x !== r.id)
                                    : [r.id, ...favorites];
                                star(next);
                                save(key, next);
                            }}
                        >
                            {favorites.includes(r.id) ? '★' : '☆'}
                        </button>
                        <button
                            className="btn btn-primary"
                            onClick={() =>
                                void run('select', { scope: r.id, company: r.company_id })
                                    .then((result) => {
                                        if ('url' in result) {
                                            save(
                                                key + '.recent',
                                                [
                                                    r.id,
                                                    ...load(key + '.recent').filter((id) => id !== r.id),
                                                ].slice(0, 8),
                                            );
                                            location.assign(result.url);
                                        }
                                    })
                                    .catch(() => {})
                            }
                        >
                            Открыть ДДС · {levels[r.assigned ?? 'none']}
                        </button>
                    </>
                ) : (
                    r.manageable && <a href="?view=team">К назначениям</a>
                )}
            </div>
        );
    }
    const tabs = [
        ['overview', 'Обзор'],
        ['clients', 'Мои клиенты'],
        ['companies', 'Компании'],
        ...(data.manager
            ? [
                  ['team', 'Моя команда'],
                  [
                      'invites',
                      'Приглашения' + (data.proposals.length ? ' (' + data.proposals.length + ')' : ''),
                  ],
              ]
            : []),
        ['own', 'Мой бизнес'],
    ];
    const stats = [
        ['Клиенты', data.stats.clients, 'clients'],
        ['Компании', data.stats.companies, 'companies'],
        ['Истекают за 7 дней', data.stats.expiring, 'companies&filter=expiring'],
        ...(data.manager
            ? [
                  ['Без исполнителя', data.stats.vacant, 'companies&filter=vacant'],
                  ['Приглашения', data.invites.length, 'invites'],
              ]
            : []),
    ];
    function href(page: number) {
        const q = new URLSearchParams(params);
        q.set('page', String(page));
        return '?' + q.toString();
    }
    return (
        <>
            <div className="d-flex flex-wrap gap-2 mb-4">
                {tabs.map(([id, title]) => (
                    <a
                        key={id}
                        href={'?view=' + id}
                        className={'btn ' + (id === screen ? 'btn-primary' : 'btn-ghost-secondary')}
                    >
                        {title}
                    </a>
                ))}
                <button className="btn ms-auto" onClick={() => pick(true)}>
                    Сменить компанию · Ctrl + K
                </button>
            </div>
            {screen === 'clients' && data.manager && (
                <div className="vstack gap-3 mb-4">
                    <AddContact run={run} />
                    <Requests data={data} run={run} />
                    {data.invites
                        .filter((i) => i.kind === 'client' && !i.expired)
                        .map((i) => (
                            <a className="card card-body text-break" key={i.digest} href="?view=invites">
                                {i.email} · Ожидает подтверждения
                            </a>
                        ))}
                </div>
            )}
            {screen === 'overview' && (
                <>
                    <div className="row g-3 mb-4">
                        {stats.map(([label, count, url]) => (
                            <div key={label} className="col-6 col-lg">
                                <a className="card card-body text-reset" href={'?view=' + url}>
                                    <span className="text-secondary">{label}</span>
                                    <strong className="h1 mb-0">{count}</strong>
                                </a>
                            </div>
                        ))}
                    </div>
                    <h2>Недавние компании</h2>
                    {recent.length ? (
                        recent.flatMap((id) => data.clients.filter((r) => r.id === id).map(row))
                    ) : (
                        <p>Откройте ДДС назначенной компании, чтобы она появилась здесь.</p>
                    )}
                    {data.manager && (
                        <>
                            <h2 className="mt-4">Последние события</h2>
                            <History rows={data.events.slice(0, 8)} />
                        </>
                    )}
                </>
            )}
            {screen === 'own' && <Own items={own} switchCsrf={switchCsrf} />}
            {screen === 'invites' && data.manager && <Invitations data={data} run={run} />}
            {screen === 'team' && data.manager && <Team data={data} run={run} />}
            {['companies', 'clients'].includes(screen) && (
                <>
                    <form className="row g-2 mb-4">
                        <input type="hidden" name="view" value={screen} />
                        <div className="col-md">
                            <input
                                className="form-control"
                                aria-label="Поиск"
                                placeholder="Клиент или компания"
                                name="q"
                                defaultValue={params.get('q') ?? ''}
                            />
                        </div>
                        <div className="col-md">
                            <select
                                aria-label="Состояние"
                                className="form-select"
                                name="filter"
                                defaultValue={params.get('filter') ?? ''}
                            >
                                {Object.entries({
                                    '': 'Все статусы',
                                    active: 'Активные',
                                    expiring: 'Истекают',
                                    ...(data.manager
                                        ? {
                                              vacant: 'Без исполнителя',
                                              expired: 'Истекли',
                                              suspended: 'Пауза',
                                          }
                                        : {}),
                                }).map(([id, title]) => (
                                    <option key={id} value={id}>
                                        {title}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {data.manager && (
                            <div className="col-md">
                                <select
                                    name="employee"
                                    className="form-select"
                                    aria-label="Исполнитель"
                                    defaultValue={params.get('employee') ?? ''}
                                >
                                    <option value="">Все исполнители</option>
                                    {Object.entries(data.team).map(([id, email]) => (
                                        <option value={id} key={id}>
                                            {email}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}
                        <div className="col-auto">
                            <button className="btn">Найти</button>
                        </div>
                    </form>
                    {!groups.size && (
                        <p>
                            {data.stats.clients
                                ? 'Нет доступных компаний по этим условиям'
                                : 'После подключения здесь появятся компании клиентов.'}
                        </p>
                    )}
                    {screen === 'clients'
                        ? [...groups].map(([id, rows]) => (
                              <details key={id} className="card card-body mb-2">
                                  <summary className="fw-bold">
                                      {rows[0].client} · Компаний — {rows.length} · {status(rows[0])}
                                      <span className="d-block text-secondary fw-normal text-break">
                                          {[
                                              ...new Set(
                                                  rows.flatMap((r) =>
                                                      Object.keys(data.assignments[r.id] ?? {}).map(
                                                          (id) => data.team[id],
                                                      ),
                                                  ),
                                              ),
                                          ]
                                              .filter(Boolean)
                                              .join(', ')}
                                      </span>
                                  </summary>
                                  <button
                                      className="btn my-2"
                                      onClick={() => {
                                          show('Обзор');
                                          open(id);
                                      }}
                                  >
                                      Карточка клиента
                                  </button>
                                  {rows.map(row)}
                              </details>
                          ))
                        : data.clients.map(row)}
                </>
            )}
            {['companies', 'clients', 'team'].includes(screen) && (
                <div className="btn-list mt-3">
                    {data.page > 1 && (
                        <a className="btn" href={href(data.page - 1)}>
                            Назад
                        </a>
                    )}
                    {data.more && (
                        <a className="btn" href={href(data.page + 1)}>
                            Далее
                        </a>
                    )}
                </div>
            )}
            {chosen && (
                <Modal title={chosen[0].client} onClose={() => open('')} scrollable>
                    <div className="btn-list mb-3">
                        {[
                            'Обзор',
                            'Компании',
                            ...(chosen[0].manageable ? ['Исполнители', 'Доступы', 'История'] : []),
                        ].map((label) => (
                            <button
                                key={label}
                                className={'btn ' + (label === detail ? 'btn-primary' : '')}
                                onClick={() => show(label)}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                    {detail === 'Обзор' && (
                        <p>
                            Доступных компаний — {chosen.length}. {status(chosen[0])}
                        </p>
                    )}
                    {detail === 'Компании' && chosen.map(row)}
                    {detail === 'Исполнители' &&
                        chosen.map((r) => (
                            <p key={r.id}>
                                {r.name} ·{' '}
                                {Object.entries(data.assignments[r.id] ?? {})
                                    .map(([id, v]) => data.team[id] + ' — ' + levels[v])
                                    .join(', ') || 'Нет назначений'}
                            </p>
                        ))}
                    {detail === 'История' && <ClientHistory key={card} id={card} />}
                    {detail === 'Доступы' && (
                        <div className="vstack gap-2">
                            {chosen.map((r) => (
                                <p key={r.id}>
                                    {r.name} · {levels[r.permission]}
                                </p>
                            ))}
                            {(['request', 'terminate'] as const).map((op) => (
                                <Confirm
                                    key={op}
                                    title={
                                        op === 'request' ? 'Запросить расширение' : 'Прекратить обслуживание'
                                    }
                                    run={() =>
                                        run(op, { consent: chosen[0].consent_id, version: chosen[0].version })
                                    }
                                >
                                    {op === 'request'
                                        ? 'Собственник увидит запрос в журнале.'
                                        : 'Доступ всей команды ко всем компаниям клиента будет отозван.'}
                                </Confirm>
                            ))}
                        </div>
                    )}
                </Modal>
            )}
            {picker && (
                <Modal title="Сменить компанию" onClose={() => pick(false)} scrollable>
                    <input
                        className="form-control mb-3"
                        aria-label="Поиск компании"
                        value={needle}
                        onChange={(e) => find(e.target.value)}
                    />
                    <Own items={own.filter(([, name]) => match(name))} switchCsrf={switchCsrf} />
                    <h3 className="mt-4">Клиенты</h3>
                    {data.clients
                        .filter(
                            (r) => r.assigned && !r.suspended && !r.expired && match(r.client + ' ' + r.name),
                        )
                        .sort((a, b) => Number(favorites.includes(b.id)) - Number(favorites.includes(a.id)))
                        .map(row)}
                    <a href="?view=companies">Все доступные компании</a>
                </Modal>
            )}
        </>
    );
}
