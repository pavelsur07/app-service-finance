import '../styles/pages/marketplace-economics.css';
import { stickyTable } from '../sticky_table.js';

// Окно настройки колонок R1 (шестерёнка): скрытые колонки — в localStorage, новые колонки по умолчанию видны.
const COLUMNS_KEY = 'marketplace-economics:hidden-columns';

function initColumnPicker(picker) {
    const style = document.createElement('style');
    document.head.append(style);
    // только галочки этого вида: обязательные колонки не скрываются, выбор другого вида сохраняется
    const boxes = [...picker.querySelectorAll('input[type="checkbox"]:not([disabled])')];
    const summary = picker.querySelector('summary');
    const ids = boxes.map((box) => box.value);
    let hidden = [];
    try {
        const stored = JSON.parse(localStorage.getItem(COLUMNS_KEY) || '[]');
        hidden = Array.isArray(stored) ? stored.filter((id) => typeof id === 'string') : [];
    } catch {
        hidden = [];
    }
    function apply() {
        // фиксированная шапка — копия таблицы с тем же классом, правило скрывает колонку и в ней
        style.textContent = hidden.filter((id) => ids.includes(id))
            .map((id) => `.me-sku-table [data-column="${CSS.escape(id)}"]{display:none}`).join('');
        boxes.forEach((box) => box.checked = !hidden.includes(box.value));
        const hiddenCount = boxes.filter((box) => !box.checked).length;
        picker.classList.toggle('me-columns--filtered', hiddenCount > 0);
        const label = hiddenCount > 0 ? `Настроить колонки (скрыто: ${hiddenCount})` : 'Настроить колонки';
        summary.title = label;
        summary.querySelector('.visually-hidden').textContent = label;
        // группа шапки сужается до видимых колонок, пустая — прячется (и в фиксированной копии)
        document.querySelectorAll('.me-sku-table .me-col-group[data-columns]').forEach((group) => {
            const visible = group.dataset.columns.split(' ').filter((id) => !(ids.includes(id) && hidden.includes(id))).length;
            group.colSpan = Math.max(visible, 1);
            group.hidden = visible === 0;
        });
    }
    boxes.forEach((box) => box.addEventListener('change', () => {
        hidden = [...hidden.filter((id) => !ids.includes(id)), ...boxes.filter((b) => !b.checked).map((b) => b.value)];
        try {
            localStorage.setItem(COLUMNS_KEY, JSON.stringify(hidden));
        } catch {
            // приватный режим — выбор действует до перезагрузки
        }
        apply();
    }));
    document.addEventListener('click', (event) => {
        if (picker.open && !picker.contains(event.target)) picker.open = false;
    });
    picker.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            picker.open = false;
            summary.focus();
        }
    });
    apply();
}

document.querySelectorAll('[data-economics-columns]').forEach(initColumnPicker);
document.querySelectorAll('[data-economics-table]').forEach((card) => stickyTable(card));
