import { BrowserRouter, Route, Routes } from 'react-router';
import { ErrorBoundary } from '@vashfindir/ds';
import { HomePage } from '../pages/HomePage';
import { AboutPage } from '../pages/AboutPage';
import { NotFoundPage } from '../pages/NotFoundPage';
import { SessionProvider } from './SessionProvider';
import { RequireSession } from './RequireSession';
import { LoginPage } from '../pages/LoginPage';
import { AccountLayout } from './Layout';

export function App() {
  return (
    <ErrorBoundary>
      <BrowserRouter>
        <Routes>
          <Route element={<SessionProvider />}>
            <Route path="/login" element={<LoginPage />} />
            <Route element={<AccountLayout />}>
              <Route element={<RequireSession />}>
                <Route index element={<HomePage />} />
              </Route>
              <Route path="/about" element={<AboutPage />} />
              <Route path="*" element={<NotFoundPage />} />
            </Route>
          </Route>
        </Routes>
      </BrowserRouter>
    </ErrorBoundary>
  );
}
