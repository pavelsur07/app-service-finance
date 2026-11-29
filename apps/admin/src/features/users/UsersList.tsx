import {
  Alert,
  Button,
  Card,
  Chip,
  DropdownMenu,
  EmptyState,
  InputGroup,
  Pagination,
  Table,
  Tabs,
  formatDate,
  type DropdownMenuItem,
} from '@vashfindir/ds';
import { useState, type MouseEvent, type RefObject } from 'react';
import { ApiError } from '../../shared/api';
import { AiStatus, TariffStatus, UserAvatar } from './UserIndicators';
import {
  userTabs,
  type UserFilters,
  type UserRow,
  type UserTab,
  type UsersPageData,
} from './types';

interface UsersListProps {
  data: UsersPageData | null;
  error: Error | null;
  loading: boolean;
  filters: UserFilters;
  draft: string;
  searchInput: RefObject<HTMLInputElement | null>;
  canChangeRoles: boolean;
  onSearch: (value: string) => void;
  onClear: () => void;
  onReset: (all: boolean) => void;
  onTab: (tab: UserTab) => void;
  onPage: (page: number) => void;
  onOpen: (id: string, opener: HTMLElement | null) => void;
  onRole: (user: UserRow) => void;
  onCopy: (email: string) => void;
  onCreate: () => void;
  onRetry: () => void;
}

const cabinPlural = new Intl.PluralRules('ru-RU');

function cabinetCount(count: number) {
  const form = cabinPlural.select(count);
  return `${count} ${form === 'one' ? 'кабинет' : form === 'few' ? 'кабинета' : 'кабинетов'}`;
}

function rowTrigger(event: MouseEvent<HTMLTableRowElement>) {
  if (event.target instanceof Element && event.target.closest('button, a'))
    return null;
  return event.currentTarget.querySelector<HTMLButtonElement>(
    '[data-user-email]',
  );
}

export function UsersList(props: UsersListProps) {
  const { data, error, loading, filters, draft, searchInput } = props;
  if (error instanceof ApiError && error.status === 403) {
    return (
      <Alert tone="danger" title="Нет доступа">
        {error.message}
      </Alert>
    );
  }
  const filtered =
    filters.tab !== 'all' || filters.q.trim().length >= 2 || filters.newOnly;
  const content = (
    <>
      {error && (
        <Alert
          tone="danger"
          title="Не удалось загрузить пользователей"
          className="mx-5 mb-3"
        >
          <div className="flex items-center justify-between gap-3">
            <span>{error.message}</span>
            <Button variant="secondary" size="sm" onClick={props.onRetry}>
              Повторить
            </Button>
          </div>
        </Alert>
      )}
      <UsersTable {...props} />
      {data && !loading && !error && data.data.length === 0 && (
        <EmptyState
          title={filtered ? 'Никого не нашли' : 'Пока нет пользователей'}
          icon={<span className="users-search-icon" />}
          className="py-12"
          action={
            <Button
              variant="secondary"
              onClick={filtered ? () => props.onReset(true) : props.onCreate}
            >
              {filtered ? 'Сбросить фильтры' : 'Добавить аккаунт'}
            </Button>
          }
        >
          {filtered ? 'Измените запрос или сбросьте фильтры.' : undefined}
        </EmptyState>
      )}
      {data && (data.meta.total > 0 || filtered) && (
        <div className="flex items-center justify-between border-t border-line-soft bg-surface-row-hover px-5">
          {filtered && (
            <p className="text-md text-fg-secondary">
              Найдено:{' '}
              <strong className="text-fg-strong">{data.meta.total}</strong>
            </p>
          )}
          <Pagination
            page={data.meta.page}
            pageSize={data.meta.per_page}
            total={data.meta.total}
            onPageChange={props.onPage}
            className={`flex-1 border-0 px-0 ${filtered ? 'justify-end [&>p]:hidden' : ''}`}
          />
        </div>
      )}
    </>
  );

  return (
    <Card flush className="relative overflow-hidden">
      <div className="flex flex-wrap items-center justify-end gap-2 px-5 pt-4 min-[85rem]:absolute min-[85rem]:top-0 min-[85rem]:right-0">
        {loading && (
          <span role="status" className="sr-only">
            Загрузка пользователей
          </span>
        )}
        <div className="w-75 max-w-full">
          <InputGroup
            type="search"
            name="q"
            ref={searchInput}
            aria-label="Поиск пользователей"
            placeholder="Email, кабинет или ИНН"
            value={draft}
            onChange={(event) => props.onSearch(event.currentTarget.value)}
            onClear={props.onClear}
            clearable
            maxLength={100}
            icon={
              <span
                className={loading ? 'users-loading-icon' : 'users-search-icon'}
              />
            }
            suffix={
              !draft ? (
                <kbd className="rounded-sm border border-line px-1.5 font-mono text-xs">
                  /
                </kbd>
              ) : undefined
            }
          />
        </div>
        {(draft || filters.newOnly) && (
          <Button variant="ghost" onClick={() => props.onReset(false)}>
            Сбросить
          </Button>
        )}
      </div>
      <Tabs
        className="users-tabs pt-3 min-[85rem]:pt-4"
        label="Группы пользователей"
        items={userTabs.map((tab) => ({
          ...tab,
          count: data?.counts[tab.id],
          content: tab.id === filters.tab ? content : undefined,
        }))}
        value={filters.tab}
        onChange={(selected) => {
          const tab = userTabs.find(({ id }) => id === selected);
          if (tab) props.onTab(tab.id);
        }}
      />
    </Card>
  );
}

function UsersTable({
  data,
  loading,
  filters,
  canChangeRoles,
  onOpen,
  onRole,
  onCopy,
}: UsersListProps) {
  const [menu, setMenu] = useState<string | null>(null);
  return (
    <Table
      caption="Зарегистрированные пользователи"
      aria-busy={loading}
      className="users-table"
    >
      <thead className="whitespace-nowrap">
        <tr>
          <th scope="col" className="w-1/4 pl-5">
            Пользователь
          </th>
          <th scope="col" className="w-1/6">
            Кабинет
          </th>
          <th scope="col" className="w-px">
            Тариф
          </th>
          <th scope="col" className="w-px">
            ИИ
          </th>
          <th scope="col" className="w-px">
            Роль
          </th>
          <th
            scope="col"
            className="w-px"
            aria-sort="descending"
            data-align="right"
          >
            Регистрация <span aria-hidden="true">↓</span>
          </th>
          <th scope="col" className="w-px">
            <span className="sr-only">Действия</span>
          </th>
        </tr>
      </thead>
      <tbody className={loading && data ? 'opacity-60' : undefined}>
        {loading &&
          !data &&
          /* TODO(ds): использовать строки Skeleton для Table, когда появятся в ДС. */
          Array.from({ length: 8 }, (_, index) => (
            <tr key={index} aria-hidden="true">
              {Array.from({ length: 7 }, (_, column) => (
                <td key={column}>
                  <span className="block h-3 w-3/4 rounded-sm bg-surface-subtle" />
                </td>
              ))}
            </tr>
          ))}
        {data?.data.map((row) => {
          const blocked = row.is_me || row.roles.includes('ROLE_SUPER_ADMIN');
          const items: DropdownMenuItem[] = [
            {
              id: 'open',
              label: 'Открыть карточку',
              onSelect: () =>
                onOpen(
                  row.id,
                  document.activeElement instanceof HTMLElement
                    ? document.activeElement
                    : null,
                ),
            },
            ...(canChangeRoles
              ? [
                  {
                    id: 'role',
                    label: 'Изменить роль',
                    onSelect: () => onRole(row),
                    disabled: blocked,
                    ...(blocked
                      ? { shortcut: row.is_me ? 'Свой аккаунт' : 'Супер-админ' }
                      : {}),
                  },
                ]
              : []),
            { id: 'separator', separator: true },
            {
              id: 'copy',
              label: 'Скопировать email',
              onSelect: () => onCopy(row.email),
            },
          ];
          return (
            <tr
              key={row.id}
              data-user-id={row.id}
              data-selected={filters.user === row.id || undefined}
              className="users-row cursor-pointer [&>td]:align-middle"
              onClick={(event) => {
                const opener = rowTrigger(event);
                if (opener) onOpen(row.id, opener);
              }}
            >
              <td className="pl-5">
                <div className="flex items-center gap-2.5 [contain:inline-size]">
                  <UserAvatar email={row.email} />
                  <div className="flex min-w-0 flex-wrap items-center gap-x-1 gap-y-0.5">
                    <button
                      type="button"
                      data-user-email
                      className="ds-link ds-link-inline min-w-0 max-w-full text-left font-bold"
                      title={row.email}
                      onClick={(event) => onOpen(row.id, event.currentTarget)}
                    >
                      <span className="block truncate">{row.email}</span>
                    </button>
                    {(row.is_me || row.is_new) && (
                      <span className="inline-flex shrink-0 gap-1 whitespace-nowrap">
                        {row.is_me && <Chip>вы</Chip>}
                        {row.is_new && (
                          <Chip className="bg-success-bg text-success-text">
                            новый
                          </Chip>
                        )}
                      </span>
                    )}
                  </div>
                </div>
              </td>
              <td>
                {row.first_cabinet ? (
                  <>
                    <div
                      className="truncate font-semibold [contain:inline-size]"
                      title={row.first_cabinet.name}
                    >
                      {row.first_cabinet.name}
                    </div>
                    {row.first_cabinet.inn && (
                      <div className="font-mono text-xs whitespace-nowrap text-fg-muted">
                        ИНН {row.first_cabinet.inn}
                      </div>
                    )}
                    {row.cabinets_total > 1 && (
                      <div className="text-xs whitespace-nowrap text-fg-secondary">
                        и ещё {cabinetCount(row.cabinets_total - 1)}
                      </div>
                    )}
                  </>
                ) : (
                  <span className="whitespace-nowrap text-fg-muted">
                    Без кабинета
                  </span>
                )}
              </td>
              <td>
                <TariffStatus {...row.tariff_summary} compact />
              </td>
              <td className="whitespace-nowrap max-[90rem]:text-sm">
                <AiStatus state={row.ai_summary.state} count={row.ai_summary} />
              </td>
              <td
                className={
                  row.role_label === 'Без роли' ? 'text-fg-muted' : undefined
                }
              >
                <div className="w-max max-w-40 wrap-break-word max-[90rem]:max-w-34 max-[90rem]:text-sm">
                  {row.role_label}
                </div>
              </td>
              <td data-align="right" className="whitespace-nowrap">
                {formatDate(row.created_at.slice(0, 10))}
              </td>
              <td className="pr-3">
                <DropdownMenu
                  trigger="Действия с пользователем"
                  triggerProps={{
                    'aria-label': `Действия: ${row.email}`,
                    size: 'sm',
                    iconOnly: true,
                    icon: <span className="text-lg">⋮</span>,
                  }}
                  items={items}
                  open={menu === row.id}
                  onOpenChange={(open) => setMenu(open ? row.id : null)}
                />
              </td>
            </tr>
          );
        })}
      </tbody>
    </Table>
  );
}
