import { Avatar, StatusPill } from '@vashfindir/ds';
import type { AiState, TariffState } from './types';

const tariffTones = {
  active: 'success',
  grace: 'warning',
  read_only: 'danger',
  none: 'neutral',
} as const;

interface TariffStatusProps {
  status: TariffState;
  label: string;
  compact?: boolean;
}

// В узкой колонке списка «Льготный период · до …» не помещается в одну строку;
// полная подпись остаётся в title и в карточке пользователя.
function compactLabel(status: TariffState, label: string) {
  return status === 'grace'
    ? label.replace(/^Льготный период · /, 'Льготный ')
    : label;
}

export function TariffStatus({ status, label, compact }: TariffStatusProps) {
  const short = compact ? compactLabel(status, label) : label;
  return (
    <StatusPill tone={tariffTones[status]}>
      {compact ? (
        <bdi
          className="w-max max-w-50 leading-tight wrap-break-word"
          title={short === label ? undefined : label}
        >
          {short}
        </bdi>
      ) : (
        label
      )}
    </StatusPill>
  );
}

const aiStates = {
  on: { short: 'Вкл', full: 'Подключён', color: 'text-success-text' },
  off: { short: 'Выкл', full: 'Не подключён', color: 'text-fg-muted' },
  exhausted: {
    short: 'Лимит исчерпан',
    full: 'Подключён · лимит исчерпан',
    color: 'text-danger-text',
  },
  service_off: {
    short: 'Вкл · сервис выключен',
    full: 'Подключён · сервис выключен',
    color: 'text-warning-text',
  },
};

interface AiStatusProps {
  state: AiState;
  full?: boolean;
  count?: { on: number; total: number };
}

// TODO(ds): использовать вариант StatusPill с точкой без заливки.
export function AiStatus({ state, full, count }: AiStatusProps) {
  const { short, full: description, color } = aiStates[state];
  const multiple = count && count.total > 1;
  return (
    <span
      className={`inline-flex items-center gap-1.5 font-semibold ${color}`}
      title={multiple ? short : undefined}
    >
      <span
        className="size-1.5 shrink-0 rounded-full bg-current"
        aria-hidden="true"
      />
      {multiple ? (
        <>
          {count.on} из {count.total}
          <span className="sr-only"> · {short}</span>
        </>
      ) : full ? (
        description
      ) : (
        short
      )}
    </span>
  );
}

interface UserAvatarProps {
  email: string;
  large?: boolean;
}

export function UserAvatar({ email, large = false }: UserAvatarProps) {
  const initials = Array.from(email.split('@')[0] ?? '')
    .slice(0, 2)
    .join(' ');
  return (
    <Avatar
      name={initials}
      aria-hidden="true"
      tone="tint"
      size={large ? 'lg' : 'md'}
      className={large ? 'size-11 text-sm' : ''}
    />
  );
}
