import { expect,it } from 'vitest';
import { read } from './sync';

it('открывает список из сохранённых ссылок',()=>{
    for (const status of ['error','setup','all']) expect(read('?status='+status).tab).toBe('issues');
    for (const status of ['queued','processing']) expect(read('?status='+status).tab).toBe('work');
});
