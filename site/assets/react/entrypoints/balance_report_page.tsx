import { ReportWidget } from '@/react/modules/balance/features/report/ReportWidget';
import type { ReportPageProps } from '@/react/modules/balance/features/report/report.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-report` на странице «Баланс» (templates/balance/index.html.twig). Только монтирование. */
mountIsland<ReportPageProps>('balance-report', 'Баланс', (props) => {
    const slots = {
        lead: document.querySelector<HTMLElement>('[data-report-lead]'),
        actions: document.querySelector<HTMLElement>('[data-report-actions]'),
    };

    return <ReportWidget {...props} slots={slots} />;
});
