import { useState } from 'react';
import { FillModal } from './FillModal';
import { ImportModal } from './ImportModal';
import type { PlanPageProps } from './plan.types';
import { PlanPanel } from './PlanPanel';
import { PlanView } from './PlanView';
import { apiSearch } from './state';
import { usePlan } from './usePlan';

/** Остров «План»: состояние и запросы — в `usePlan`, разметка — во View, окна и панель — поверх. */
export function PlanWidget(props: PlanPageProps): JSX.Element {
    const screen = usePlan(props);
    const { state, month, plan, actions } = screen;
    const [modal, setModal] = useState<'fill' | 'import' | null>(null);
    // «Обновить» в панели: перечитать листинг и сбросить введённое.
    const [attempt, setAttempt] = useState(0);
    const close = (): void => setModal(null);
    const closePanel = (): void => screen.openListing('');

    return (
        <>
            <PlanView
                {...screen}
                page={props}
                exportHref={`${props.routes.export}${apiSearch({ ...state, page: 1 }, month, props.companyId)}`}
                onFill={() => setModal('fill')}
                onImport={() => setModal('import')}
            />
            {modal === 'fill' && plan !== null && (
                <FillModal monthLabel={plan.month_label} selectedIds={[...screen.selected]} total={plan.total_rows} onSave={actions.fill} onClose={close} />
            )}
            {modal === 'import' && <ImportModal maxRows={props.maxFileRows} preview={actions.previewFile} onApply={actions.applyFile} onClose={close} />}
            {state.edit !== '' && (
                <PlanPanel
                    key={`${state.edit}|${month}|${attempt}`}
                    listingId={state.edit}
                    url={`${props.routes.listings}/${encodeURIComponent(state.edit)}?${new URLSearchParams({ month, company: props.companyId }).toString()}`}
                    canWrite={props.canWrite}
                    channelLabels={props.channelLabels}
                    actions={actions}
                    onRefresh={() => setAttempt((value) => value + 1)}
                    onClose={closePanel}
                />
            )}
        </>
    );
}
