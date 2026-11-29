import { useState } from 'react';
import { Outlet, useLocation, useNavigate } from 'react-router';
import {
  Alert,
  AppShell,
  AppHeader,
  Sidebar,
  AppFooter,
  useSidebarState,
  type SidebarItem,
  IconHome,
  IconInfoCircle,
  IconUserCircle,
} from '@vashfindir/ds';
import { NavigationLink } from '../shared/NavigationLink';
import { useSession } from './SessionProvider';
import styles from './App.module.css';

const items: readonly SidebarItem[] = [
  {
    id: 'account-workspace',
    label: 'Кабинет',
    icon: <IconUserCircle />,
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
export function AccountLayout() {
  const { pathname } = useLocation();
  const navigate = useNavigate();
  const { state, store } = useSession();
  const sidebar = useSidebarState('vf.account.sidebar');
  const [hasShownShell, setHasShownShell] = useState(false);
  const home = pathname === '/';
  const about = pathname === '/about';

  // Keep the standalone session check for a direct visit to the protected page.
  if (!hasShownShell) {
    if (home && !state.data)
      return (
        <main className="mx-auto max-w-lg p-4">
          <Outlet />
        </main>
      );
    setHasShownShell(true);
  }

  const logout = async () => {
    await store.logout();
    if (store.getSnapshot().status === 'anonymous')
      void navigate('/login?returnTo=%2F', { replace: true });
  };
  const title = home
    ? 'Клиентский кабинет'
    : about
      ? 'О приложении'
      : 'Не найдено';
  return (
    <AppShell
      {...sidebar}
      header={
        <AppHeader
          brandLabel="Ваш Финдир"
          breadcrumbs={[{ label: title }]}
          renderLink={(props) => <NavigationLink {...props} />}
        />
      }
      sidebar={
        <Sidebar
          items={items}
          activeId={home ? 'home' : about ? 'about' : undefined}
          autoExpandActiveGroups={false}
          label="Клиентский кабинет"
          user={
            state.data
              ? { name: state.data.user.email, detail: 'Клиентский кабинет' }
              : undefined
          }
          onLogout={state.data ? () => void logout() : undefined}
          workspace={state.data?.active_company?.name}
          anonymousAction={<NavigationLink href="/login">Вход</NavigationLink>}
          renderLink={(props) => <NavigationLink {...props} />}
        />
      }
      footer={
        <AppFooter>
          <span>Ваш Финдир</span>
          <span className="ml-auto">Клиентский кабинет</span>
        </AppFooter>
      }
    >
      <div className={styles.content}>
        {state.error &&
          state.status !== 'anonymous' &&
          (state.data || !home) && (
            <Alert tone="danger" className="mb-4">
              {state.error}
            </Alert>
          )}
        <Outlet />
      </div>
    </AppShell>
  );
}
