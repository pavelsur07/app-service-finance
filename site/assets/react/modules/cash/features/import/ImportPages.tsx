import type { OperationPageProps, PageProps } from '../operation/types';
import type { Option } from '../operations-pages/types';
import { Bank1CPreviewPage } from './Bank1CPreviewPage';
import { LogsPage } from './LogsPage';
import { MappingPage } from './MappingPage';
import { PreviewPage } from './PreviewPage';
import { EditProfilePage, NewProfilePage, ProfilesPage } from './ProfilePages';
import { ResultPage } from './ResultPage';
import { Bank1CUploadPage, FileUploadPage } from './UploadPages';

export interface ImportPagesProps {
    /** `data-page` оболочки. */
    page: string;
    /** `data-props` — тип по странице. */
    props: unknown;
}

/** Страница импорта ДДС по `data-page`. */
export function ImportPages({ page, props }: ImportPagesProps): JSX.Element | null {
    switch (page) {
        case 'bank1c':
            return <Bank1CUploadPage {...(props as PageProps)} />;
        case 'bank1c-preview':
            return <Bank1CPreviewPage {...(props as PageProps)} />;
        case 'file':
            return <FileUploadPage {...(props as PageProps & { accounts: Option[] })} />;
        case 'file-mapping':
            return <MappingPage {...(props as PageProps)} />;
        case 'file-preview':
            return <PreviewPage {...(props as PageProps)} />;
        case 'file-result':
            return <ResultPage {...(props as OperationPageProps)} />;
        case 'profiles':
            return <ProfilesPage {...(props as PageProps)} />;
        case 'profile-new':
            return <NewProfilePage {...(props as PageProps)} />;
        case 'profile-edit':
            return <EditProfilePage {...(props as OperationPageProps)} />;
        case 'logs':
            return <LogsPage />;
        default:
            return null;
    }
}
