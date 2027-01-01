import { query } from '../common/query';

export const tabs = {issues:'Исправить',work:'В работе',history:'История'};
export type Tab = keyof typeof tabs;
export interface State {tab:Tab; date:string; page:number}
export function read(search:string):State {
    const params=new URLSearchParams(search);
    const status=params.get('status');
    return {date:params.get('date') ?? '',page:Math.max(1,parseInt(params.get('page') ?? '',10)||1),
        tab:status==='queued'||status==='processing'?'work':status==='history'?'history':'issues'};
}
export function toSearch({tab,date,page}:State):string {
    return query({status:tab==='work'?'queued':tab==='history'?'history':'all',date,page:page>1?String(page):''});
}

interface Payment {description:string|null;amount:string;currency:string;digits:number;symbol:string}
interface CashItem {
    source:string;status:string;label:string;detail:string|null;action:string;payment:Payment|null;
    url:string;paymentUrl:string|null;
}
interface Store {
    name:string;status:string;detail:string;date:string|null;snapshot:string|null;connection:string;
    retryable:boolean;retryLabel:string;
}
interface Event {created_at:string;date:string;name?:string;result:string;payment?:Payment;source?:string;document?:string;attempts?:number}
export interface Overview {
    initialized:boolean; date:string;today:string;connected:boolean;checked:string;
    pending:number;issues:number;oldSnapshots:number;readStores:boolean;writeStores:boolean;
    cash:{enabled:boolean;counts:Record<string,number>;items:CashItem[]}; stores:Store[]; history:Event[];
}
export type Retry = (kind:'all'|'cash'|'store',id?:string)=>void;
