import { ApiError, apiFetch } from '../api/client';
import { impactRequest } from './pl_category_impact';

const labels = {
  name: 'Название', parent: 'Родитель', code: 'Код', flow: 'Направление',
  expenseType: 'Вид расхода', type: 'Тип', formula: 'Формула', format: 'Формат',
};
const states = {
  disabled: 'ИИ отключён.', stale: 'Данные изменились. Запросите подсказку заново.',
  budget: 'Достигнут лимит ИИ.', failed: 'Не удалось получить подсказку. Повторите запрос.',
  pending: 'Готовим подсказку…',
};

function append(parent, tag, text) {
  const child = document.createElement(tag);
  child.textContent = text;
  if (tag === 'button') {
    child.type = 'button';
    child.className = 'btn btn-sm my-2';
  }
  parent.append(child);
  return child;
}

function apply(entries, undo) {
  for (const { control, before, value } of entries) {
    if (undo && control.value !== value) continue;
    control.value = undo ? before : value;
    control.dispatchEvent(new Event('change', { bubbles: true }));
  }
}

export function initAdvice(form, showImpact) {
  const output = form.querySelector('[data-pl-proposal]');
  if (!output) return;
  const instruction = form.querySelector('[data-pl-instruction]');
  const compose = form.querySelector('[data-pl-compose]');
  const undo = form.querySelector('[data-pl-undo]');
  const csrfToken = form.querySelector('[data-pl-check]').dataset.token;
  let controller;
  let previous = [];

  function reset(event) {
    if (output.contains(event?.target ?? null)) return;
    controller?.abort();
    output.replaceChildren();
    compose.disabled = form.querySelector('[data-pl-category-formula]').disabled;
  }

  function choose(fields, signal) {
    const choices = [];
    for (const [key, label] of Object.entries(labels)) {
      if (typeof fields[key] !== 'string') continue;
      const control = form.querySelector('[name$="[' + key + ']"]');
      if (!control) continue;
      const option = Array.from(control.options ?? []).find((item) => (item.dataset.kind ?? item.value) === fields[key]);
      if (control.options && !option) continue;
      const value = option?.value ?? fields[key];
      const before = control.value;
      if (before === value) continue;
      const line = append(output, 'label', '');
      line.className = 'd-block my-1';
      const box = append(line, 'input', '');
      box.type = 'checkbox';
      line.append(' ' + label + ' — ' + (control.selectedOptions?.[0]?.text || before || 'пусто') + ' → ' + (option?.text || value));
      choices.push({ box, control, before, value, key });
    }
    if (!choices.length) {
      append(output, 'div', 'Нет новых полей для подстановки.');
      return;
    }
    const check = append(output, 'button', 'Проверить выбранное');
    check.disabled = true;
    const preview = append(output, 'div', '');
    let request;
    const selected = () => choices.filter(({ box }) => box.checked);
    for (const { box } of choices) {
      box.onchange = () => {
        request?.abort();
        check.disabled = !selected().length;
        preview.replaceChildren();
      };
    }
    check.onclick = async () => {
      const entries = selected();
      const original = impactRequest(form);
      const fields = { ...original.fields };
      for (const entry of entries) fields[entry.key] = entry.value;
      check.disabled = true;
      preview.textContent = 'Проверяем влияние…';
      request = new AbortController();
      const active = request;
      signal.addEventListener('abort', () => active.abort(), { once: true });
      try {
        const report = await apiFetch('/pl-categories/assistant/impact', {
          method: 'POST', signal: active.signal, csrfToken, body: { ...original, fields },
        });
        if (active.signal.aborted) return;
        preview.textContent = report.period + ' · Зависимости — ' + (report.depends.join(', ') || 'нет');
        for (const row of report.rows) {
          append(preview, 'div', row.name + ' — ' + row.before + ' → ' + row.after + ' (' + row.delta + ')');
        }
        append(preview, 'button', 'Заполнить форму').onclick = () => {
          if (active.signal.aborted || JSON.stringify(original) !== JSON.stringify(impactRequest(form))) return;
          previous = entries;
          apply(entries, false);
          undo.hidden = false;
          showImpact(report);
          output.textContent = 'Поля заполнены. Изменения ещё не сохранены.';
        };
      } catch (error) {
        if (!active.signal.aborted) {
          preview.textContent = error instanceof ApiError && error.status === 422 ? error.message : 'Расчёт недоступен. Повторите проверку.';
        }
      } finally {
        if (!active.signal.aborted) check.disabled = false;
      }
    };
  }

  async function ask(formula) {
    reset();
    controller = new AbortController();
    const { signal } = controller;
    const { id, fields } = impactRequest(form);
    const goal = formula ? 'formula' : (id ? 'edit' : 'create');
    const body = { id, goal, title: fields.name, instruction: instruction.value };
    output.textContent = states.pending;
    async function fetchAdvice(mode) {
      try {
        const result = await apiFetch('/pl-categories/assistant/' + mode, { method: 'POST', signal, csrfToken, body });
        if (signal.aborted) return;
        output.textContent = states[result.state] ?? result.reason;
        if (result.partial) append(output, 'div', 'ИИ получил только первые 150 статей.');
        for (const key of result.similar) {
          const link = append(output, 'a', 'Похожая статья — ' + result.paths[key]);
          link.className = 'd-block';
          link.href = '/pl-categories/' + encodeURIComponent(key) + '/edit';
          link.target = '_blank';
          link.rel = 'noopener';
        }
        if (result.question) append(output, 'div', result.question);
        else if (result.state === 'ready') choose(result.fields, signal);
        if (result.state === 'pending') {
          const timer = window.setTimeout(() => fetchAdvice('advice-status'), 15000);
          signal.addEventListener('abort', () => window.clearTimeout(timer), { once: true });
        }
      } catch (error) {
        if (!signal.aborted) output.textContent = error instanceof ApiError && error.status === 422 ? error.message : states.failed;
      }
    }
    await fetchAdvice('advice');
  }

  form.addEventListener('input', reset);
  form.addEventListener('change', reset);
  form.querySelector('[data-pl-advice]').onclick = () => ask(false);
  compose.onclick = () => ask(true);
  undo.onclick = () => {
    apply(previous, true);
    previous = [];
    undo.hidden = true;
  };
  reset();
}
