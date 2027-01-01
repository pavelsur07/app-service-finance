import { ChargeTypesWidget } from '@/react/modules/deals/features/charge-types/ChargeTypesWidget';
import type { ChargeTypesPageProps } from '@/react/modules/deals/features/charge-types/chargeTypes.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `charge-types` на странице «Типы расходов» (templates/deals/charge_types/index.html.twig). Только монтирование. */
mountIsland<ChargeTypesPageProps>('charge-types', 'Типы расходов', (props) => (
    <ChargeTypesWidget {...props} />
));
