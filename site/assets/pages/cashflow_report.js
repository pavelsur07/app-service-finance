/** Раскрытие статей группового отчёта. */
const COLLAPSED = '▶';
const EXPANDED = '▼';

const setExpanded = (button, expanded) => {
  button.setAttribute('aria-expanded', String(expanded));
  button.textContent = expanded ? EXPANDED : COLLAPSED;
};

const setBranchExpanded = (parent, expand) => {
  const level = Number(parent.dataset.level);
  setExpanded(parent.querySelector('.cf-toggle'), expand);
  for (let row = parent.nextElementSibling; row && Number(row.dataset.level) > level; row = row.nextElementSibling) {
    row.hidden = !expand || Number(row.dataset.level) !== level + 1;
    if (!expand) {
      const childButton = row.querySelector('.cf-toggle');
      if (childButton) setExpanded(childButton, false);
    }
  }
};

export function initCashflowReport() {
  document.querySelectorAll('[data-cashflow-report]').forEach((table) => {
    table.addEventListener('click', (event) => {
      const button = event.target.closest('.cf-toggle');
      if (!button) return;
      const parent = button.closest('tr');
      const expand = button.getAttribute('aria-expanded') !== 'true';
      setBranchExpanded(parent, expand);
    });
  });
}
