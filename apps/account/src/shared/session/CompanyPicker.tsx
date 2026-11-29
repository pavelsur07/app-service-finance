import { useEffect, useState } from 'react';
import {
  Alert,
  Avatar,
  Button,
  Card,
  FormField,
  Input,
  Pagination,
  Radio,
} from '@vashfindir/ds';
import { ApiError } from '@vashfindir/api';
import { useSession } from '../../app/SessionProvider';
import type { Companies, Session } from './session';

interface CompanyPickerProps {
  onContinue?: () => void;
}
interface LoadedCompanies {
  session: Session;
  page: number;
  companies: Companies;
}
export function CompanyPicker({ onContinue }: CompanyPickerProps) {
  const { store, state } = useSession();
  const session = state.data;
  const userId = session?.user.id;
  const current = session?.active_company?.id;
  const [page, setPage] = useState(1);
  const [loaded, setLoaded] = useState<LoadedCompanies | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [retry, setRetry] = useState(0);
  const [choice, setChoice] = useState('');
  const [query, setQuery] = useState('');
  const result =
    loaded &&
    loaded.page === page &&
    loaded.session.user.id === userId &&
    loaded.session.active_company?.id === current
      ? loaded.companies
      : null;
  const selectionPending = state.busy || loaded?.session !== session;

  useEffect(() => {
    setChoice('');
    setQuery('');
  }, [page, userId, current]);
  useEffect(() => {
    if (!session) return;
    const controller = new AbortController();
    let active = true;
    setError(null);
    void store.getCompanies(page, controller.signal).then(
      (data) => {
        if (!active) return;
        setLoaded({ session, page, companies: data });
        if (data.meta.total < 8) setQuery('');
      },
      (error: unknown) => {
        if (!active) return;
        const status = error instanceof ApiError ? error.status : null;
        if (status === 422 && page > 1) {
          setPage(1);
          return;
        }
        setLoaded(null);
        if (status === 401) {
          void store.refresh();
          return;
        }
        setError(
          error instanceof Error
            ? error.message
            : 'Не удалось загрузить компании.',
        );
      },
    );
    return () => {
      active = false;
      controller.abort();
    };
  }, [store, page, retry, session]);
  useEffect(() => {
    if (result && result.meta.total <= 1) onContinue?.();
  }, [result, onContinue]);
  const showSearch = (result?.meta.total ?? 0) >= 8;
  const filter = showSearch ? query.trim().toLocaleLowerCase('ru-RU') : '';
  const items =
    result?.data.filter((item) =>
      item.name.toLocaleLowerCase('ru-RU').includes(filter),
    ) ?? [];
  const selected = choice
    ? items.some((item) => item.id === choice)
      ? choice
      : ''
    : items.some((item) => item.id === current)
      ? current
      : '';
  const Heading = onContinue ? 'h1' : 'h2';
  if (result?.meta.total === 1) return null;
  if (result?.meta.total === 0)
    return (
      <Card>
        <p>
          Нет доступных компаний. Обратитесь к администратору вашей организации.
        </p>
      </Card>
    );
  const continueWithCompany = async () => {
    if (!selected || selectionPending) return;
    await store.selectCompany(selected);
    const next = store.getSnapshot();
    if (!next.error && next.data?.active_company?.id === selected)
      onContinue?.();
  };
  return (
    <Card
      className="ds-auth-card ds-auth-card-wide"
      aria-label="Выбор компании"
    >
      <Heading className="ds-auth-title">Выберите компанию</Heading>
      <p className="ds-auth-subtitle">
        Вы — сотрудник нескольких компаний. Переключиться можно в любой момент в
        боковом меню.
      </p>
      {onContinue && state.error && (
        <Alert tone="danger" className="ds-auth-alert">
          {state.error}
        </Alert>
      )}
      {error ? (
        <>
          <Alert tone="danger">{error}</Alert>
          <Button onClick={() => setRetry((value) => value + 1)}>
            Повторить загрузку компаний
          </Button>
        </>
      ) : !result ? (
        <p role="status">Загружаем компании…</p>
      ) : (
        <>
          {/* TODO(ds): discovery API has no global search; filter this page and label that scope. */}
          {showSearch && (
            <div className="ds-auth-company-search">
              <FormField id="company-search" label="Поиск компании">
                <Input
                  type="search"
                  value={query}
                  onChange={(event) => setQuery(event.target.value)}
                />
              </FormField>
              {result.meta.pages > 1 && (
                <p>Поиск по компаниям на этой странице.</p>
              )}
            </div>
          )}
          <fieldset className="ds-auth-companies" disabled={selectionPending}>
            <legend className="sr-only">Компания</legend>
            {/* TODO(ds): companies API provides id/name only; INN and role are absent. */}
            {/* TODO(ds): active_company is the API default, not a durable last-used preference across logins. */}
            {items.map((item) => (
              <Radio
                key={item.id}
                name="company"
                value={item.id}
                checked={selected === item.id}
                onChange={() => setChoice(item.id)}
                className={`ds-auth-company ${selected === item.id ? 'ds-auth-company-selected' : ''}`}
                label={
                  <>
                    <Avatar
                      name={item.name}
                      shape="square"
                      tone="tint"
                      aria-hidden="true"
                    />
                    <span>{item.name}</span>
                  </>
                }
              />
            ))}
            {items.length === 0 && <p role="status">Компании не найдены.</p>}
          </fieldset>
          <Pagination
            page={result.meta.page}
            pageSize={result.meta.per_page}
            total={result.meta.total}
            onPageChange={setPage}
          />
          <Button
            className="ds-auth-continue"
            size="lg"
            disabled={!selected || selectionPending}
            onClick={() => void continueWithCompany()}
          >
            Продолжить
          </Button>
          <p className="ds-auth-logout">
            Не та учётная запись?{' '}
            <Button
              variant="ghost"
              disabled={state.busy}
              onClick={() => void store.logout()}
            >
              Выйти
            </Button>
          </p>
        </>
      )}
    </Card>
  );
}
