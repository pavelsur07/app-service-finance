import { FunnelWidget } from '@/react/modules/marketplace-funnel/features/funnel/FunnelWidget';
import type { FunnelPageProps } from '@/react/modules/marketplace-funnel/features/funnel/funnel.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `marketplace-funnel` на странице «Воронка продаж» (templates/marketplace_funnel/index.html.twig). Только монтирование. */
mountIsland<FunnelPageProps>('marketplace-funnel', 'Воронка продаж', (props) => (
    <FunnelWidget {...props} />
));
