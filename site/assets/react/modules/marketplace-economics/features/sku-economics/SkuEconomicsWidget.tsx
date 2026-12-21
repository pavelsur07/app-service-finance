import { useMemo } from 'react';
import { SkuEconomicsView } from './SkuEconomicsView';
import { dynamicsSearch, exportSearch } from './state';
import type { FilterRefs } from './state';
import type { SkuEconomicsPageProps } from './sku-economics.types';
import { useSkuEconomics } from './useSkuEconomics';

/** Остров «Экономика SKU»: состояние и запросы — в `useSkuEconomics`, разметка — во View. */
export function SkuEconomicsWidget(props: SkuEconomicsPageProps): JSX.Element {
    const economics = useSkuEconomics(props);
    const refs = useMemo((): FilterRefs => ({ categories: props.categories, tags: props.tags, channelLabels: props.channelLabels }), [props.categories, props.tags, props.channelLabels]);

    return (
        <SkuEconomicsView
            {...economics}
            routes={props.routes}
            refs={refs}
            exportHref={`${props.routes.export}${exportSearch(economics.state, economics.period, props.companyId)}`}
            dynamicsHref={`${props.routes.dynamics}${dynamicsSearch(economics.state)}`}
            selfBuyoutsAllowed={props.selfBuyoutsAllowed}
        />
    );
}
