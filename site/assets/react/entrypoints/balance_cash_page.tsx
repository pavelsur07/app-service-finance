import { CashWidget } from '@/react/modules/balance/features/cash/CashWidget';
import type { CashPageProps } from '@/react/modules/balance/features/cash/CashWidget';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-cash` на странице «Проводки ДДС» (templates/balance/cash.html.twig). Только монтирование. */
mountIsland<CashPageProps>('balance-cash', 'Проводки ДДС', (props) => {
    const slots = {
        state: document.querySelector<HTMLElement>('[data-cash-state]'),
        notice: document.querySelector<HTMLElement>('[data-cash-notice]'),
    };

    return <CashWidget {...props} slots={slots} />;
});
