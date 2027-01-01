import { useState } from 'react';
import type { BudgetGridViewProps, CommentDraft } from './BudgetGridView';
import type { UseBudgetGridResult } from './useBudgetGrid';
import type { GridNavigation } from './useGridNavigation';
import type { CellPosition, SelectedPair } from './budget-grid.types';
import { MONTH_NAMES } from './grid-logic';

interface Options {
    grid: UseBudgetGridResult;
    pair: SelectedPair | null;
    months: string[];
    canEdit: boolean;
    navigation: GridNavigation;
    canStart: (position: CellPosition) => boolean;
}

interface CommentState {
    openComment: (position: CellPosition) => void;
    cancelComment: () => void;
    commentHandlers: Pick<BudgetGridViewProps, 'comment' | 'commentBlocked' | 'onCommentChange' | 'onCommentSave' | 'onCommentCancel'>;
}

export function useCellComment({ grid, pair, months, canEdit, navigation, canStart }: Options): CommentState {
    const { rowAt, setActive, focusGrid } = navigation;
    /** Черновик комментария привязан к статье, месяцу и паре, а не к номеру видимой строки. */
    const [comment, setComment] = useState<(CommentDraft & SelectedPair & { rowId: string; month: string }) | null>(null);
    const openComment = (position: CellPosition): void => {
        const row = rowAt(position);
        const month = months[position.col];
        if (row === undefined || month === undefined || !canStart(position)) {
            return;
        }
        if (pair === null) {
            return;
        }
        setActive(position);
        setComment({ ...pair, rowId: row.id, month, title: `${row.name}, ${MONTH_NAMES[position.col]}`, text: row.comments[month] ?? '' });
    };

    // Статья могла стать недоступной, пока комментарий открыт: сервер отклонил бы всю очередь правок.
    let commentBlocked: string | null = null;
    if (comment !== null) {
        const row = grid.data?.rows.find((candidate) => candidate.id === comment.rowId);
        if (canEdit && row !== undefined && row.rule !== null) {
            commentBlocked = 'Статья теперь считается по правилу «% от строки». Чтобы сохранить комментарий, снимите правило.';
        } else if (!canEdit || row === undefined || !row.editable) {
            commentBlocked = 'Статью больше нельзя править, комментарий не сохранится.';
        }
    }

    const saveComment = (): void => {
        // Вместе с комментарием уходит сумма ячейки: прежняя затёрла бы записанную сервером.
        if (comment === null || grid.outdated || commentBlocked !== null) {
            return;
        }
        const row = grid.data?.rows.find((candidate) => candidate.id === comment.rowId);
        const samePair = pair !== null && pair.projectDirectionId === comment.projectDirectionId && pair.responsibilityCenterId === comment.responsibilityCenterId;
        if (row !== undefined && samePair) {
            const text = comment.text.trim();
            grid.setCells([{
                rowId: row.id,
                month: comment.month,
                amount: row.values[comment.month] ?? '0.00',
                comment: text === '' ? null : text,
                commentOnly: true,
                ...(text === '' && row.comments[comment.month] !== undefined ? { commentDeleted: true } : {}),
                projectDirectionId: comment.projectDirectionId,
                responsibilityCenterId: comment.responsibilityCenterId,
            }]);
        }
        setComment(null);
        focusGrid();
    };

    return {
        openComment,
        cancelComment: () => setComment(null),
        commentHandlers: {
            comment, commentBlocked,
            onCommentChange: (text) => setComment(current => current === null ? null : { ...current, text }),
            onCommentSave: saveComment,
            onCommentCancel() {
                setComment(null);
                focusGrid();
            },
        },
    };
}
