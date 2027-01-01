import {expect,it} from 'vitest';
import { locks, groups } from './article';

it('закрывает поля по содержимому и проводкам',()=>{
    expect(locks({posted:true})).toEqual({group:true,classification:true});
    expect(locks({contents:true})).toEqual({group:false,classification:true});
    expect(locks({is_archived:true})).toEqual({group:true,classification:true});
});
it('ограничивает глубину вместе с потомками и исключает своё поддерево',()=>{
    const items = ['1','2','3','4'].map((id,i)=>({id,parentId:i?String(i):null,kind:'group' as const,type:'asset' as const,archived:false}));
    expect(groups(items,{id:'3',type:'asset'}).map(x=>x.id)).toEqual(['1','2']);
    expect(groups(items,{id:null,type:'asset'}).map(x=>x.id)).toEqual(['1','2','3']);
});
