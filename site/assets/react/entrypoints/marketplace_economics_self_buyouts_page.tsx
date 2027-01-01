import '@/styles/pages/marketplace-economics.css';
import { SelfBuyoutsWidget } from '@/react/modules/marketplace-economics/features/self-buyouts/SelfBuyoutsWidget';
import type { SelfBuyoutsPageProps } from '@/react/modules/marketplace-economics/features/self-buyouts/self-buyouts.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `marketplace-economics-self-buyouts` (templates/marketplace_economics/self_buyouts.html.twig). Только монтирование. */
mountIsland<SelfBuyoutsPageProps>('marketplace-economics-self-buyouts', 'Самовыкупы', (props) => (
    <SelfBuyoutsWidget {...props} />
));
