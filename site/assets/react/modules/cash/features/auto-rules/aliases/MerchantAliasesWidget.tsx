import { useEffect, useMemo, useRef, useState } from 'react';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { API_URLS, autoRulesApi } from '../common/autoRules.api';
import type { AliasChange, AliasPreviewResult, MerchantAlias, MerchantAliases } from '../common/autoRules.api';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { pageParam, paramCodec, patchParams } from '../common/params';
import { useResource } from '@/react/shared/lib/useResource';
import type { AliasesPageProps } from '../types';
import { aliasKey, MerchantAliasesView } from './MerchantAliasesView';
import type { AliasBusy } from './MerchantAliasesView';

const aliasParams = paramCodec(['transaction', 'page'] as const);

/**
 * «Продавцы в выписках»: привязка названия к контрагенту без обязательного предпросмотра,
 * «Проверить влияние»/«Проверить снятие» — расчёт на операциях за шесть месяцев.
 */
export function MerchantAliasesWidget({ csrfToken, canWrite }: AliasesPageProps): JSX.Element {
    const url = useUrlState(aliasParams.read, aliasParams.toSearch);
    const resource = useResource<MerchantAliases>(API_URLS.aliases(aliasParams.toSearch(url.state)));
    const api = useMemo(() => autoRulesApi(csrfToken), [csrfToken]);
    const rootRef = useRef<HTMLDivElement>(null);
    const [merchant, setMerchant] = useState('');
    const [counterparty, setCounterparty] = useState<PickerItem | null>(null);
    const [formError, setFormError] = useState<string | null>(null);
    const [preview, setPreview] = useState<AliasPreviewResult | null>(null);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [busy, setBusy] = useState<AliasBusy | null>(null);

    // Название продавца операции из `?transaction=` — в поле формы один раз, после ответа.
    const prefilled = useRef(false);
    const data = resource.data;
    useEffect(() => {
        if (data !== null && !prefilled.current) {
            prefilled.current = true;
            setMerchant((current) => current || data.merchant);
        }
    }, [data]);

    const run = <T,>(next: AliasBusy, request: () => Promise<T>, done: (result: T) => void, fail: (text: string) => void): void => {
        if (busy !== null) {
            return;
        }
        setBusy(next);
        request().then(done, (e: unknown) => fail(errorText(e))).finally(() => setBusy(null));
    };
    const inputSeq = useRef(0);
    const formChange = (): AliasChange => ({ merchant: merchant.trim(), counterparty_id: counterparty?.id ?? '' });
    const rowChange = (row: MerchantAlias): AliasChange => ({ merchant: row.merchant, counterparty_id: row.counterparty_id });
    const changed = (text: string, variant: Notice['variant'] = 'success'): void => {
        setNotice({ variant, text });
        setPreview(null);
        resource.reload();
        rootRef.current?.scrollIntoView({ block: 'start' });
    };

    return (
        <div ref={rootRef}>
            <MerchantAliasesView
                canWrite={canWrite}
                notice={notice}
                onNoticeClose={() => setNotice(null)}
                merchant={merchant}
                // Правка после «Проверить влияние» снимает устаревший результат, как в форме правила.
                onMerchant={(value) => {
                    inputSeq.current += 1;
                    setMerchant(value);
                    setPreview(null);
                }}
                counterparty={counterparty}
                onCounterparty={(value) => {
                    inputSeq.current += 1;
                    setCounterparty(value);
                    setPreview(null);
                }}
                formError={formError}
                preview={preview}
                busy={busy}
                resource={resource}
                pageHref={(page) => url.hrefFor(patchParams(url.state, { page: pageParam(page) }))}
                onPage={(page) => url.navigate(patchParams(url.state, { page: pageParam(page) }))}
                onPreview={() => {
                    setFormError(null);
                    setNotice(null);
                    // Ответ для уже изменённых полей не показываем: применили бы одно, а проверили другое.
                    const seq = inputSeq.current;
                    run({ kind: 'preview' }, () => api.previewAlias(formChange(), false), (result) => {
                        if (seq === inputSeq.current) {
                            setPreview(result);
                        }
                    }, (text) => {
                        setPreview(null);
                        setFormError(text);
                    });
                }}
                onLink={() => {
                    setFormError(null);
                    setNotice(null);
                    run({ kind: 'link' }, () => api.linkAlias(formChange()), ({ message }) => {
                        setMerchant('');
                        setCounterparty(null);
                        changed(message);
                    }, setFormError);
                }}
                onUnlinkPreview={(row) => {
                    setNotice(null);
                    setPreview(null);
                    run({ kind: 'unlink-preview', key: aliasKey(row) }, () => api.previewAlias(rowChange(row), true), setPreview, (text) => setNotice({ variant: 'danger', text }));
                }}
                onUnlink={(row) => {
                    setNotice(null);
                    // Отказ Action (422) — предупреждение с его текстом, как прежний flash.
                    run({ kind: 'unlink', key: aliasKey(row) }, () => api.unlinkAlias(rowChange(row)), ({ message }) => changed(message), (text) => setNotice({ variant: 'warning', text }));
                }}
            />
        </div>
    );
}
