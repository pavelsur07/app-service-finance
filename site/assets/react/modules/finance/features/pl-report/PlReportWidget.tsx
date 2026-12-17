import type { PlReportPageProps } from './pl-report.types';
import { PlReportView } from './PlReportView';
import { usePlReport } from './usePlReport';

/** Остров «Отчёт о прибылях и убытках»: состояние и запросы — в `usePlReport`, разметка — во View. */
export function PlReportWidget(props: PlReportPageProps): JSX.Element {
    const state = usePlReport(props);

    return (
        <PlReportView
            {...state}
            projects={props.projects}
            centers={props.centers}
            presets={props.presets}
            taxProfile={props.taxProfile}
            xlsxHref={`${props.routes.xlsx}${state.search}`}
            jsonHref={`${props.routes.json}${state.search}`}
        />
    );
}
