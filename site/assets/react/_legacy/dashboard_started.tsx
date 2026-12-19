import React from 'react';
import { createRoot } from 'react-dom/client';
import type { Root } from 'react-dom/client';
import { DashboardGrid } from './Dashboard/DashboardGrid.js';

function mountReactStarted() {
    const el = document.getElementById('react-dashboard-started') as (HTMLElement & { __reactRoot?: Root }) | null;
    if (!el || el.__reactRoot) {
        return;
    }

    const defaultPreset = el.dataset.defaultPreset || 'month';
    const defaultCurrency = el.dataset.defaultCurrency || 'RUB';
    const root = createRoot(el);
    el.__reactRoot = root;

    root.render(<DashboardGrid defaultPreset={defaultPreset} defaultCurrency={defaultCurrency} />);
}

window.addEventListener('DOMContentLoaded', mountReactStarted);
