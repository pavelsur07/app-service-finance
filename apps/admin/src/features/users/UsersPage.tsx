import {
  Button,
  IconPlus,
  PageHeader,
  Toast,
  ToastStack,
} from '@vashfindir/ds';
import { useEffect, useRef, useState } from 'react';
import {
  useLocation,
  useNavigationType,
  useOutletContext,
  useSearchParams,
} from 'react-router';
import { useSession } from '../../app/SessionProvider';
import { ApiError } from '../../shared/api';
import {
  createAccount,
  getUser,
  listUsers,
  parseFilters,
  updateAiAccess,
  updateUserRole,
  usersQuery,
} from './api';
import type { UserCabinet, UserIdentity } from './types';
import { UserCardDrawer } from './UserCardDrawer';
import { AiDialog, CreateAccountDialog, RoleDialog } from './UserDialogs';
import { UsersList } from './UsersList';
import { useUsersRequest } from './useUsersRequest';
import './users.css';

type UserDialog =
  | { type: 'create' }
  | { type: 'role'; user: UserIdentity; inDrawer: boolean }
  | { type: 'ai'; cabinet: UserCabinet; userId: string };

interface Notification {
  id: number;
  text: string;
  tone: 'success' | 'danger';
}

const usersPlural = new Intl.PluralRules('ru-RU');
const number = new Intl.NumberFormat('ru-RU');

export function UsersPage() {
  const { state, store } = useSession();
  const onUsersCount = useOutletContext<
    ((total: number | null) => void) | undefined
  >();
  const [params, setParams] = useSearchParams();
  const { key: locationKey } = useLocation();
  const navigationType = useNavigationType();
  const filters = parseFilters(params);
  const query = usersQuery(filters);
  const list = useUsersRequest(query, listUsers, store.expire);
  const card = useUsersRequest(filters.user, getUser, store.expire);
  const selected = card.data?.id === filters.user ? card.data : null;
  const [draft, setDraft] = useState(filters.q);
  const [dialog, setDialog] = useState<UserDialog | null>(null);
  const [busy, setBusy] = useState(false);
  const [mutationError, setMutationError] = useState<Error | null>(null);
  const [notification, setNotification] = useState<Notification | null>(null);
  const notificationId = useRef(0);
  const mutation = useRef<AbortController | null>(null);
  const searchInput = useRef<HTMLInputElement>(null);
  const opener = useRef<HTMLElement | null>(null);
  const previousUser = useRef(filters.user);
  const summary = list.data?.summary;
  const canChangeRoles = state.data?.access.super_admin === true;
  const denied = list.error instanceof ApiError && list.error.status === 403;
  const drawerUser =
    dialog?.type === 'ai'
      ? dialog.userId
      : dialog?.type === 'role' && dialog.inDrawer
        ? dialog.user.id
        : null;
  const staleDialog = drawerUser !== null && drawerUser !== filters.user;
  const cardUnavailable =
    card.error instanceof ApiError && [403, 404].includes(card.error.status);
  const dismissDialog =
    denied || staleDialog || (drawerUser !== null && cardUnavailable);
  const activeDialog = dismissDialog ? null : dialog;

  useEffect(() => {
    if (dismissDialog) {
      setDialog(null);
      setMutationError(null);
    }
  }, [dismissDialog]);

  useEffect(() => {
    const closed = previousUser.current;
    previousUser.current = filters.user;
    if (filters.user || !closed) return;
    const trigger = opener.current;
    opener.current = null;
    const frame = window.requestAnimationFrame(() => {
      const row = [
        ...document.querySelectorAll<HTMLButtonElement>('[data-user-email]'),
      ].find((element) => element.closest('tr')?.dataset.userId === closed);
      const target = trigger?.isConnected
        ? trigger
        : (row ?? searchInput.current);
      target?.focus({ preventScroll: true });
    });
    return () => window.cancelAnimationFrame(frame);
  }, [filters.user]);

  useEffect(() => {
    if (denied) onUsersCount?.(null);
    else if (summary) onUsersCount?.(summary.total);
  }, [denied, summary, onUsersCount]);

  useEffect(() => setDraft(filters.q), [filters.q]);
  useEffect(() => {
    if (navigationType === 'POP') setDraft(filters.q);
  }, [navigationType, locationKey, filters.q]);
  useEffect(() => {
    if (draft === filters.q) return;
    const timeout = window.setTimeout(() => {
      setParams((previous) => {
        const next = new URLSearchParams(previous);
        if (draft) next.set('q', draft);
        else next.delete('q');
        next.delete('page');
        return next;
      });
    }, 300);
    return () => window.clearTimeout(timeout);
  }, [draft, filters.q, locationKey, setParams]);

  useEffect(() => {
    if (dialog || filters.user) return;
    const focusSearch = (event: KeyboardEvent) => {
      if (
        event.key !== '/' ||
        event.defaultPrevented ||
        event.altKey ||
        event.ctrlKey ||
        event.metaKey ||
        (event.target instanceof Element &&
          event.target.closest('input, textarea, select, [contenteditable]'))
      )
        return;
      event.preventDefault();
      searchInput.current?.focus();
    };
    document.addEventListener('keydown', focusSearch);
    return () => document.removeEventListener('keydown', focusSearch);
  }, [dialog, filters.user]);

  useEffect(() => () => mutation.current?.abort(), []);

  const page = list.data?.meta;
  useEffect(() => {
    if (
      list.loading ||
      list.error ||
      !page ||
      page.page !== filters.page ||
      page.pages === 0 ||
      page.page <= page.pages
    )
      return;
    setParams(
      (previous) => {
        const next = new URLSearchParams(previous);
        if (page.pages === 1) next.delete('page');
        else next.set('page', String(page.pages));
        return next;
      },
      { replace: true },
    );
  }, [filters.page, list.loading, list.error, page, setParams]);

  function updateParams(
    edit: (next: URLSearchParams) => void,
    replace = false,
  ) {
    setParams(
      (previous) => {
        const next = new URLSearchParams(previous);
        edit(next);
        return next;
      },
      { replace },
    );
  }

  function notify(text: string, tone: Notification['tone'] = 'success') {
    setNotification({ id: ++notificationId.current, text, tone });
  }

  function showDialog(next: UserDialog | null) {
    setMutationError(null);
    setNotification(null);
    setDialog(next);
  }

  function openCard(id: string, trigger: HTMLElement | null) {
    opener.current = trigger;
    trigger?.focus({ preventScroll: true });
    updateParams((next) => next.set('user', id));
  }

  function closeCard() {
    if (mutation.current) return;
    showDialog(null);
    updateParams((next) => next.delete('user'), true);
  }

  async function submit<T>(
    work: (signal: AbortSignal) => Promise<T>,
    onSuccess: (value: T) => void,
  ) {
    if (mutation.current) return;
    const controller = new AbortController();
    mutation.current = controller;
    setBusy(true);
    setMutationError(null);
    setNotification(null);
    try {
      const response = await work(controller.signal);
      if (controller.signal.aborted) return;
      setDialog(null);
      onSuccess(response);
      list.reload();
    } catch (error) {
      if (controller.signal.aborted) return;
      if (error instanceof ApiError && error.status === 401) {
        store.expire();
        return;
      }
      const failure =
        error instanceof Error
          ? error
          : new Error('Не удалось выполнить запрос.');
      setMutationError(failure);
      notify(failure.message, 'danger');
    } finally {
      mutation.current = null;
      if (!controller.signal.aborted) setBusy(false);
    }
  }

  function resetFilters(all: boolean) {
    setDraft('');
    updateParams((next) => {
      next.delete('q');
      next.delete('new');
      next.delete('page');
      if (all) next.delete('tab');
    });
  }

  const toast = notification && (
    <Toast
      key={notification.id}
      title={notification.text}
      tone={notification.tone}
      onClose={() =>
        setNotification((current) =>
          current?.id === notification.id ? null : current,
        )
      }
    />
  );
  const overlayNotifications = toast && <ToastStack>{toast}</ToastStack>;
  const closeDialog = () => {
    if (!mutation.current) showDialog(null);
  };
  let operation;
  if (activeDialog?.type === 'role' && canChangeRoles) {
    const { user } = activeDialog;
    operation = (
      <RoleDialog
        user={user}
        busy={busy}
        notifications={overlayNotifications}
        onClose={closeDialog}
        onSave={(role) =>
          void submit(
            (signal) => updateUserRole(user.id, role, signal),
            (updated) => {
              card.updateData((current) =>
                current?.id === updated.id ? updated : current,
              );
              card.reload();
              notify('Роль изменена');
            },
          )
        }
      />
    );
  } else if (activeDialog?.type === 'ai') {
    const { cabinet } = activeDialog;
    const enabled = cabinet.ai.state === 'off';
    operation = (
      <AiDialog
        cabinet={cabinet}
        busy={busy}
        notifications={overlayNotifications}
        onClose={closeDialog}
        onConfirm={() =>
          void submit(
            (signal) => updateAiAccess(cabinet.id, enabled, signal),
            ({ company_id, ai }) => {
              card.updateData(
                (current) =>
                  current && {
                    ...current,
                    cabinets: current.cabinets.map((item) =>
                      item.id === company_id ? { ...item, ai } : item,
                    ),
                  },
              );
              card.reload();
              notify(enabled ? 'ИИ подключён' : 'ИИ отключён');
            },
          )
        }
      />
    );
  } else if (activeDialog?.type === 'create') {
    operation = (
      <CreateAccountDialog
        busy={busy}
        error={mutationError}
        notifications={overlayNotifications}
        onFieldEdit={() => setMutationError(null)}
        onClose={closeDialog}
        onSubmit={(value) =>
          void submit(
            (signal) => createAccount(value, signal),
            (created) => {
              card.updateData(() => created);
              updateParams((next) => next.set('user', created.id));
              notify('Аккаунт создан');
            },
          )
        }
      />
    );
  }

  const create = () => showDialog({ type: 'create' });
  return (
    <>
      <PageHeader
        title="Пользователи"
        className="items-end"
        description={
          summary && (
            <>
              <strong className="text-fg-strong">
                {number.format(summary.total)}
              </strong>{' '}
              {usersPlural.select(summary.total) === 'one'
                ? 'пользователь'
                : usersPlural.select(summary.total) === 'few'
                  ? 'пользователя'
                  : 'пользователей'}
              {' · '}
              {summary.new_7d > 0 ? (
                <button
                  type="button"
                  className="ds-link ds-link-inline"
                  aria-pressed={filters.newOnly}
                  onClick={() =>
                    updateParams((next) => {
                      if (filters.newOnly) next.delete('new');
                      else next.set('new', '1');
                      next.delete('page');
                    })
                  }
                >
                  {number.format(summary.new_7d)}{' '}
                  {usersPlural.select(summary.new_7d) === 'one'
                    ? 'новый'
                    : 'новых'}{' '}
                  за 7 дней
                </button>
              ) : (
                'новых за 7 дней нет'
              )}
            </>
          )
        }
        actions={
          !denied && (
            <Button variant="primary" icon={<IconPlus />} onClick={create}>
              Добавить аккаунт
            </Button>
          )
        }
      />
      <UsersList
        data={list.data}
        loading={list.loading}
        error={list.error}
        filters={filters}
        draft={draft}
        searchInput={searchInput}
        canChangeRoles={canChangeRoles}
        onSearch={setDraft}
        onClear={() => {
          setDraft('');
          updateParams((next) => {
            next.delete('q');
            next.delete('page');
          });
        }}
        onReset={resetFilters}
        onTab={(tab) =>
          updateParams((next) => {
            if (tab === 'all') next.delete('tab');
            else next.set('tab', tab);
            next.delete('page');
          })
        }
        onPage={(nextPage) =>
          updateParams((next) => {
            if (nextPage === 1) next.delete('page');
            else next.set('page', String(nextPage));
          })
        }
        onOpen={openCard}
        onRole={(user) => showDialog({ type: 'role', user, inDrawer: false })}
        onCopy={(email) => {
          void (async () => {
            try {
              await navigator.clipboard.writeText(email);
              notify('Email скопирован');
            } catch {
              notify('Не удалось скопировать email.', 'danger');
            }
          })();
        }}
        onCreate={create}
        onRetry={list.reload}
      />
      {filters.user && !denied && (
        <UserCardDrawer
          user={selected}
          loading={card.loading}
          error={card.error}
          canChangeRoles={canChangeRoles}
          dismissible={!busy}
          notifications={!operation ? overlayNotifications : undefined}
          onClose={closeCard}
          onRetry={card.reload}
          onRole={(user) => showDialog({ type: 'role', user, inDrawer: true })}
          onAi={(cabinet) => {
            if (filters.user)
              showDialog({ type: 'ai', cabinet, userId: filters.user });
          }}
        >
          {drawerUser && operation}
        </UserCardDrawer>
      )}
      {!drawerUser && operation}
      {!filters.user && !operation && overlayNotifications}
    </>
  );
}
