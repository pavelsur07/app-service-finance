import { useState } from 'react';
import type { BudgetVersion, NewVersionForm, VersionsPageProps } from '../../shared/budget-page.types';
import { StatusDialog } from '../../shared/BudgetVersionActions';
import type { StatusAction } from '../../shared/version-actions';
import { NewVersionDialog } from './NewVersionDialog';
import { VersionsView } from './VersionsView';

export function VersionsWidget(props: VersionsPageProps): JSX.Element {
    const [archiveOpen, setArchiveOpen] = useState(false);
    const [newForm, setNewForm] = useState<NewVersionForm | null>(props.newForm);
    const [status, setStatus] = useState<{ version: BudgetVersion; action: StatusAction } | null>(null);
    const token = status === null ? undefined : props.statusTokens[status.version.id];
    return (
        <>
            <VersionsView
                data={props}
                archiveOpen={archiveOpen}
                onArchiveToggle={() => setArchiveOpen((open) => !open)}
                onNew={setNewForm}
                onStatus={(version, action) => setStatus({ version, action })}
            />
            {props.canWrite && newForm !== null && (
                <NewVersionDialog data={props} initial={newForm} onClose={() => setNewForm(null)} />
            )}
            {status !== null && token && (
                <StatusDialog
                    version={status.version}
                    action={status.action}
                    token={token}
                    onClose={() => setStatus(null)}
                />
            )}
        </>
    );
}
