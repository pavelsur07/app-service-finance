import '../styles/pages/marketplace-economics.css';
import { stickyTable } from '../sticky_table.js';

// Закреплённая шапка и нижняя полоса прокрутки таблиц «Динамики», «Качества данных» и ОПиУ.
document.querySelectorAll('[data-economics-table]').forEach((card) => stickyTable(card));
