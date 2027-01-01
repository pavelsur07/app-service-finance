import { useMemo, useState } from 'react';
import { useCollapsedRows } from './useCollapsedRows';
import { useGridNavigation } from './useGridNavigation';
import { useCellEditing } from './useCellEditing';
import { plural } from './fill-logic';
import { storedToInput } from './amount';
import type { BudgetFillHelper, SelectedPair } from './budget-grid.types';
import { pendingKey, MONTH_NAMES } from './grid-logic';
import { ReportToolbar } from '@/react/shared/report/ReportToolbar';
import { BudgetFillDialog } from './BudgetFillDialog';
import { BudgetImportPanel } from './BudgetImportPanel';
import { BudgetRulePanel } from './BudgetRulePanel';
import { BudgetGridView } from './BudgetGridView';
import { BudgetSlicePills } from './BudgetSlicePills';
import { HelpersMenu, SaveIndicator } from './BudgetHeadControls';
import { BudgetVersionHeader } from './BudgetVersionHeader';
import type { VersionPageProps } from '../../shared/budget-page.types';
import type { BudgetSlice } from './slice';
import { initialSlice, sliceKey, sliceParams, sliceScope, sliceSumLabel, sliceToPair } from './slice';
import { useBudgetGrid } from './useBudgetGrid';

const pairValueOf = (pair: SelectedPair | null): string =>
    pair === null ? 'all' : `${pair.projectDirectionId}|${pair.responsibilityCenterId}`;

export function BudgetGridWidget(props: VersionPageProps): JSX.Element {
    const [versionName, setVersionName] = useState(props.version.name);
    const [slice, setSlice] = useState<BudgetSlice>(() => initialSlice(props.pairs, window.location.search));
    const pair = useMemo(() => sliceToPair(slice), [slice]);
    const grid = useBudgetGrid(props, slice);
    /** Область прокрутки — состояние: панель отчёта измеряет её после появления. */
    const [viewport, setViewport] = useState<HTMLDivElement | null>(null);
    const [fillOpen, setFillOpen] = useState(false);
    const [fillHelper, setFillHelper] = useState<BudgetFillHelper>('last_year_fact');
    const [fillMessage, setFillMessage] = useState<string | null>(null);
    const [importOpen, setImportOpen] = useState(false);
    const [rulesOpen, setRulesOpen] = useState(false);

    const months = grid.data?.months ?? [];
    /** Сетку перечитывают после каждой записи; панель отчёта измеряет таблицу заново, только когда сменились месяцы. */
    const monthsKey = months.join();
    const columns = useMemo(() => monthsKey.split(','), [monthsKey]);
    const collapsed = useCollapsedRows(grid.data?.rows);
    const { rows, allExpanded } = collapsed;
    const navigation = useGridNavigation(rows, months, viewport);
    const { active } = navigation;
    const canEdit = props.editable && props.canWrite && pair !== null && grid.lockedMessage === null;
    const { handlers, leaveSlice } = useCellEditing({ grid, pair, months, rows, canEdit, navigation });
    const finishCollapse = (): void => {
        navigation.setActive(null);
        handlers.onEditBlur();
    };
    // Не черновик и роль «Чтение» — баннеры страницы; здесь только режим суммы.
    let readOnlyHint: string | null = null;
    if (props.editable && props.canWrite && pair === null) {
        readOnlyHint = `Выберите проект и ЦФО, чтобы вводить план. Сейчас показана сумма ${sliceSumLabel(props.pairs, slice)} — только просмотр.`;
    }

    const onSliceChange = (next: BudgetSlice): void => {
        leaveSlice();
        setSlice(next);
        const url = new URL(window.location.href);
        url.searchParams.delete('all');
        for (const [key, value] of Object.entries(sliceParams(next))) {
            url.searchParams.set(key, value);
        }
        window.history.replaceState(null, '', url.toString());
    };

    const exportUrl = pair === null
        ? props.exportUrl
        : `${props.exportUrl}?${new URLSearchParams({ project: pair.projectDirectionId, center: pair.responsibilityCenterId }).toString()}`;

    const unsavedForPair = new Set(
        grid.unsaved.filter((cell) => pair !== null && cell.projectDirectionId === pair.projectDirectionId && cell.responsibilityCenterId === pair.responsibilityCenterId)
            .map((cell) => `${cell.rowId}|${cell.month}`),
    );
    const names = new Map((grid.data?.rows ?? []).map((row) => [row.id, row.name]));
    const unsavedLabels = grid.unsaved.map((cell) => {
        const monthIndex = Number(cell.month.slice(5, 7)) - 1;

        return `${names.get(cell.rowId) ?? 'статья'} · ${MONTH_NAMES[monthIndex] ?? cell.month}`;
    });
    const rejected = grid.rejected.map((cell) => {
        const pairLabel = props.pairs.length > 1 ? props.pairs.find((item) => pairValueOf(item) === pairValueOf(cell))?.label : undefined;
        const month = MONTH_NAMES[Number(cell.month.slice(5, 7)) - 1] ?? cell.month;
        // Как ввели, с копейками: по этому списку правку повторяют.
        const amount = cell.rawText === undefined ? storedToInput(cell.amount, cell.flow) || '0' : `«${cell.rawText}» — не число`;
        const parts = [
            ...(cell.amountSaved === true ? [] : [amount]),
            ...(cell.comment === null ? [] : [`комментарий «${cell.comment}»`]),
            ...(cell.commentDeleted === true ? ['удаление комментария'] : []),
        ];

        const label = `${cell.name} · ${month}${pairLabel === undefined ? '' : ` · ${pairLabel}`}: ${parts.join(', ')}`;

        return { key: pendingKey(cell), label };
    });
    const noLeaves = grid.data !== null && !grid.data.rows.some((row) => row.editable);

    // Помощники — только в черновике, с правом записи и выбранной парой (ui-ux.md, экран 4).
    let fillDisabledReason: string | null = null;
    if (!props.editable) {
        fillDisabledReason = 'Вариант не черновик — помощники, загрузка и правила недоступны.';
    } else if (!props.canWrite) {
        fillDisabledReason = 'Нужно право записи в финансах.';
    } else if (pair === null) {
        fillDisabledReason = 'Выберите проект и ЦФО.';
    } else if (grid.lockedMessage !== null || grid.data === null) {
        fillDisabledReason = 'Сетка недоступна для правки.';
    }
    const openPanel = (panel: 'fill' | 'import' | 'rules'): void => {
        setFillOpen(panel === 'fill');
        setImportOpen(panel === 'import');
        setRulesOpen(panel === 'rules');
        setFillMessage(null);
    };
    const panelKey = pair === null ? 'all' : sliceKey(slice);
    const importPanel = importOpen && fillDisabledReason === null && pair !== null && grid.data !== null ? (
        <BudgetImportPanel
            key={panelKey}
            importUrl={props.importUrl}
            csrfToken={props.csrfToken}
            pair={pair}
            pairLabel={props.pairs.find((item) => pairValueOf(item) === pairValueOf(pair))?.label ?? ''}
            rows={grid.data.rows}
            busy={grid.saveState === 'saving' || grid.hasPending()}
            onApplied={(changed) => {
                setImportOpen(false);
                setFillMessage(`Загружено ${changed} ${plural(changed, 'ячейка', 'ячейки', 'ячеек')}.`);
            }}
            write={grid.serverWrite}
            onClose={() => setImportOpen(false)}
        />
    ) : null;
    const rulesPanel = rulesOpen && fillDisabledReason === null && pair !== null && grid.data !== null ? (
        <BudgetRulePanel
            key={panelKey}
            rulesUrl={props.rulesUrl}
            rulesDeleteUrl={props.rulesDeleteUrl}
            csrfToken={props.csrfToken}
            pair={pair}
            rows={grid.data.rows}
            busy={grid.saveState === 'saving' || grid.hasPending()}
            outdated={grid.outdated}
            onChanged={setFillMessage}
            write={grid.serverWrite}
            onClose={() => setRulesOpen(false)}
        />
    ) : null;
    const fillPanel = rulesPanel ?? importPanel;
    const selectedPair = pair === null ? undefined : props.pairs.find((item) => pairValueOf(item) === pairValueOf(pair));
    const fillDialog = fillOpen && fillDisabledReason === null && pair !== null && grid.data !== null ? (
        <BudgetFillDialog
            key={`${panelKey}|${fillHelper}`}
            initialHelper={fillHelper}
            activeMonth={active === null ? undefined : months[active.col]}
            retrySave={grid.saveState === 'failed' ? grid.retry : undefined}
            fillUrl={props.fillUrl}
            csrfToken={props.csrfToken}
            pair={pair}
            sliceLabel={selectedPair === undefined ? '' : `${selectedPair.projectName} × ${selectedPair.centerName}`}
            versionName={versionName}
            year={props.year}
            months={grid.data.months}
            rows={grid.data.rows}
            busy={grid.saveState === 'saving' || grid.hasPending()}
            onApplied={(changed) => {
                setFillOpen(false);
                setFillMessage(changed === 0 ? 'План остался без изменений.' : `Заполнено ${changed} ${plural(changed, 'ячейка', 'ячейки', 'ячеек')}.`);
            }}
            write={grid.serverWrite}
            onClose={() => setFillOpen(false)}
        />
    ) : null;

    return (
        <>
            <BudgetVersionHeader
                data={props}
                name={versionName}
                onRename={setVersionName}
                pending={grid.hasPending() || grid.saveState === 'saving' || grid.saveState === 'failed'}
                locked={grid.lockedMessage !== null}
                exportUrl={exportUrl}
                saveIndicator={<SaveIndicator state={grid.saveState} error={grid.saveError} locked={grid.lockedMessage !== null} onRetry={grid.retry} />}
                helpers={<HelpersMenu
                    disabledReason={fillDisabledReason}
                    onHelper={(helper) => { setFillHelper(helper); openPanel('fill'); }}
                    onRule={() => openPanel('rules')}
                    onImport={() => openPanel('import')}
                />}
            />
            {props.pairs.length > 1 && <div className="d-none d-print-block mb-2">{sliceScope(props.pairs, slice)}</div>}
            {viewport !== null && (
                <ReportToolbar
                    viewport={viewport}
                    title="Разрез бюджета"
                    filtered={slice.project !== null || slice.center !== null}
                    canExpand={collapsed.canExpand}
                    allExpanded={allExpanded}
                    toggleAll={() => { collapsed.toggleAll(); finishCollapse(); }}
                    columns={columns}
                    moreLabel="Ещё месяцы справа"
                >
                    {props.pairs.length > 1 ? <BudgetSlicePills pairs={props.pairs} slice={slice} onChange={onSliceChange} /> : null}
                </ReportToolbar>
            )}
            {fillDialog}
            <BudgetGridView
                months={months}
                rows={rows}
                canEdit={canEdit}
                outdated={grid.outdated}
                readOnlyHint={readOnlyHint}
                active={active}
                unsavedKeys={unsavedForPair}
                warnings={grid.data?.warnings ?? []}
                lockedMessage={grid.lockedMessage}
                unsavedLabels={unsavedLabels}
                rejected={rejected}
                rejectedBlocked={grid.rejected.some((cell) => cell.inputOnly !== true)}
                onRejectedClose={grid.clearRejected}
                notice={(
                    <>
                        {noLeaves && (
                            <div className="alert alert-info mb-2">
                                Сначала настройте статьи ОПиУ: в дереве нет статей для ввода.{' '}
                                <a href={props.plCategoriesUrl}>Справочник статей</a>
                            </div>
                        )}
                        {fillMessage !== null && <div className="text-secondary mb-2" role="status" data-budget-fill-message>{fillMessage}</div>}
                    </>
                )}
                fillPanel={fillPanel}
                loading={grid.loading}
                loadError={grid.loadError}
                onReload={grid.reload}
                scrollerRef={setViewport}
                {...handlers}
                onToggle={(rowId) => { collapsed.toggle(rowId); finishCollapse(); }}
            />
        </>
    );
}
