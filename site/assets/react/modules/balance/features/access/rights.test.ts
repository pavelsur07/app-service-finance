import { it, expect } from 'vitest';
import { changes } from './rights';

it('отправляет только отличия вместе с прежними правами',()=>{
    const rights = {prepare:false,post:false,manage_periods:false,reopen_periods:false};
    const after = {...rights,prepare:true};
    expect(changes([{id:'1',rights},{id:'2',rights}],{'1':after,'2':{...rights}})).toEqual([{id:'1',before:rights,after}]);
});
