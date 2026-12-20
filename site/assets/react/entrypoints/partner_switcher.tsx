import { createRoot } from 'react-dom/client';
import { Switcher } from '@/react/modules/company/features/partners/Switcher';

const root = document.querySelector<HTMLElement>('[data-island="partner-switcher"]');
const fallback = root?.querySelector('form');
const select = fallback?.querySelector('select');
if (root && fallback && select && root.dataset.clients && root.dataset.csrf) {
    // Группу варианта (own|member) размечает сервер: свои компании и те, где пользователь участник.
    const options = Array.from(select.options, (option) => ({ company: option.value, name: option.text, group: option.dataset.group }));
    createRoot(root).render(
        <Switcher
            own={options.filter((option) => option.group !== 'member')}
            member={options.filter((option) => option.group === 'member')}
            clients={JSON.parse(root.dataset.clients)}
            active={select.value}
            action={fallback.action}
            edit={Boolean(fallback.elements.namedItem('returnTo'))}
            csrf={root.dataset.csrf}
            switchCsrf={fallback.querySelector<HTMLInputElement>('input[name="_token"]')?.value ?? ''}
        />,
    );
}
