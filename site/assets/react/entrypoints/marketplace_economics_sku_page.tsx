import '@/styles/pages/marketplace-economics.css';
import { SkuEconomicsWidget } from '@/react/modules/marketplace-economics/features/sku-economics/SkuEconomicsWidget';
import type { SkuEconomicsPageProps } from '@/react/modules/marketplace-economics/features/sku-economics/sku-economics.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `marketplace-economics-sku` на странице «Экономика SKU» (templates/marketplace_economics/sku.html.twig). Только монтирование. */
mountIsland<SkuEconomicsPageProps>('marketplace-economics-sku', 'Экономика SKU', (props) => (
    <SkuEconomicsWidget {...props} />
));
