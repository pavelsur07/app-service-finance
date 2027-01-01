import { ImportPages } from '@/react/modules/cash/features/import/ImportPages';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `cash-import-pages` — импорт ДДС (1С, файлы, профили, журнал): страница — `data-page`, пропсы — `data-props`. Только монтирование. */
mountIsland<unknown>('cash-import-pages', 'Импорт операций', (props, page) => (
    page === undefined ? null : <ImportPages page={page} props={props} />
));
