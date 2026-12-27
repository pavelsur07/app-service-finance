import { FunnelView } from './FunnelView';
import type { FunnelPageProps } from './funnel.types';
import { exportSearch } from './state';
import { useFunnel } from './useFunnel';

/** Остров «Воронка продаж»: состояние и запросы — в `useFunnel`, разметка — во View. */
export function FunnelWidget(props: FunnelPageProps): JSX.Element {
    const funnel = useFunnel(props);

    return (
        <FunnelView
            {...funnel}
            channelLabels={props.channelLabels}
            sourceLabels={props.sourceLabels}
            exportHref={`${props.routes.export}${exportSearch(funnel.state, funnel.period, props.companyId)}`}
        />
    );
}
