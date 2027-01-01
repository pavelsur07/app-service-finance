export const labels = {
    prepare:'Готовить документы',post:'Проводить документы',
    manage_periods:'Закрывать месяцы',reopen_periods:'Открывать снова',
};
export type Rights = Record<keyof typeof labels,boolean>;
export const keys = Object.keys(labels) as (keyof Rights)[];
export function changes(members:{id:string;rights:Rights}[], edits:Record<string,Rights>): {id:string;before:Rights;after:Rights}[] {
    return members.flatMap(({id,rights})=>{
        const after = edits[id];
        return after && keys.some(key=>rights[key] !== after[key]) ? [{id,before:rights,after}] : [];
    });
}
