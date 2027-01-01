import { JournalWidget } from '@/react/modules/balance/features/journal/JournalWidget';
import type { JournalPageProps } from '@/react/modules/balance/features/journal/journal.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-journal` на странице «Документы баланса» (templates/balance/journal.html.twig). Только монтирование. */
mountIsland<JournalPageProps>('balance-journal', 'Документы баланса', (props) => (
    <JournalWidget {...props} noticeSlot={document.querySelector<HTMLElement>('[data-journal-notice]')} />
));
