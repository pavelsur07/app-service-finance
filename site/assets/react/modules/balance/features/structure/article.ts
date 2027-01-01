import type {Article} from './structure.types';

interface Usage {posted?:boolean;contents?:boolean;is_archived?:boolean}
export interface Editor extends Usage {
    id:string|null; name?:string; code?:string|null; parent_id?:string|null;
    type:Article['type']; kind:Article['kind']; is_visible:boolean;
    removal?:'blocked'|'archive'|'delete';
}

export function locks(item:Usage):{group:boolean;classification:boolean} {
    const group=!!(item.is_archived || item.posted);
    return {group,classification:group || !!item.contents};
}

type Node = Pick<Article,'id'|'parentId'|'kind'|'type'|'archived'>;
export function groups<T extends Node>(items:T[],editor:Pick<Editor,'id'|'type'|'contents'>):T[] {
    const depths=new Map<string,number>();
    const subtree=new Set<string>();
    let height=1;
    for (const item of items) {
        const depth=1+(depths.get(item.parentId ?? '') ?? 0);
        depths.set(item.id,depth);
        if (item.id===editor.id || subtree.has(item.parentId ?? '')) {
            subtree.add(item.id);
            height=Math.max(height,1+depth-(depths.get(editor.id ?? '') ?? depth));
        }
    }
    return items.filter(item=>item.kind==='group' && !item.archived && !subtree.has(item.id)
        && (!editor.contents || item.type===editor.type) && (depths.get(item.id) ?? 0)+height<=4);
}
