import { DealFormWidget } from '@/react/modules/deals/features/deal-form/DealFormWidget';
import type { DealFormProps } from '@/react/modules/deals/features/deal-form/DealFormWidget';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `deal-form` на странице «Сделка» (templates/deals/form.html.twig). Только монтирование. */
mountIsland<DealFormProps>('deal-form', 'Сделка', (props) => (
    <DealFormWidget {...props} />
));
