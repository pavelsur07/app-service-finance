import type { PlReportPageProps } from './pl-report.types';
import { PlReportView } from './PlReportView';
import { usePlReport } from './usePlReport';

interface WidgetProps extends PlReportPageProps {
    toolbar: HTMLElement;
    viewport: HTMLElement;
}

/** Остров «Отчёт о прибылях и убытках»: состояние и запросы — в `usePlReport`, разметка — во View. */
export function PlReportWidget(props: WidgetProps): JSX.Element {
    const state = usePlReport(props);

    return (
        <PlReportView
            {...state}
            toolbar={props.toolbar}
            viewport={props.viewport}
            companyId={props.companyId}
            presets={props.presets}
            taxProfile={props.taxProfile}
            xlsxHref={`${props.routes.xlsx}${state.exportSearch}`}
            jsonHref={`${props.routes.json}${state.exportSearch}`}
            journalUrl={props.routes.journal}
        />
    );
}
