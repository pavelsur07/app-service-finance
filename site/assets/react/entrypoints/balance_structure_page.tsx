import '@/styles/components/category-tree.css';
import { BalanceStructureWidget } from '@/react/modules/balance/features/structure/BalanceStructureWidget';
import type { BalanceStructurePageProps } from '@/react/modules/balance/features/structure/structure.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-structure` на странице «Статьи баланса» (templates/balance_structure/index.html.twig). Только монтирование. */
mountIsland<BalanceStructurePageProps>('balance-structure', 'Статьи баланса', (props) => (
    <BalanceStructureWidget {...props} />
));
