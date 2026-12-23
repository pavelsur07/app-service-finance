import type { UnitExtendedResponse } from './unitExtended.types';

export interface UnitExtendedLoadState {
    data: UnitExtendedResponse | null;
    isLoading: boolean;
    error: string | null;
}

export type UnitExtendedLoadAction =
    | { type: 'started' }
    | { type: 'loaded'; data: UnitExtendedResponse }
    | { type: 'failed'; error: string };

export const INITIAL_LOAD_STATE: UnitExtendedLoadState = { data: null, isLoading: false, error: null };

/** Переходы загрузки таблицы. Ошибка убирает данные: они от прежнего отбора. */
export function unitExtendedLoadReducer(state: UnitExtendedLoadState, action: UnitExtendedLoadAction): UnitExtendedLoadState {
    switch (action.type) {
        case 'started':
            return { ...state, isLoading: true, error: null };
        case 'loaded':
            return { data: action.data, isLoading: false, error: null };
        case 'failed':
            return { data: null, isLoading: false, error: action.error };
    }
}
