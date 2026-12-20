/**
 * «Проверка статей ДДС» (templates/cash/category_review/index.html.twig): решения без перезагрузки.
 * Форма [data-review-decision] уходит fetch-ем с partial=1; в ответ приходит та же страница с одной решённой
 * строкой — из неё берутся строка, сводка и группы. Без JS и при сбое — обычный POST и полная страница.
 */
import { showFlashToasts } from '../flash_toasts.js';

const ROOT = '.vf-category-review';
const UNDECIDED = '.vf-review-row:not(.vf-review-row--decided)';

/** Ответы применяются по порядку нажатий: иначе сводка показала бы счётчик более раннего ответа. */
let queue = Promise.resolve();
let pending = 0;
let reloadWhenIdle = false;

const replace = (root, fresh, selector) => {
  const next = fresh.querySelector(selector);
  if (next) root.querySelector(selector)?.replaceChildren(...next.childNodes);
};

const replaceGroups = (root, fresh) => {
  const closed = root.querySelector('.vf-review-groups:not([open])') !== null;
  replace(root, fresh, '[data-review-groups]');
  if (closed) root.querySelector('.vf-review-groups')?.removeAttribute('open');
};

/** Об успехе говорит сама строка, об отказе — тост. */
const showErrors = (page) => {
  page.querySelectorAll('.toast-container .toast:not(.text-bg-danger)').forEach((toast) => toast.remove());
  const container = page.querySelector('.toast-container');
  if (!container?.children.length) return;
  document.querySelectorAll('.toast-container').forEach((old) => old.remove());
  document.body.append(container);
  showFlashToasts();
};

/** Счётчик и «Закрыть проверку» — без порога: в нём может быть незаконченный ввод. */
const updateBar = (root, fresh) => {
  replace(root, fresh, '.vf-review-progress');
  const close = root.querySelector('.vf-review-close');
  if (close) close.disabled = fresh.querySelector('.vf-review-close')?.disabled ?? true;
};

const focusNext = (row) => {
  let next = row;
  while (next && !next.matches(UNDECIDED)) next = next.nextElementSibling;
  next?.querySelector('.vf-review-verdict button')?.focus();
};

const apply = (root, rowId, page, hadFocus) => {
  const fresh = page.querySelector(ROOT);
  replace(document, page, '.vf-review-totals');
  if (!rowId) {
    // Группа: её операций на странице может быть много — меняется вся карточка.
    root.replaceWith(fresh);
    showErrors(page);
    fresh.querySelector('.vf-review-verdict button')?.focus({ preventScroll: true });
    return;
  }
  updateBar(root, fresh);
  replace(root, fresh, '.vf-review-ai');
  replaceGroups(root, fresh);
  root.querySelectorAll('.vf-review-group').forEach((head) => {
    const next = fresh.querySelector(`.vf-review-group[data-kind="${head.dataset.kind}"]`);
    if (next) head.replaceChildren(...next.childNodes);
  });
  // Токен мог смениться (новая сессия): строки, которых ответ не касается, держат старый.
  const token = fresh.querySelector('input[name="_token"]')?.value;
  if (token) root.querySelectorAll('input[name="_token"]').forEach((input) => { input.value = token; });
  const row = document.getElementById(rowId);
  const freshRow = [...fresh.querySelectorAll('.vf-review-row')].find((node) => node.id === rowId);
  if (row && freshRow) row.replaceWith(freshRow);
  else row?.remove();
  showErrors(page);
  if (root.dataset.show !== 'all' && !root.querySelector(UNDECIDED)) {
    // Страница решена целиком — показать следующие нерешённые, когда уйдут и остальные нажатия.
    reloadWhenIdle = true;
    return;
  }
  if (hadFocus && freshRow) focusNext(freshRow);
};

const decide = async (form, body, rowId) => {
  const response = await fetch(form.getAttribute('action'), { method: 'POST', body });
  // Доступ к компании закрыт, активна другая — причину покажет сама страница.
  if (response.status === 409) {
    reloadWhenIdle = true;
    return;
  }
  const page = new DOMParser().parseFromString(await response.text(), 'text/html');
  const root = document.querySelector(ROOT);
  if (!response.ok) throw new Error(String(response.status));
  // Вход истёк — показать настоящую страницу.
  if (!root || !page.querySelector(ROOT)) {
    reloadWhenIdle = true;
    return;
  }
  const row = rowId && document.getElementById(rowId);
  const active = document.activeElement;
  apply(root, rowId, page, !active || active === document.body || !!row?.contains(active));
};

const onSubmit = (event) => {
  const form = event.target;
  if (!(form instanceof HTMLFormElement) || !form.matches('[data-review-decision]')) return;
  event.preventDefault();
  const row = form.closest('.vf-review-row') || form.closest('.vf-review-groups__row');
  if (row.getAttribute('aria-busy') === 'true') return;
  const body = new FormData(form);
  if (event.submitter?.name) body.append(event.submitter.name, event.submitter.value);
  body.append('partial', '1');
  row.setAttribute('aria-busy', 'true');
  pending += 1;
  queue = queue.then(() => decide(form, body, row.id || null)).catch(() => {
    // Решение могло и записаться — повторное нажатие безопасно (версия статьи на сервере).
    row.removeAttribute('aria-busy');
    const cell = row.querySelector('.vf-review-verdict');
    const error = cell.querySelector('[role="alert"]') || cell.appendChild(document.createElement('div'));
    error.setAttribute('role', 'alert');
    error.className = 'vf-ops-sub text-danger';
    error.textContent = 'Не удалось сохранить. Проверьте соединение и повторите.';
  }).finally(() => {
    pending -= 1;
    if (pending === 0 && reloadWhenIdle) window.location.reload();
  });
};

/** Группа: кнопка «Заменить у N» появляется после выбора статьи (до выбора скрыта стилями). */
const onChange = (event) => {
  if (!(event.target instanceof HTMLSelectElement)) return;
  event.target.closest('.vf-review-correct:not([data-autosubmit])')?.classList.toggle('is-picked', event.target.value !== '');
};

export function initCashCategoryReview() {
  if (!document.querySelector(ROOT)) return;
  document.addEventListener('submit', onSubmit);
  document.addEventListener('change', onChange);
  // Нажатия уходят по одному: уйти со страницы раньше — потерять оставшиеся.
  window.addEventListener('beforeunload', (event) => {
    if (pending > 0) event.preventDefault();
  });
}
