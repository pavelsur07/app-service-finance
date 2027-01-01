import type { DealCardPageProps } from '@/react/modules/deals/features/deal-card/dealCard.types';
import { DealCardWidget } from '@/react/modules/deals/features/deal-card/DealCardWidget';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `deal-card` на странице сделки (templates/deals/show.html.twig). Только монтирование. */
mountIsland<DealCardPageProps>('deal-card', 'Карточка сделки', (props) => (
    <DealCardWidget {...props} />
));
