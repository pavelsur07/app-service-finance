/** Контракт редактора бюджета (BudgetVersionShowController) и JSON сетки (BudgetGridView). */

export interface BudgetPair {
    projectDirectionId: string;
    responsibilityCenterId: string;
    label: string;
    projectName: string;
    projectPath?: { id: string; name: string }[];
    centerName: string;
    system: boolean;
}

export interface BudgetGridProps {
    versionId: string;
    year: number;
    editable: boolean;
    canWrite: boolean;
    isOwner: boolean;
    pairs: BudgetPair[];
    gridUrl: string;
    cellsUrl: string;
    fillUrl: string;
    /** xlsx варианта: `?project=&center=` — пара, без них — вся компания. */
    exportUrl: string;
    /** Загрузка плана пары из xlsx: POST multipart, ответ — BudgetImportResult. */
    importUrl: string;
    /** Правило «X % от строки»: задать (`rulesUrl`) и снять (`rulesDeleteUrl`), POST JSON. */
    rulesUrl: string;
    rulesDeleteUrl: string;
    csrfToken: string;
    plCategoriesUrl: string;
}

export type BudgetFlow = 'income' | 'expense' | 'none';
export type BudgetRowType = 'LEAF_INPUT' | 'SUBTOTAL' | 'KPI';
export type BudgetValueFormat = 'MONEY' | 'PERCENT' | 'RATIO' | 'QTY';

export interface BudgetGridRow {
    id: string;
    code: string | null;
    name: string;
    level: number;
    type: BudgetRowType;
    flow: BudgetFlow;
    format: BudgetValueFormat;
    editable: boolean;
    /** `Y-m` → сумма строкой в знаке отчёта ОПиУ */
    values: Record<string, string>;
    total: string;
    /** `Y-m` → комментарий */
    comments: Record<string, string>;
    /** Правило «X % от строки» в выбранной паре: строка считается сама и не редактируется. */
    rule: BudgetGridRule | null;
}

export interface BudgetGridRule {
    /** Процент строкой с точкой: `12.50`. */
    percent: string;
    baseCategoryId: string;
    baseName: string;
}

export interface BudgetGridData {
    versionId: string;
    year: number;
    months: string[];
    rows: BudgetGridRow[];
    warnings: string[];
}

export interface SelectedPair {
    projectDirectionId: string;
    responsibilityCenterId: string;
}

/** Правка ячейки, ещё не подтверждённая сервером; пара — та, в которой её ввели. */
export interface PendingCell extends SelectedPair {
    rowId: string;
    month: string;
    /** Сумма в знаке отчёта, `-60000.00` */
    amount: string;
    comment: string | null;
    /** Меняли только комментарий: сумма уходит вместе с ним прежняя. */
    commentOnly?: boolean;
    /** Комментарий стёрли: пустой `comment` — правка, а не его отсутствие. */
    commentDeleted?: boolean;
    /** Порядок ввода сумм: запись более ранней не закрывает более поздний ввод в той же ячейке. */
    seq?: number;
}

/** Незаписанная правка: сервер не принял, статью больше нельзя править вручную или ввели не число. */
export interface RejectedCell extends PendingCell {
    name: string;
    flow: BudgetFlow;
    /** Сумму потом сохранили, не сохранён только комментарий. */
    amountSaved?: boolean;
    /** Ввод, который не разобрали как число: в списке вместо суммы. */
    rawText?: string;
    /** Статья доступна: не записан только нечисловой ввод, проект или ЦФО сменили раньше исправления. */
    inputOnly?: boolean;
}

export type SaveState = 'saved' | 'saving' | 'failed';

export interface CellPosition {
    row: number;
    col: number;
}

export type BudgetFillHelper = 'fact_month' | 'last_year_fact' | 'average' | 'distribute' | 'copy_right' | 'percent_of';

/** Ответ `POST …/fill` (FillBudgetCellsController). */
export interface BudgetFillResult {
    cells: { plCategoryId: string; month: string; amount: string; previous: string }[];
    changed: number;
    overwrite: number;
    skipped: number;
    applied: boolean;
    /** Только для fact_month. */
    kept?: number;
    withoutFact?: number;
    previewHash?: string;
}

/** Ответ `POST …/import`: как у помощника, плюс предупреждения и строки файла, которые не загружаются. */
export interface BudgetImportResult extends BudgetFillResult {
    warnings: string[];
    ignored: string[];
}
