/**
 * «Подключения» маркетплейсов (templates/marketplace/connections.html.twig): модал «Новое подключение»
 * (маркетплейс плитками, тип Seller/Performance для Ozon, подмена form.action, предвыбор с кнопки
 * «Подключить рекламу»), подстановка action и CSRF-токена в модалы загрузки за период и переобработки,
 * опрос статуса первичной загрузки. Выключение, удаление и реализацию Ozon ведёт общий confirm_modal.js.
 * Корень — [data-marketplace-connections]; ответ API статуса — только textContent.
 */
import { bootstrapModal } from '../bootstrap_modal.js';

const SPINNER = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>';
const POLL_MS = 15000;

function initAddConnection() {
  const modal = document.getElementById('modal-add-connection');
  const form = document.getElementById('form-add-connection');
  const marketplaceRadios = [...form.querySelectorAll('[data-connection-marketplace]')];
  const connectionTypeField = document.getElementById('field-connection-type');
  const perfRadio = document.getElementById('connection-type-performance');
  const sellerRadio = document.getElementById('connection-type-seller');
  const sellerBlock = form.querySelector('[data-connection-type-fields="seller"]');
  const perfBlock = form.querySelector('[data-connection-type-fields="performance"]');
  const sellerClientField = document.getElementById('field-seller-client-id');
  const sellerClientInput = document.getElementById('input-seller-client-id');

  const marketplace = () => marketplaceRadios.find((radio) => radio.checked)?.value ?? '';

  const setDisabledAll = (block, disabled) => {
    block.querySelectorAll('input, select, textarea').forEach((el) => {
      el.disabled = disabled;
    });
  };

  const applyConnectionType = () => {
    const isPerformance = perfRadio.checked;
    sellerBlock.hidden = isPerformance;
    perfBlock.hidden = !isPerformance;
    setDisabledAll(sellerBlock, isPerformance);
    setDisabledAll(perfBlock, !isPerformance);
    form.action = isPerformance ? form.dataset.performanceAction : form.dataset.sellerAction;
    if (isPerformance) return;

    // Для Seller поле Client-Id — только у Ozon.
    const isOzon = marketplace() === 'ozon';
    sellerClientField.hidden = !isOzon;
    sellerClientInput.required = isOzon;
    if (!isOzon) sellerClientInput.value = '';
  };

  // Performance API есть только у Ozon: у остальных блок типа скрыт, тип сбрасывается на Seller,
  // чтобы форма ушла на правильный endpoint.
  const applyMarketplace = () => {
    const isOzon = marketplace() === 'ozon';
    connectionTypeField.hidden = !isOzon;
    if (!isOzon) sellerRadio.checked = true;
    applyConnectionType();
  };

  marketplaceRadios.forEach((radio) => radio.addEventListener('change', applyMarketplace));
  [sellerRadio, perfRadio].forEach((radio) => radio.addEventListener('change', applyConnectionType));

  // Каждое открытие — чистая форма; кнопка «Подключить рекламу» сразу выбирает Ozon и Performance.
  modal.addEventListener('show.bs.modal', (event) => {
    const preset = event.relatedTarget?.dataset ?? {};
    form.reset();
    if (preset.presetMarketplace) {
      marketplaceRadios.forEach((radio) => {
        radio.checked = radio.value === preset.presetMarketplace;
      });
      (preset.presetType === 'performance' ? perfRadio : sellerRadio).checked = true;
    }
    applyMarketplace();
  });

  applyMarketplace();
}

const onModalShow = (id, handler) => {
  document.getElementById(id).addEventListener('show.bs.modal', (event) => handler(event.relatedTarget));
};

const busyOnSubmit = (button, label) => {
  button.disabled = true;
  button.innerHTML = `${SPINNER}${label}`;
};

function initModals() {
  const syncPeriodForm = document.getElementById('form-sync-period');
  onModalShow('modal-sync-period', (trigger) => {
    syncPeriodForm.action = trigger.dataset.action;
    document.getElementById('sync-period-token').value = trigger.dataset.token;
  });
  syncPeriodForm.addEventListener('submit', () => {
    busyOnSubmit(syncPeriodForm.querySelector('button[type="submit"]'), 'Загрузка...');
  });

  onModalShow('modal-reprocess', (trigger) => {
    document.getElementById('reprocess-marketplace').value = trigger.dataset.marketplace;
    document.querySelector('[data-reprocess-marketplace-name]').textContent = trigger.dataset.marketplaceName ?? '';
  });
  document.getElementById('form-reprocess').addEventListener('submit', () => {
    busyOnSubmit(document.getElementById('btn-reprocess'), 'Обработка...');
    // Модал закрывается, чтобы во время обработки была видна страница.
    bootstrapModal()?.getInstance(document.getElementById('modal-reprocess'))?.hide();
  });

  document.querySelectorAll('[data-connection-sync]').forEach((form) => {
    form.addEventListener('submit', () => busyOnSubmit(form.querySelector('button'), 'Запуск...'));
  });
}

// Подписи и цвета бейджа приходят из MarketplaceConnectionState через data-* узла статуса.
const showResult = (node, text, isError) => {
  const span = document.createElement('span');
  if (isError) span.className = 'text-danger';
  span.textContent = text;
  node.replaceChildren(span);

  const badge = node.closest('[data-connection-row]')?.querySelector('[data-connection-badge]');
  if (badge) {
    const { doneLabel, doneTone, errorLabel, errorTone } = node.dataset;
    badge.className = `badge bg-${isError ? errorTone : doneTone}-lt`;
    badge.textContent = isError ? errorLabel : doneLabel;
  }
};

// Опрос первичной загрузки: один таймер на страницу; сетевая ошибка — опрос продолжается.
function pollInitialSync() {
  let pending = [...document.querySelectorAll('[data-status-url]')];
  if (pending.length === 0) return;

  const interval = setInterval(() => {
    pending.forEach((node) => {
      fetch(node.dataset.statusUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then((r) => r.json())
        .then((data) => {
          if (data.status === 'synced') {
            showResult(node, `Последняя синхронизация: ${data.lastSyncAt}`, false);
          } else if (data.status === 'error') {
            showResult(node, `Первичная загрузка не удалась: ${data.lastSyncError ?? ''}`, true);
          } else {
            return;
          }
          pending = pending.filter((n) => n !== node);
          if (pending.length === 0) clearInterval(interval);
        })
        .catch(() => {});
    });
  }, POLL_MS);
}

export function initMarketplaceConnections() {
  if (!document.querySelector('[data-marketplace-connections]')) return;
  initAddConnection();
  initModals();
  pollInitialSync();
}
