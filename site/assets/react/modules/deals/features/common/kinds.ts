import type { ReferenceItem } from '@/react/shared/reference-picker/model';
import type { components } from '@/api/schema';
export type ChargeType = components['schemas']['ChargeTypeRowResponse'];
export type Kind = ChargeType['kind'];
export const kinds = [
    {
        id: 'goods',
        label: 'Товар',
        group: 'Товары',
        icon: 'ti-package',
        hint: 'Покупаем и перепродаём или передаём клиенту',
    },
    { id: 'material', label: 'Материал', group: 'Материалы', icon: 'ti-stack-2', hint: 'Расходуется при выполнении работ' },
    {
        id: 'service',
        label: 'Услуга, работа',
        group: 'Услуги и работы',
        icon: 'ti-tool',
        hint: 'Делают подрядчики, сотрудники, перевозчики',
    },
] as const;
export interface CostSettings {
    categoryTree?: ReferenceItem[];
    categories: { id: string; name: string; flow: string; code: string | null }[];
    expenseMappings: Record<string, string>;
}
