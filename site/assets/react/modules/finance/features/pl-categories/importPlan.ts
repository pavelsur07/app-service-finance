import type { ImportPlan, ImportPreview } from './plCategories.types';

/** Что показывает предпросмотр: режим «только добавить», а если он невозможен — «добавить и обновить». */
export interface PreviewView {
    shown: ImportPlan;
    /** «Только добавить» нельзя: импорт возможен лишь вместе с обновлением. */
    forcedUpdate: boolean;
    /** Статьи, которые обновятся по отметке или обязательно. */
    updates: ImportPlan['updated'];
    /** Коды, которых не будет в формулах, если ещё и обновить существующие статьи; null — предупреждение то же. */
    updateCodes: readonly string[] | null;
    unchanged: number;
    empty: boolean;
}

/** null — сервер не вернул ни одного режима. */
export function previewView({ keep, update }: Pick<ImportPreview, 'keep' | 'update'>): PreviewView | null {
    const shown = keep ?? update;
    if (shown === null) {
        return null;
    }
    const forcedUpdate = keep === null;
    const updates = update?.updated ?? [];
    const updateCodes = update?.unresolvedFormulaCodes ?? [];

    return {
        shown,
        forcedUpdate,
        updates,
        updateCodes: forcedUpdate || updates.length === 0 || updateCodes.length === 0 || updateCodes.join() === shown.unresolvedFormulaCodes.join() ? null : updateCodes,
        // «Только добавить» считает отличающиеся статьи неизменными.
        unchanged: forcedUpdate ? shown.unchanged : shown.unchanged - updates.length,
        empty: shown.created.length === 0 && updates.length === 0,
    };
}

export function importedText({ created, updated, unresolvedFormulaCodes }: { created: number; updated: number; unresolvedFormulaCodes: readonly string[] }): string {
    const done = `Импорт завершён: создано ${created}, обновлено ${updated}.`;

    return unresolvedFormulaCodes.length === 0 ? done : `${done} В формулах остались обозначения, которых в компании нет: ${unresolvedFormulaCodes.join(', ')}. Проверьте их вручную.`;
}
