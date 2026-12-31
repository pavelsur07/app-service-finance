import { useResource } from '@/react/shared/lib/useResource';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { CategoryEditor } from './CategoryEditor';
import { ImportPage } from './ImportPage';
import { API_URLS, ROUTES } from './plCategories.api';
import type { CategoryCard, FormOptions, PlCategoriesPageProps } from './plCategories.types';
import { PlCategoriesWidget } from './PlCategoriesWidget';
import { TemplateMappingPage } from './TemplateMappingPage';

const LIST = { href: ROUTES.index, label: 'К статьям ОПиУ' };
const skeleton = <BlockSkeleton label="Загружаю статью" lines={8} />;

function NewPage(props: PlCategoriesPageProps): JSX.Element {
    const options = useResource<FormOptions>(API_URLS.form(props.parent));

    return <LoadState resource={options} resetHref={ROUTES.new} notFound={LIST} skeleton={skeleton}>{(data) => <CategoryEditor {...props} card={null} options={data} />}</LoadState>;
}

function EditPage({ id, ...props }: PlCategoriesPageProps & { id: string }): JSX.Element {
    const card = useResource<CategoryCard>(API_URLS.card(id));

    return <LoadState resource={card} resetHref={ROUTES.edit(id)} notFound={LIST} skeleton={skeleton}>{(data) => <CategoryEditor {...props} card={data} options={data.form} />}</LoadState>;
}

/** Страница раздела «Категории ОПиУ» по `data-page` оболочки. */
export function CategoryPages({ page, props }: { page: string; props: PlCategoriesPageProps }): JSX.Element | null {
    switch (page) {
        case 'index':
            return <PlCategoriesWidget {...props} />;
        case 'new':
            return <NewPage {...props} />;
        case 'edit':
            return props.id === null ? null : <EditPage {...props} id={props.id} />;
        case 'import':
            return <ImportPage {...props} />;
        case 'template-mapping':
            return <TemplateMappingPage {...props} />;
        default:
            return null;
    }
}
