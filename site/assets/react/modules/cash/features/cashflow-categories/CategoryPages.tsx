import { useResource } from '@/react/shared/lib/useResource';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { API_URLS, ROUTES } from './cashflowCategories.api';
import type { CashflowCategoriesPageProps, CategoryCard, FormOptions } from './cashflowCategories.types';
import { CashflowCategoriesWidget } from './CashflowCategoriesWidget';
import { CategoryEditor } from './CategoryEditor';
import { GroupChartPage } from './GroupChartPage';
import { ImportPage } from './ImportPage';

const LIST = { href: ROUTES.index, label: 'К статьям ДДС' };
const skeleton = <BlockSkeleton label="Загружаю статью" lines={8} />;

function NewPage(props: CashflowCategoriesPageProps): JSX.Element {
    const options = useResource<FormOptions>(API_URLS.form(props.parent));

    return <LoadState resource={options} resetHref={ROUTES.new} notFound={LIST} skeleton={skeleton}>{(data) => <CategoryEditor {...props} card={null} options={data} />}</LoadState>;
}

function EditPage({ id, ...props }: CashflowCategoriesPageProps & { id: string }): JSX.Element {
    const card = useResource<CategoryCard>(API_URLS.card(id));

    return <LoadState resource={card} resetHref={ROUTES.edit(id)} notFound={LIST} skeleton={skeleton}>{(data) => <CategoryEditor {...props} card={data} options={data.form} />}</LoadState>;
}

/** Страница раздела «Категории ДДС» по `data-page` оболочки. */
export function CategoryPages({ page, props }: { page: string; props: CashflowCategoriesPageProps }): JSX.Element | null {
    switch (page) {
        case 'index':
            return <CashflowCategoriesWidget {...props} />;
        case 'new':
            return <NewPage {...props} />;
        case 'edit':
            return props.id === null ? null : <EditPage {...props} id={props.id} />;
        case 'import':
            return <ImportPage {...props} />;
        case 'group-chart':
            return <GroupChartPage {...props} />;
        default:
            return null;
    }
}
