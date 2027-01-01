import { ChargeTypeFormWidget } from '@/react/modules/deals/features/charge-type-form/ChargeTypeFormWidget';
import type { ChargeTypeFormProps } from '@/react/modules/deals/features/charge-type-form/ChargeTypeFormWidget';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `charge-type-form` на странице «Тип расходов» (templates/deals/charge_types/form.html.twig). Только монтирование. */
mountIsland<ChargeTypeFormProps>('charge-type-form', 'Тип расходов', (props) => (
    <ChargeTypeFormWidget {...props} />
));
