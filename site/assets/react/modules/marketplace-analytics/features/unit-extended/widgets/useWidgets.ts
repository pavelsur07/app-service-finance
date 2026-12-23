import { useCallback, useMemo, useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import type { CostGroupBreakdown } from '../unitExtended.types';
import type { UnitExtendedFilter } from '../unitExtended.api';
import { widgetsUrl } from '../unitExtended.api';
import { WIDGET_KEY_TO_GROUPS } from './widgetsConfig';
import type { WidgetsApiResponse, WidgetsSummary } from './widgets.types';

interface UseWidgetsResult {
    summary: WidgetsApiResponse | null;
    isLoading: boolean;
    error: string | null;
    /** Сервер отклонил параметры: повтор не поможет. */
    invalid: boolean;
    reload: () => void;
    expandedKey: string | null;
    expandedGroups: CostGroupBreakdown[];
    toggleWidget: (key: string) => void;
}

/** Сводка карточек — с тем же фильтром, что у таблицы, — и раскрытая детализация. */
export function useWidgets(filter: UnitExtendedFilter): UseWidgetsResult {
    const { data, loading, error, invalid, reload } = useResource<WidgetsApiResponse>(widgetsUrl(filter));
    const [expandedKey, setExpandedKey] = useState<string | null>(null);

    const toggleWidget = useCallback((key: string) => {
        setExpandedKey((prev) => (prev === key ? null : key));
    }, []);

    const expandedGroups = useMemo<CostGroupBreakdown[]>(() => {
        if (!expandedKey || !data) {
            return [];
        }

        const groupNames = WIDGET_KEY_TO_GROUPS[expandedKey];
        if (!groupNames || groupNames.length === 0) {
            return [];
        }

        const current: WidgetsSummary = data.current;
        return current.widgetGroups.filter((g) => groupNames.includes(g.serviceGroup));
    }, [expandedKey, data]);

    return {
        summary: data,
        isLoading: loading,
        error,
        invalid,
        reload,
        expandedKey,
        expandedGroups,
        toggleWidget,
    };
}
