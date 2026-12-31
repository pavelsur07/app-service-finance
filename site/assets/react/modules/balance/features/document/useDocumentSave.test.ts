import { describe, expect, it, vi } from 'vitest';
import type { SavedDocument, SaveRequest } from './document.types';
import { PostedEarlier, sendDocument } from './useDocumentSave';

const body = (reason: string, rest: Partial<SaveRequest> = {}): SaveRequest => ({ requestKey: 'k', version: null, kind: 'operation', date: '2026-12-31', reason, lines: [], post: false, confirmZero: false, ...rest });
const answer = (status: 'draft' | 'posted', version: number): SavedDocument => ({ id: 'd', number: '5', version, status, error: null });
const fresh = { id: null, version: null };

describe('повтор после обрыва связи', () => {
    it('тот же запрос повторяется без изменений', async () => {
        const request = vi.fn().mockResolvedValue(answer('posted', 2));
        const sent = body('Старое', { post: true });
        await sendDocument(fresh, sent, () => ({ ...sent }), request);
        expect(request.mock.calls).toEqual([[null, sent]]);
    });

    it('изменённая форма не проводит прежние данные: сначала черновик, затем правка', async () => {
        const request = vi.fn().mockResolvedValueOnce(answer('draft', 1)).mockResolvedValueOnce(answer('draft', 2));
        await sendDocument(fresh, body('Старое', { post: true, confirmZero: true }), (version) => body('Новое', { version }), request);
        expect(request.mock.calls).toEqual([[null, body('Старое')], ['d', body('Новое', { version: 1 })]]);
    });

    it('другой вид документа не создаёт черновик прежнего вида', async () => {
        const request = vi.fn().mockResolvedValue(answer('draft', 1));
        const next = body('Старое', { kind: 'correction' });
        await sendDocument(fresh, body('Старое'), () => next, request);
        expect(request.mock.calls).toEqual([[null, next]]);
    });

    it('если прежний запрос успел провести документ, правки не отправляются', async () => {
        const request = vi.fn().mockResolvedValue(answer('posted', 2));
        await expect(sendDocument(fresh, body('Старое', { post: true }), (version) => body('Новое', { version }), request)).rejects.toBeInstanceOf(PostedEarlier);
        expect(request).toHaveBeenCalledTimes(1);
    });

    it('сохранённый документ правится по своей версии', async () => {
        const request = vi.fn().mockResolvedValue(answer('draft', 4));
        await sendDocument({ id: 'd', version: 3 }, null, (version) => body('Правка', { version }), request);
        expect(request.mock.calls).toEqual([['d', body('Правка', { version: 3 })]]);
    });
});
