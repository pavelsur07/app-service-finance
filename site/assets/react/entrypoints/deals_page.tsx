import { DealsWidget } from '@/react/modules/deals/features/deals-list/DealsWidget';
import type { DealsPageProps } from '@/react/modules/deals/features/deals-list/deals.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `deals-list` на странице «Сделки» (templates/deals/index.html.twig). Только монтирование. */
mountIsland<DealsPageProps>('deals-list', 'Сделки', (props) => (
    <DealsWidget {...props} />
));
