import {
  Alert,
  Button,
  Checkbox,
  ConfirmDialog,
  FormField,
  Input,
  InputGroup,
  Modal,
  Radio,
  type RadioProps,
} from '@vashfindir/ds';
import {
  useEffect,
  useId,
  useRef,
  type FormEvent,
  type ReactNode,
} from 'react';
import { ApiError } from '../../shared/api';
import type {
  AccountInput,
  AssignableRole,
  UserCabinet,
  UserIdentity,
} from './types';

interface DialogProps {
  busy: boolean;
  onClose: () => void;
  notifications?: ReactNode;
}

interface RadioCardProps extends Omit<RadioProps, 'label'> {
  title: string;
  description: string;
}

// TODO(ds): использовать вариант Radio card, когда он появится в пакете.
function RadioCard({ title, description, ...props }: RadioCardProps) {
  return (
    <Radio
      {...props}
      className="w-full rounded-lg border border-line bg-surface-card px-3 py-2.5 has-checked:border-primary-border has-checked:bg-primary-tint"
      label={
        <span>
          <span className="block font-bold text-fg-strong">{title}</span>
          <span className="block text-sm text-fg-secondary">{description}</span>
        </span>
      }
    />
  );
}

const roleOptions: {
  role: AssignableRole;
  title: string;
  description: string;
}[] = [
  {
    role: 'ROLE_COMPANY_OWNER',
    title: 'Владелец компании',
    description: 'Управляет своими кабинетами, сотрудниками и оплатой',
  },
  {
    role: 'ROLE_COMPANY_USER',
    title: 'Сотрудник компании',
    description: 'Работает в кабинетах, куда его пригласили',
  },
  {
    role: 'ROLE_ADMIN',
    title: 'Администратор',
    description: 'Доступ к этой админке: пользователи, тарифы, ИИ, справочники',
  },
  {
    role: null,
    title: 'Без роли',
    description: 'Может войти, но не видит данных кабинетов',
  },
];

interface RoleDialogProps extends DialogProps {
  user: UserIdentity;
  onSave: (role: AssignableRole) => void;
}

export function RoleDialog({
  user,
  onSave,
  busy,
  onClose,
  notifications,
}: RoleDialogProps) {
  const id = useId();
  const selected =
    ['ROLE_ADMIN', 'ROLE_COMPANY_OWNER', 'ROLE_COMPANY_USER'].find((role) =>
      user.roles.includes(role),
    ) ?? null;
  const checked = useRef<HTMLInputElement>(null);
  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const role = new FormData(event.currentTarget).get('role');
    onSave(
      roleOptions.find((item) => (item.role ?? '') === role)?.role ?? null,
    );
  };
  return (
    <Modal
      open
      title="Роль в системе"
      description={user.email}
      onClose={onClose}
      initialFocusRef={checked}
      dismissible={!busy}
      aria-busy={busy}
      notifications={notifications}
      footer={
        <>
          <Button variant="secondary" disabled={busy} onClick={onClose}>
            Отмена
          </Button>
          <Button variant="primary" type="submit" form={id} disabled={busy}>
            Сохранить
          </Button>
        </>
      }
    >
      <form id={id} onSubmit={submit}>
        <fieldset className="space-y-2" disabled={busy}>
          <legend className="sr-only">Роль</legend>
          {roleOptions.map(({ role, title, description }) => (
            <RadioCard
              key={title}
              ref={selected === role ? checked : undefined}
              name="role"
              value={role ?? ''}
              title={title}
              description={description}
              defaultChecked={selected === role}
            />
          ))}
        </fieldset>
        <p className="mt-3 text-sm text-fg-secondary">
          Права супер-администратора выдаются и снимаются только консольной
          командой.
        </p>
      </form>
    </Modal>
  );
}

interface AiDialogProps extends DialogProps {
  cabinet: UserCabinet;
  onConfirm: () => void;
}

export function AiDialog({
  cabinet,
  onConfirm,
  busy,
  onClose,
  notifications,
}: AiDialogProps) {
  const enabled = cabinet.ai.state !== 'off';
  return (
    <ConfirmDialog
      open
      title={enabled ? 'Отключить ИИ?' : 'Подключить ИИ?'}
      description={
        enabled
          ? `Кабинет «${cabinet.name}» перестанет получать ИИ-подсказки. Уже показанные подсказки останутся.`
          : `Кабинет «${cabinet.name}» попадёт в ближайший запуск ИИ (в :25 каждого часа): операции без статьи за 90 дней уйдут в платные запросы к LLM. Лимит — 500 ₽ в месяц, изменить можно на странице «Запуски и лимиты».`
      }
      destructive={enabled}
      confirmLabel={enabled ? 'Отключить' : 'Подключить'}
      onConfirm={onConfirm}
      onClose={onClose}
      busy={busy}
      notifications={notifications}
    />
  );
}

interface CreateAccountDialogProps extends DialogProps {
  error: Error | null;
  onSubmit: (value: AccountInput) => void;
  onFieldEdit: () => void;
}

export function CreateAccountDialog({
  error,
  busy,
  onClose,
  onSubmit,
  onFieldEdit,
  notifications,
}: CreateAccountDialogProps) {
  const id = useId();
  const email = useRef<HTMLInputElement>(null);
  const form = useRef<HTMLFormElement>(null);
  const fields = error instanceof ApiError ? error.fields : undefined;
  const profileError = fields?.businessProfile;
  useEffect(() => {
    if (fields)
      form.current
        ?.querySelector<HTMLElement>('[aria-invalid="true"]')
        ?.focus();
  }, [fields]);

  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const values = new FormData(event.currentTarget);
    onSubmit({
      email: String(values.get('email') ?? ''),
      companyName: String(values.get('companyName') ?? ''),
      password: String(values.get('password') ?? ''),
      modules: values.getAll('modules').map(String),
      businessProfile:
        values.get('businessProfile') === 'UNIVERSAL'
          ? 'UNIVERSAL'
          : 'MARKETPLACE',
    });
  };
  return (
    <Modal
      open
      title="Добавить аккаунт"
      description="Создаёт пользователя-владельца и его компанию"
      onClose={onClose}
      initialFocusRef={email}
      dismissible={!busy}
      aria-busy={busy}
      notifications={notifications}
      footer={
        <>
          <Button variant="secondary" disabled={busy} onClick={onClose}>
            Отмена
          </Button>
          <Button variant="primary" type="submit" form={id} disabled={busy}>
            Создать аккаунт
          </Button>
        </>
      }
    >
      <form
        id={id}
        ref={form}
        onSubmit={submit}
        onChange={onFieldEdit}
        noValidate
      >
        {error && (
          <Alert tone="danger" className="mb-4">
            {error.message}
          </Alert>
        )}
        <fieldset className="space-y-4" disabled={busy}>
          <FormField label="Email" error={fields?.email}>
            <Input
              ref={email}
              name="email"
              inputMode="email"
              autoComplete="email"
              placeholder="name@company.ru"
              error={Boolean(fields?.email)}
            />
          </FormField>
          <FormField label="Название компании" error={fields?.companyName}>
            <Input
              name="companyName"
              placeholder="ООО «Ромашка»"
              error={Boolean(fields?.companyName)}
            />
          </FormField>
          <FormField
            label="Временный пароль"
            helper="Передайте пользователю отдельно."
            error={fields?.password}
          >
            <InputGroup
              name="password"
              type="password"
              autoComplete="new-password"
              placeholder="Не короче 8 символов"
              error={Boolean(fields?.password)}
            />
          </FormField>
          <fieldset className="space-y-2">
            <legend className="form-label mb-2">Как продаёт</legend>
            <RadioCard
              name="businessProfile"
              value="MARKETPLACE"
              title="Маркетплейсы и e-com"
              description="Wildberries, Ozon или свой интернет-магазин"
              defaultChecked
              error={Boolean(profileError)}
              aria-describedby={
                profileError ? `${id}-profile-error` : undefined
              }
            />
            <RadioCard
              name="businessProfile"
              value="UNIVERSAL"
              title="Базовый"
              description="Другой бизнес: услуги, опт, розница, производство"
              error={Boolean(profileError)}
              aria-describedby={
                profileError ? `${id}-profile-error` : undefined
              }
            />
            {profileError && (
              <p className="form-error" id={`${id}-profile-error`}>
                {profileError}
              </p>
            )}
          </fieldset>
          <fieldset>
            <legend className="form-label mb-2">Подключённые модули</legend>
            <div className="grid gap-2 sm:grid-cols-2">
              {Object.entries({
                marketplace: 'Маркетплейсы',
                moysklad: 'МойСклад',
                onec: '1С',
                deals: 'Сделки',
                loans: 'Кредиты',
              }).map(([code, label]) => (
                <Checkbox
                  key={code}
                  name="modules"
                  value={code}
                  label={label}
                  defaultChecked
                />
              ))}
            </div>
            {fields?.modules && <p className="form-error">{fields.modules}</p>}
          </fieldset>
        </fieldset>
      </form>
    </Modal>
  );
}
