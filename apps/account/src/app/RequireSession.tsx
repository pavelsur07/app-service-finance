import { Navigate, Outlet } from 'react-router';
import { useSession } from './SessionProvider';
import { SessionStatus } from '../shared/session/SessionStatus';
export function RequireSession() {
  const { state } = useSession();
  if (state.status === 'anonymous')
    return (
      <Navigate
        to={`/login?returnTo=%2F${state.expired ? '&reason=expired' : ''}`}
        replace
      />
    );
  return state.data ? <Outlet /> : <SessionStatus />;
}
