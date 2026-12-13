import { useState } from 'react';
import { Outlet, useLocation } from 'react-router';
import {
  AppShell,
  AppHeader,
  Sidebar,
  AppFooter,
  useSidebarState,
  type SidebarItem,
  type SidebarUser,
  IconHome,
  IconInfoCircle,
  IconShield,
  IconUserCircle,
} from '@vashfindir/ds';
import { NavigationLink } from '../shared/NavigationLink';
import { useSession } from './SessionProvider';
import styles from './App.module.css';

const items: readonly SidebarItem[] = [
  {
    id: 'admin-workspace',
    label: 'Администрирование',
    icon: <IconShield />,
    children: [
      { id: 'home', label: 'Главная', href: '/', icon: <IconHome /> },
      {
        id: 'about',
        label: 'О приложении',
        href: '/about',
        icon: <IconInfoCircle />,
      },
    ],
  },
];
const sessionItems: readonly SidebarItem[] = [
  ...items,
  {
    id: 'clients',
    label: 'Клиенты',
    icon: <IconUserCircle />,
    children: [
      { id: 'users', label: 'Пользователи', href: '/users' },
      { id: 'accounts', label: 'Аккаунты', href: '/accounts' },
    ],
  },
];

interface LayoutProps {
  user?: SidebarUser | undefined;
  onLogout?: (() => void) | undefined;
  workspace?: string | undefined;
  usersCount?: number | null;
  onUsersCount?: (total: number | null) => void;
}
function Layout({
  user,
  onLogout,
  workspace,
  usersCount,
  onUsersCount,
}: LayoutProps) {
  const sidebar = useSidebarState('vf.admin.sidebar');
  const { pathname } = useLocation();
  const title =
    pathname === '/'
      ? 'Административный интерфейс'
      : pathname === '/about'
        ? 'О приложении'
        : pathname === '/login'
          ? 'Вход'
          : pathname === '/accounts'
            ? 'Аккаунты'
            : 'Не найдено';
  return (
    <AppShell
      {...sidebar}
      header={
        <AppHeader
          brandLabel="Ваш Финдир"
          breadcrumbs={
            pathname === '/users'
              ? [{ label: 'Админка', href: '/' }, { label: 'Пользователи' }]
              : [{ label: title }]
          }
          renderLink={(props) => <NavigationLink {...props} />}
        />
      }
      sidebar={
        <Sidebar
          items={user ? sessionItems : items}
          activeId={
            pathname === '/'
              ? 'home'
              : pathname === '/about'
                ? 'about'
                : pathname === '/users'
                  ? 'users'
                  : pathname === '/accounts'
                    ? 'accounts'
                    : undefined
          }
          label="Административный интерфейс"
          user={user}
          onLogout={onLogout}
          workspace={workspace}
          anonymousAction={
            <NavigationLink
              href="/login"
              aria-current={pathname === '/login' ? 'page' : undefined}
            >
              Вход
            </NavigationLink>
          }
          renderLink={({ children, ...props }) => (
            <NavigationLink {...props}>
              {children}
              {props.href === '/users' &&
                usersCount != null &&
                !sidebar.collapsed && (
                  <span className="ml-auto rounded-sm bg-primary-tint px-1.5 text-xs font-bold text-primary tabular-nums">
                    {usersCount}
                  </span>
                )}
            </NavigationLink>
          )}
        />
      }
      footer={
        <AppFooter>
          <span>Ваш Финдир</span>
          <span className="ml-auto">Административный интерфейс</span>
        </AppFooter>
      }
    >
      <div className={styles.content}>
        <Outlet context={onUsersCount} />
      </div>
    </AppShell>
  );
}
// Public routes intentionally stay outside SessionProvider: no bootstrap/data calls.
export function PublicLayout() {
  return <Layout />;
}
export function SessionLayout() {
  const { store, state } = useSession();
  const [usersCount, setUsersCount] = useState<number | null>(null);
  return (
    <Layout
      usersCount={usersCount}
      onUsersCount={setUsersCount}
      user={
        state.data
          ? {
              name: state.data.user.email,
              detail: 'Административный интерфейс',
            }
          : undefined
      }
      onLogout={state.data ? () => void store.logout() : undefined}
    />
  );
}
