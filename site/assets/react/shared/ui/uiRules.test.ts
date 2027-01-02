import { createRequire } from 'node:module';
import { beforeAll, expect, it } from 'vitest';

const { ESLint } = createRequire(import.meta.url)('eslint');
const eslint = new ESLint();

async function messages(source: string, filePath = 'assets/react/modules/cash/Example.tsx'): Promise<string[]> {
    const [result] = await eslint.lintText(source, { filePath });
    return result.messages.map(({ message }: { message: string }) => message);
}

// Первый вызов ESLint загружает парсер и плагины. Даём ему отдельный таймаут на CI.
beforeAll(async () => {
    await messages('const ready = true;');
}, 15_000);

it.each([
    ['<div className="mb-1\n vf-ops-head" />', 'PageHeader'],
    ['<div className="invalid-feedback\n mt-2 d-block" />', 'FieldError'],
    ['<div className="vf-ops-head" />', 'PageHeader'],
    ['<div className="mb-2 vf-ops-head" />', 'PageHeader'],
    ["<div className={'vf-ops-empty'} />", 'EmptyState'],
    ['<p className="mt-1 vf-ops-empty" />', 'EmptyState'],
    ['<div className={`vf-ops-empty__hint`} />', 'EmptyHint'],
    ['<div className="invalid-feedback d-block mt-0" />', 'FieldError'],
    ['<div className="d-block invalid-feedback" />', 'FieldError'],
])('отклоняет копию %s', async (source, component) => {
    expect(await messages(source)).toEqual([expect.stringContaining(component)]);
});

it('разрешает компоненты, специализированную шапку бюджета и штатный feedback Tabler', async () => {
    expect(await messages(`<>
        <EmptyState title="Пусто" /><FieldError>Ошибка</FieldError>
        <div className="vf-ops-head
            budget-head" />
        <div className="invalid-feedback" /><div className="vf-ops-empty-extra" />
        <div className="invalid-feedback-icon d-block" />
    </>`)).toEqual([]);
});

it('не блокирует реализацию в shared и не меняет карантин', async () => {
    for (const dir of ['shared/ui', '_legacy']) {
        expect(await messages('<div className="vf-ops-head" />', `assets/react/${dir}/Example.tsx`)).toEqual([]);
    }
});

it('сохраняет запреты any, non-null и прямого fetch в модулях', async () => {
    const errors = await messages('const request: any = window.fetch!;');
    expect(errors).toHaveLength(3);
});

it.each(['<ReferenceField className="w-100" />','<ReferencePill style={{ width: 520 }} />','<div className="vf-reference-window" />'])('отклоняет %s', async (source) => {
    expect(await messages(source)).toEqual([expect.stringContaining('Reference')]);
});

it('разрешает класс окна только в реализации справочника', async () => {
    const source = '<div className="vf-reference-window" />';
    expect(await messages(source, 'assets/react/shared/filters/Example.tsx')).toHaveLength(1);
    expect(await messages(source, 'assets/react/shared/reference-picker/Example.tsx')).toEqual([]);
});
