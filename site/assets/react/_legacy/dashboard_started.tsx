import React from 'react';
import { createRoot } from 'react-dom/client';
// Обрати внимание: мы убрали расширение .js в конце. Vite сам найдет .tsx файл!
import { DashboardGrid } from './Dashboard/DashboardGrid.js';

function mountReactStarted() {
    const el = document.getElementById('react-dashboard-started');
    if (!el || el.__reactRoot) {
        return;
    }

    const defaultPreset = el.dataset.defaultPreset || 'month';
    const defaultCurrency = el.dataset.defaultCurrency || 'RUB';
    const root = createRoot(el);
    el.__reactRoot = root;

    // Смотри, как чисто! Вместо React.createElement используем нормальный JSX
    root.render(<DashboardGrid defaultPreset={defaultPreset} defaultCurrency={defaultCurrency} />);
}

window.addEventListener('DOMContentLoaded', mountReactStarted);
