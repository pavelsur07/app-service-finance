import { LoadState as SharedLoadState } from '@/react/shared/ui/LoadState';
import type { LoadStateProps as SharedLoadStateProps } from '@/react/shared/ui/LoadState';
import { ROUTES } from './routes';

export { BlockSkeleton } from '@/react/shared/ui/LoadState';

export type LoadStateProps<T> = Omit<SharedLoadStateProps<T>, 'notFound'> & Partial<Pick<SharedLoadStateProps<T>, 'notFound'>>;

/** Состояния загрузки страниц ДДС: когда записи нет, по умолчанию ведёт к списку правил. */
export function LoadState<T>(props: LoadStateProps<T>): JSX.Element {
    return <SharedLoadState notFound={{ href: ROUTES.index(), label: 'К списку правил' }} {...props} />;
}
