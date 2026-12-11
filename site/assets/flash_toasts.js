/**
 * Flash-тосты (partials/_flash.html.twig): Bootstrap Toast из Tabler (window.bootstrap задаёт _layout/legacy).
 * Без Tabler (CDN не ответил) тост просто остаётся видимым: сообщение важнее автоскрытия.
 */
export function showFlashToasts() {
  const Toast = (window.bootstrap || window.tabler?.bootstrap)?.Toast;
  document.querySelectorAll('.toast[data-bs-autohide]').forEach((toastEl) => {
    if (Toast) Toast.getOrCreateInstance(toastEl).show();
    else toastEl.classList.add('show');
  });
}
