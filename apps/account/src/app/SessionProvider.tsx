import {
  createContext,
  useContext,
  useEffect,
  useState,
  useSyncExternalStore,
} from 'react';
import { Outlet, useMatch } from 'react-router';
import { createSessionPresentation } from '../shared/session/presentation';
const SessionContext = createContext<ReturnType<
  typeof createSessionPresentation
> | null>(null);
export function SessionProvider() {
  const [store] = useState(() => createSessionPresentation());
  const home = useMatch('/');
  const login = useMatch('/login');
  const shouldRefresh = Boolean(home || login);

  useEffect(() => {
    if (shouldRefresh) void store.refresh();
  }, [shouldRefresh, store]);
  useEffect(() => {
    const focus = () => {
      if (store.getSnapshot().status === 'authenticated') void store.refresh();
    };
    window.addEventListener('focus', focus);
    return () => {
      window.removeEventListener('focus', focus);
      store.cancel();
    };
  }, [store]);
  return (
    <SessionContext.Provider value={store}>
      <Outlet />
    </SessionContext.Provider>
  );
}
export function useSession() {
  const store = useContext(SessionContext);
  if (!store) throw new Error('SessionProvider is required');
  return {
    store,
    state: useSyncExternalStore(store.subscribe, store.getSnapshot),
  };
}
