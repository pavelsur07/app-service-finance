import { clip } from '@/react/shared/format/clip';
import { paramCodec } from '../common/params';
import type { Params } from '../common/params';
import { periodText } from '../common/format';

/** Параметры адреса списка — те же имена, что у прежней страницы и `GET /api/cash/auto-rules`. */
export const LIST_KEYS = ['q', 'status', 'category', 'includeChildren', 'action', 'operationType', 'from', 'to', 'page'] as const;

export type ListKey = (typeof LIST_KEYS)[number];
export type ListParams = Params<ListKey>;

export const listParams = paramCodec(LIST_KEYS);

export interface Option {
    value: string;
    label: string;
}

export interface ChipRefs {
    categories: readonly { id: string; name: string }[];
    status: readonly Option[];
    action: readonly Option[];
    operationType: readonly Option[];
}

export interface Chip {
    label: string;
    keys: ListKey[];
}

const labelOf = (options: readonly Option[], value: string): string => options.find((o) => o.value === value)?.label ?? value;

/** Пилюли «Применено»: что снимает крестик. Статус без параметра — «Активные» по умолчанию, пилюли нет. */
export function appliedChips(p: ListParams, refs: ChipRefs): Chip[] {
    const chips: Chip[] = [];
    if (p.from || p.to) {
        chips.push({ label: `Статистика: ${periodText(p.from ?? '…', p.to ?? '…')}`, keys: ['from', 'to'] });
    }
    if (p.status) {
        chips.push({ label: `Статус: ${labelOf(refs.status, p.status)}`, keys: ['status'] });
    }
    if (p.category) {
        const name = refs.categories.find((c) => c.id === p.category)?.name ?? p.category;
        chips.push({ label: `Статья: ${clip(name)}${p.includeChildren === '1' ? ' и вложенные' : ''}`, keys: ['category', 'includeChildren'] });
    }
    if (p.action) {
        chips.push({ label: `Действие: ${labelOf(refs.action, p.action)}`, keys: ['action'] });
    }
    if (p.operationType) {
        chips.push({ label: `Тип операции: ${labelOf(refs.operationType, p.operationType)}`, keys: ['operationType'] });
    }
    if (p.q) {
        chips.push({ label: `Поиск: «${p.q}»`, keys: ['q'] });
    }

    return chips;
}

/** Тексты окон и уведомлений строки. */
export const RULE_TEXTS = {
    disableConfirm: (name: string): string => `Отключить правило «${name}»? Для повторного включения потребуется предпросмотр.`,
    deleteConfirm: (name: string): string => `Удалить правило «${name}» безвозвратно? Вместе с ним удалятся его условия.`,
    disabled: (name: string): string => `Правило «${name}» отключено.`,
    deleted: (name: string): string => `Правило «${name}» удалено.`,
};
