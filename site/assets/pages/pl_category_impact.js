import { ApiError, apiFetch } from '../api/client';

export function categoryFields(form) {
  const values = {};
  for (const element of form.querySelectorAll('input[name], select[name], textarea[name]')) {
    const field = element.name.match(/\[(\w+)\]$/)?.[1];
    if (field && field !== '_token') values[field] = element.value;
  }
  return values;
}

export function impactRequest(form) {
  const check = form.querySelector('[data-pl-check]');
  return {
    id: check.dataset.id, fields: categoryFields(form),
    from: form.querySelector('[data-pl-from]').value,
    to: form.querySelector('[data-pl-to]').value,
  };
}

export function initImpact(form) {
  const button = form.querySelector('[data-pl-impact]');
  if (!button) return;
  const message = form.querySelector('[data-pl-impact-message]');
  const output = form.querySelector('[data-pl-impact-output]');
  const body = output.querySelector('tbody');
  const csrfToken = form.querySelector('[data-pl-check]').dataset.token;
  let controller;
  let revision;
  let confirmed = false;

  function clear() {
    controller?.abort();
    revision = null;
    button.disabled = false;
    output.hidden = true;
    message.textContent = '';
  }

  function display(report) {
    body.replaceChildren();
    for (const row of report.rows) {
      const tr = body.insertRow();
      for (const value of [row.name, row.before, row.after, row.delta]) {
        tr.insertCell().textContent = value;
      }
    }
    const changes = report.changes.length ? report.changes.join(', ') : 'без изменений';
    message.textContent = [
      report.period, 'Поля — ' + changes, 'Операций статьи за всё время — ' + report.operations,
      'Прямые зависимости — ' + (report.depends.join(', ') || 'нет'),
    ].join(' · ');
    output.hidden = false;
  }

  async function compare(submit = false) {
    const previous = revision;
    controller?.abort();
    controller = new AbortController();
    const { signal } = controller;
    button.disabled = true;
    output.hidden = true;
    message.textContent = 'Сверяем отчёт…';
    const payload = impactRequest(form);
    try {
      const result = await apiFetch('/pl-categories/assistant/impact', {
        method: 'POST', signal, csrfToken, body: payload,
      });
      if (signal.aborted || JSON.stringify(payload) !== JSON.stringify(impactRequest(form))) return;
      revision = result.revision;
      display(result);
      if (submit && previous === revision) {
        confirmed = true;
        try { form.requestSubmit(); } finally { confirmed = false; }
      } else if (submit) {
        message.textContent = 'Данные изменились. Проверьте обновлённый расчёт перед сохранением. ' + message.textContent;
        output.scrollIntoView({ block: 'center' });
      }
    } catch (error) {
      if (signal.aborted) return;
      revision = null;
      message.textContent = 'Влияние не рассчитано. ' + (error instanceof ApiError && error.status === 422
        ? error.message : 'Повторите проверку.');
      if (submit) message.scrollIntoView({ block: 'center' });
    } finally {
      if (!signal.aborted) button.disabled = false;
    }
  }

  for (const month of form.querySelectorAll('[data-pl-from], [data-pl-to]')) {
    month.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter') return;
      event.preventDefault();
      if (!button.disabled) void compare();
    });
  }
  button.addEventListener('click', () => compare());
  output.querySelector('[data-pl-impact-close]').addEventListener('click', clear);
  form.addEventListener('input', clear);
  form.addEventListener('change', clear);
  form.addEventListener('submit', (event) => {
    if (confirmed) return;
    if (button.disabled || revision) {
      event.preventDefault();
      event.stopImmediatePropagation();
      if (!button.disabled) void compare(true);
    }
  }, true);
  return (report) => {
    clear();
    revision = report.revision;
    display(report);
  };
}
