import { AutoRulesPage } from '@/react/modules/cash/features/auto-rules/AutoRulesPage';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `cash-auto-rules` раздела «Автоправила ДДС»: страница — `data-page`, пропсы — `data-props`. Только монтирование. */
mountIsland<unknown>('cash-auto-rules', 'Автоправила ДДС', (props, page) => (
    page === undefined ? null : <AutoRulesPage page={page} props={props} />
));
