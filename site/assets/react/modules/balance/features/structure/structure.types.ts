import type { TreeItem } from '@/react/shared/category-tree/tree';

export interface Article extends TreeItem {
    type: 'asset' | 'passive';
    kind: 'group' | 'article';
    archived: boolean;
    cardUrl: string;
    actions: {
        editUrl: string;
        moveToken: string;
        archiveUrl: string;
        archiveToken: string;
    } | null;
}

export interface BalanceStructurePageProps {
    editor?:import("./article").Editor | null;
    csrfToken?:string;
    companyId: string;
    items: Article[];
    moveUrl: string | null;
}
