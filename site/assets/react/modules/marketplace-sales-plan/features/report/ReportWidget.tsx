import type { ReportPageProps } from './report.types';
import { ReportView } from './ReportView';
import { apiSearch } from './state';
import { useReport } from './useReport';

/** Остров «РнП»: состояние и запросы — в `useReport`, разметка — во View. */
export function ReportWidget(props: ReportPageProps): JSX.Element {
    const screen = useReport(props);
    // Файл и список SKU — весь отбор, без страницы.
    const search = apiSearch({ ...screen.state, page: 1 }, screen.period, props.companyId);

    return <ReportView {...screen} page={props} exportHref={`${props.routes.export}${search}`} skusUrl={`${props.routes.skus}${search}`} />;
}
