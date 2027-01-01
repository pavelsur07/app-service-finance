import { ArticleModal } from './ArticleModal';
import '../common/extra-screens.css';
import { useState } from 'react';
import { useCategoryTreeView } from '@/react/shared/category-tree/useCategoryTree';
import { BalanceStructureView } from './BalanceStructureView';
import type { Article, BalanceStructurePageProps } from './structure.types';

export function BalanceStructureWidget({ companyId, items, moveUrl, editor, csrfToken }: BalanceStructurePageProps): JSX.Element {
    const tree = useCategoryTreeView(items, `vf.balance-structure.open.${companyId}`);
    const [selected, select] = useState<Article | null>(null);

    return (
        <>
        <BalanceStructureView
            moveUrl={moveUrl}
            total={items.length}
            tree={tree}
            selected={selected}
            onSelect={select}
        />
        {editor && csrfToken && <ArticleModal {...{items,editor,csrfToken}}/>}
        </>
    );
}
