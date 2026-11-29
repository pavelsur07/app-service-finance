import { Navigate, Outlet, useLocation, useOutletContext } from 'react-router';
import { Alert } from '@vashfindir/ds';
import { useSession } from './SessionProvider';
import { SessionStatus } from '../shared/session/SessionStatus';
export function RequireSession() {
  const { state } = useSession();
  const { pathname, search } = useLocation();
  const context = useOutletContext();
  const login = new URLSearchParams({ returnTo: pathname + search });
  if (state.expired) login.set('reason', 'expired');
  if (state.status === 'anonymous')
    return <Navigate to={`/login?${login}`} replace />;
  if (!state.data) return <SessionStatus />;
  return (
    <>
      {state.error && (
        <Alert tone="danger" className="mb-4">
          {state.error}
        </Alert>
      )}
      <Outlet context={context} />
    </>
  );
}
