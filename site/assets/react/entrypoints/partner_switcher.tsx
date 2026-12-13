import { createRoot } from 'react-dom/client';
import { Switcher } from '@/react/modules/company/features/partners/Switcher';

const root = document.querySelector<HTMLElement>('[data-island="partner-switcher"]');
const fallback = root?.querySelector('form');
const select = fallback?.querySelector('select');
if (root && fallback && select && root.dataset.clients && root.dataset.csrf) {
    const own = Array.from(select.options, (option) => ({ company: option.value, name: option.text }));
    createRoot(root).render(
        <Switcher
            own={own}
            clients={JSON.parse(root.dataset.clients)}
            active={select.value}
            action={fallback.action}
            edit={Boolean(fallback.elements.namedItem('returnTo'))}
            csrf={root.dataset.csrf}
        />,
    );
}
