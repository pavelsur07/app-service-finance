import { useSearchParams, Link } from 'react-router';
import { useEffect, useRef, useState } from 'react';
import { Alert, Button, Card, Chip, Drawer, formatDate } from '@vashfindir/ds';
import { ApiError } from '../../shared/api';
import {
  statuses,
  useRegistry,
  save,
  type Registry,
  type Detail,
  type Report,
} from './api';

const filters = {
  all: 'Все',
  business: 'Бизнес',
  partner: 'Аутсорсеры',
  served: 'На обслуживании',
  suspended: 'Приостановлены',
  attention: 'Требуют внимания',
};
const input = 'w-full rounded-lg border border-line px-3 py-2';
function Loading({
  failed,
  retry,
}: {
  failed: boolean | undefined;
  retry: () => void;
}) {
  return failed ? (
    <Alert tone="danger">
      Не удалось загрузить данные. <Button onClick={retry}>Повторить</Button>
    </Alert>
  ) : (
    <p role="status">Загрузка…</p>
  );
}
export function AccountsPage() {
  const [params, set] = useSearchParams();
  const id = params.get('id');
  const page = Math.max(1, Number.parseInt(params.get('page') || '1', 10) || 1);
  const [revision, bump] = useState(0);
  const query = new URLSearchParams(params);
  query.delete('id');
  const { data, failed } = useRegistry<Registry>(
    query.size ? '?' + query.toString() : '',
    revision,
  );
  function change(key: string, value: string) {
    const next = new URLSearchParams(params);
    if (value) next.set(key, value);
    else next.delete(key);
    if (key !== 'id' && key !== 'page') next.delete('page');
    set(next);
  }
  const refresh = () => bump((n) => n + 1);
  return (
    <section className="min-w-0 space-y-5 p-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-2xl font-bold">Аккаунты</h1>
        <Link to="/users">Создать владельца в разделе пользователей</Link>
        <Button onClick={() => change('id', 'links')}>
          Проверить привязки
        </Button>
      </div>
      {data && (
        <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
          {[
            ['Аккаунты', data.summary.total],
            ['Свои компании', data.summary.companies],
            ['Аутсорсеры', data.summary.partners],
            ['Приостановлены', data.summary.suspended],
          ].map(([label, count]) => (
            <Card key={label}>
              <p className="text-sm text-fg-muted">{label}</p>
              <strong className="text-2xl">{count}</strong>
            </Card>
          ))}
        </div>
      )}
      <form
        className="flex gap-2"
        onSubmit={(e) => {
          e.preventDefault();
          change('q', String(new FormData(e.currentTarget).get('q')).trim());
        }}
      >
        <input
          key={params.get('q')}
          className={input}
          name="q"
          maxLength={100}
          defaultValue={params.get('q') ?? ''}
          aria-label="Поиск аккаунта"
          placeholder="Название, почта или ИНН"
        />
        <Button type="submit">Найти</Button>
      </form>
      <div className="flex flex-wrap gap-2">
        {Object.entries(filters).map(([key, title]) => (
          <Button
            key={key}
            aria-pressed={(params.get('tab') || 'all') === key}
            variant={
              (params.get('tab') || 'all') === key ? 'primary' : 'secondary'
            }
            onClick={() => change('tab', key)}
          >
            {title}
          </Button>
        ))}
      </div>
      {!data ? (
        <Loading failed={failed} retry={refresh} />
      ) : !data.rows.length ? (
        <p>Аккаунты не найдены</p>
      ) : (
        <Card flush>
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead>
                <tr>
                  {[
                    'Владелец',
                    'Тип и статус',
                    'Свои компании',
                    'Команда',
                    'Клиенты',
                    'Компании клиентов',
                  ].map((label) => (
                    <th className="p-3" key={label}>
                      {label}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {data.rows.map((a) => (
                  <tr key={a.id} className="border-t border-line-soft">
                    <td className="p-3">
                      <Button
                        variant="ghost"
                        onClick={() => change('id', a.id)}
                      >
                        {a.name || a.email}
                      </Button>
                      {a.name && <p>{a.email}</p>}
                    </td>
                    <td>
                      <Chip>{statuses[a.status]}</Chip>
                      {a.served && <p>На обслуживании</p>}
                      {a.attention && <p>Проверьте привязки</p>}
                    </td>
                    {[a.companies, a.employees, a.clients, a.managed].map(
                      (n, i) => (
                        <td key={i} className="p-3">
                          {n}
                        </td>
                      ),
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}
      <div className="flex items-center gap-3">
        <Button
          disabled={page <= 1}
          onClick={() => change('page', String(page - 1))}
        >
          Назад
        </Button>
        Страница {page}
        <Button
          disabled={!data || page * 25 >= data.summary.matches}
          onClick={() => change('page', String(page + 1))}
        >
          Далее
        </Button>
      </div>
      {id && (
        <Panel
          key={id}
          id={id}
          close={() => change('id', '')}
          refresh={refresh}
        />
      )}
    </section>
  );
}

function Panel({
  id,
  close,
  refresh,
}: {
  id: string;
  close: () => void;
  refresh: () => void;
}) {
  const [revision, bump] = useState(0);
  const { data, failed } = useRegistry<Detail | Report>(
    '/' + encodeURIComponent(id),
    revision,
  );
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  const pending = useRef<AbortController | null>(null);
  useEffect(() => () => pending.current?.abort(), []);
  const reload = () => bump((n) => n + 1);
  async function submit(body: Record<string, unknown>) {
    if (pending.current) return;
    const controller = new AbortController();
    pending.current = controller;
    setBusy(true);
    try {
      const result = await save(id, body, controller.signal);
      if (controller.signal.aborted) return;
      setMessage(
        'account' in result
          ? 'Изменения сохранены'
          : `Привязано компаний — ${result.changed}. Осталось — ${result.missing}.`,
      );
      refresh();
      reload();
    } catch (e) {
      if (e instanceof ApiError && e.status === 409) {
        setMessage('Данные изменились. Проверьте и подтвердите заново.');
        reload();
      } else
        setMessage('Не удалось сохранить. Проверьте права и обновите данные.');
    } finally {
      pending.current = null;
      setBusy(false);
    }
  }
  return (
    <Drawer
      open
      title={
        data && 'account' in data
          ? data.account.name || data.account.email
          : id === 'links'
            ? 'Проверка привязок'
            : 'Аккаунт'
      }
      dismissible={!busy}
      onClose={close}
    >
      <div className="space-y-4 p-4">
        {message && <p role="status">{message}</p>}
        {!data ? (
          <Loading failed={failed} retry={reload} />
        ) : (
          <Controls key={revision} data={data} busy={busy} submit={submit} />
        )}
      </div>
    </Drawer>
  );
}

function Controls({
  data,
  busy,
  submit,
}: {
  data: Detail | Report;
  busy: boolean;
  submit: (body: Record<string, unknown>) => void;
}) {
  const [tab, setTab] = useState('Обзор');
  const [mode, choose] = useState('');
  const [confirm, setConfirm] = useState(false);
  const [reason, setReason] = useState('');
  const [name, setName] = useState(
    'account' in data ? (data.account.name ?? '') : '',
  );
  if (!('account' in data))
    return (
      <>
        <p>
          Без аккаунта — {data.missing}. Создадим аккаунтов — {data.creating}.
          Расхождений владельца — {data.invalid}. Расхождения требуют ручной
          проверки.
        </p>
        <h3>Предпросмотр первых 100 владельцев</h3>
        {data.preview.map((row) => (
          <p key={row.email}>
            {row.email} · {row.companies}{' '}
            {row.creating ? '· новый аккаунт' : ''}
          </p>
        ))}
        {!data.canEdit ? (
          <Chip>Только просмотр</Chip>
        ) : (
          data.missing > 0 &&
          (!confirm ? (
            <Button onClick={() => setConfirm(true)}>Начать привязку</Button>
          ) : (
            <Button
              disabled={busy}
              onClick={() =>
                submit({
                  count: data.missing,
                  snapshot: data.snapshot,
                  confirm: true,
                })
              }
            >
              Подтвердить привязку всех компаний ({data.missing})
            </Button>
          ))
        )}
      </>
    );
  const a = data.account;
  const actions = {
    rename: 'Сохранить название',
    suspend: 'Приостановить',
    enable: a.status === 'business' ? 'Включить аутсорсинг' : 'Возобновить',
  };
  return (
    <>
      <div className="flex flex-wrap gap-2">
        {['Обзор', 'Компании', 'Команда', 'Клиенты', 'История'].map((t) => (
          <Button
            key={t}
            aria-pressed={tab === t}
            onClick={() => {
              setTab(t);
              choose('');
            }}
          >
            {t}
          </Button>
        ))}
      </div>
      {tab === 'Обзор' ? (
        <>
          <p>
            {a.email} · {statuses[a.status]}
          </p>
          {data.partner && <p>Обслуживает {data.partner}</p>}
          <p>
            Своих компаний — {a.companies}. Клиентов — {a.clients}. Компаний
            клиентов — {a.managed}. В команде — {a.employees}.
          </p>
          {data.canEdit ? (
            <>
              <label>
                Название
                <input
                  className={input}
                  maxLength={120}
                  value={name}
                  onChange={(e) => {
                    setName(e.target.value);
                    choose('');
                  }}
                />
              </label>
              <label>
                Причина изменения
                <textarea
                  className={input}
                  value={reason}
                  maxLength={500}
                  onChange={(e) => {
                    setReason(e.target.value);
                    choose('');
                  }}
                />
              </label>
              {mode ? (
                <>
                  <Alert tone="warning">
                    {actions[mode as keyof typeof actions]} · {name || a.email}.{' '}
                    {mode === 'suspend' &&
                      'Команда потеряет доступ к компаниям клиентов.'}
                  </Alert>
                  <Button
                    disabled={busy}
                    onClick={() =>
                      submit({ version: a.version, name, reason, mode })
                    }
                  >
                    Подтвердить
                  </Button>
                  <Button disabled={busy} onClick={() => choose('')}>
                    Отмена
                  </Button>
                </>
              ) : (
                <div className="flex flex-wrap gap-2">
                  {(
                    [
                      'rename',
                      a.status === 'partner' ? 'suspend' : 'enable',
                    ] as const
                  ).map((key) => (
                    <Button
                      key={key}
                      disabled={!reason.trim() || busy}
                      onClick={() => choose(key)}
                    >
                      {actions[key]}
                    </Button>
                  ))}
                </div>
              )}
            </>
          ) : (
            <Chip>Только просмотр</Chip>
          )}
        </>
      ) : (
        <ul className="divide-y divide-line-soft">
          {(tab === 'Компании'
            ? data.companies.map((c) =>
                [c.name, c.inn, !c.linked && 'Нет привязки']
                  .filter(Boolean)
                  .join(' · '),
              )
            : tab === 'Команда'
              ? data.team
              : tab === 'Клиенты'
                ? data.clients.map((c) =>
                    [
                      c.email,
                      c.companies,
                      c.suspended && 'Пауза',
                      c.expires_at && formatDate(c.expires_at.slice(0, 10)),
                    ]
                      .filter((v) => v !== false && v !== null)
                      .join(' · '),
                  )
                : data.history.map((h) =>
                    [
                      formatDate(h.recorded_at.slice(0, 10)),
                      h.actor,
                      h.event,
                      h.reason,
                    ]
                      .filter(Boolean)
                      .join(' · '),
                  )
          ).map((text, i) => (
            <li className="py-3" key={i}>
              {text}
            </li>
          ))}
          <li className="hidden only:block">Нет записей</li>
        </ul>
      )}
    </>
  );
}
