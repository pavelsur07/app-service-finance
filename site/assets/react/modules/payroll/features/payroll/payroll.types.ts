import type { ReferenceItem } from '@/react/shared/reference-picker/model';
export type Values = Record<string, string>;
export interface Line {
    id: string;
    name: string;
    position: string;
    fixed: string;
    bonus: string;
    category: string;
    center: string;
    shares: Values;
    bonuses: Values;
}
export interface Employee extends Line {
    version: number;
    archived: boolean;
}
export interface Choices {
    categoryTree?: ReferenceItem[];
    projectTree?: ReferenceItem[];
    projects: Values;
    categories: Values;
    centers: Values;
    pairs: Record<string, Record<string, boolean>>;
}
export interface Operation {
    kind: 'fixed' | 'bonus';
    project: string;
    amount: string;
}
export interface PayrollProps {
    month: string;
    staffTab: boolean;
    employees: Employee[];
    choices: Choices;
    defaultProject: string | null;
    newId: string;
    csrf: string;
    sheet: {version: number; document: string | null; lines: Line[]; summary: {operations?: Operation[]}};
    historical: boolean;
    history: {version: number; document_id: string | null; created_at: string; total: string}[];
    previous: {id: string; day: string; amount: string; currency: string}[];
    reviewKey: string;
    cashUrl: string;
}
