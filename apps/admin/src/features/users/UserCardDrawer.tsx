import {
  Alert,
  Button,
  Card,
  Chip,
  Drawer,
  EmptyState,
  Link,
  Toggle,
  formatDate,
  formatMoney,
} from '@vashfindir/ds';
import type { ReactNode } from 'react';
import { AiStatus, TariffStatus, UserAvatar } from './UserIndicators';
import type { UserCabinet, UserCard } from './types';
import { ApiError } from '../../shared/api';

interface UserCardDrawerProps {
  user: UserCard | null;
  loading: boolean;
  error: Error | null;
  canChangeRoles: boolean;
  dismissible: boolean;
  onClose: () => void;
  onRetry: () => void;
  onRole: (user: UserCard) => void;
  onAi: (cabinet: UserCabinet) => void;
  notifications?: ReactNode;
  children?: ReactNode;
}

const billingWarnings = {
  grace:
    'Оплата просрочена. После льготного периода кабинет перейдёт в режим «только чтение».',
  read_only: 'Тариф не оплачен — кабинет доступен только для чтения.',
};

interface CabinetCardProps {
  cabinet: UserCabinet;
  onAi: () => void;
}

function CabinetCard({ cabinet, onAi }: CabinetCardProps) {
  const { name, inn, owner, tariff, ai, links } = cabinet;
  const billingWarning =
    tariff.status === 'grace' || tariff.status === 'read_only'
      ? billingWarnings[tariff.status]
      : null;
  return (
    <Card flush className="overflow-hidden" aria-label={name}>
      <div className="flex items-start justify-between gap-3 px-4 py-3">
        <div>
          <h4 className="font-bold">{name}</h4>
          {inn && (
            <p className="mt-0.5 font-mono text-sm text-fg-muted">ИНН {inn}</p>
          )}
        </div>
        <Link href={links.modules} external>
          Модули
        </Link>
        <Chip>{owner ? 'Владелец' : 'Сотрудник'}</Chip>
      </div>
      <dl className="text-md">
        <div className="grid grid-cols-[minmax(8rem,1fr)_minmax(0,2fr)_auto] items-center gap-3 border-t border-line-soft px-4 py-2.5">
          <dt className="text-fg-secondary">Тариф</dt>
          <dd>
            <TariffStatus {...tariff} />
          </dd>
          <dd className="text-right">
            <Link href={links.billing} external>
              Биллинг
            </Link>
          </dd>
        </div>
        <div className="grid grid-cols-[minmax(8rem,1fr)_minmax(0,2fr)_auto] items-center gap-3 border-t border-line-soft px-4 py-2.5">
          <dt className="text-fg-secondary">ИИ-подсказки</dt>
          <dd>
            <Toggle
              label={<AiStatus state={ai.state} full />}
              aria-label={`ИИ-подсказки для ${name}`}
              aria-checked={ai.state !== 'off'}
              checked={ai.state !== 'off'}
              onChange={onAi}
            />
          </dd>
          <dd className="text-right">
            <Link href={links.ai} external>
              Запуски и лимиты
            </Link>
          </dd>
        </div>
      </dl>
      {(billingWarning ||
        ai.state === 'exhausted' ||
        ai.state === 'service_off') && (
        <div className="space-y-2 px-4 pb-3.5">
          {billingWarning && (
            <Alert tone={tariff.status === 'grace' ? 'warning' : 'danger'}>
              {billingWarning}
            </Alert>
          )}
          {ai.state === 'exhausted' && (
            <Alert tone="danger">
              <strong>
                {ai.monthly_limit_rub !== undefined
                  ? `Лимит ${formatMoney(ai.monthly_limit_rub, { fractionDigits: Number.isInteger(ai.monthly_limit_rub) ? 0 : 2 })} на ${new Intl.DateTimeFormat('ru-RU', { month: 'long', timeZone: 'Europe/Moscow' }).format(new Date())} исчерпан.`
                  : 'Общий лимит ИИ исчерпан.'}
              </strong>{' '}
              Новые подсказки не создаются до 1-го числа или до повышения
              лимита.
            </Alert>
          )}
          {ai.state === 'service_off' && (
            <Alert tone="warning">
              Подключён, но ИИ-сервис не настроен (URL или токен).
            </Alert>
          )}
        </div>
      )}
    </Card>
  );
}

export function UserCardDrawer({
  user,
  loading,
  error,
  canChangeRoles,
  dismissible,
  onClose,
  onRetry,
  onRole,
  onAi,
  notifications,
  children,
}: UserCardDrawerProps) {
  const forbidden = error instanceof ApiError && error.status === 403;
  return (
    <Drawer
      open
      onClose={onClose}
      dismissible={dismissible}
      aria-busy={loading || undefined}
      notifications={notifications}
      title={
        user ? (
          <span className="flex min-w-0 items-center gap-3">
            <UserAvatar email={user.email} large />
            <span className="truncate">{user.email}</span>
          </span>
        ) : (
          'Карточка пользователя'
        )
      }
      description={
        user && (
          <span className="block pl-14">
            Зарегистрирован {formatDate(user.created_at.slice(0, 10))}
            {user.is_me && (
              <strong className="text-fg-secondary"> · это вы</strong>
            )}
          </span>
        )
      }
    >
      {loading && !user && (
        <p role="status" className="text-fg-secondary">
          Загрузка карточки…
        </p>
      )}
      {error && (
        <Alert
          tone="danger"
          title={forbidden ? 'Нет доступа' : 'Не удалось открыть карточку'}
        >
          <div className="flex items-center justify-between gap-3">
            <span>{error.message}</span>
            {!forbidden &&
              !(error instanceof ApiError && error.status === 404) && (
                <Button variant="secondary" size="sm" onClick={onRetry}>
                  Повторить
                </Button>
              )}
          </div>
        </Alert>
      )}
      {user && (
        <div className="space-y-6">
          <section>
            <h3 className="mb-2 text-xs font-bold tracking-caps text-fg-tertiary uppercase">
              Роль в системе
            </h3>
            <Card className="flex items-center justify-between gap-3 px-4 py-3">
              <div className="min-w-0">
                <p className="font-semibold">{user.role_label}</p>
                {canChangeRoles && user.is_me && (
                  <p className="text-sm text-fg-secondary">
                    Свою роль изменить нельзя — попросите другого
                    супер-администратора
                  </p>
                )}
                {canChangeRoles && !user.is_me && !user.can_change_role && (
                  <p className="text-sm text-fg-secondary">
                    Права супер-администратора меняются только консольной
                    командой.
                  </p>
                )}
              </div>
              {canChangeRoles && (
                <Button
                  variant="secondary"
                  size="sm"
                  disabled={!user.can_change_role}
                  onClick={() => onRole(user)}
                >
                  Изменить
                </Button>
              )}
            </Card>
          </section>
          <section>
            <h3 className="mb-2 text-xs font-bold tracking-caps text-fg-tertiary uppercase">
              {user.cabinets.some((c) => c.owner) && (
                <Link href={'/accounts?id=' + user.id}>Аккаунт владельца</Link>
              )}
              Кабинеты · {user.cabinets.length}
            </h3>
            {user.cabinets.length === 0 ? (
              <EmptyState
                title="Не состоит ни в одном кабинете"
                headingLevel={3}
                className="rounded-lg border border-dashed border-line"
              >
                Аккаунт создан, но компания не заведена или пользователя удалили
                из кабинета. Он может войти и создать компанию сам.
              </EmptyState>
            ) : (
              <div className="space-y-3">
                {user.cabinets.map((cabinet) => (
                  <CabinetCard
                    key={cabinet.id}
                    cabinet={cabinet}
                    onAi={() => onAi(cabinet)}
                  />
                ))}
              </div>
            )}
          </section>
        </div>
      )}
      {children}
    </Drawer>
  );
}
