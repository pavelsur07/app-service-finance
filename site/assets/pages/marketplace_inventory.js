/**
 * «Товары и остатки» (templates/marketplace/inventory/index.html.twig): модал «Себестоимость» получает
 * action, CSRF-токен и название листинга с кнопки; модал импорта себестоимости переключает тип
 * идентификатора (SKU Ozon — только для Ozon), подпись колонки A и предупреждение по артикулу продавца.
 * Корень — [data-marketplace-inventory].
 */
const SUPPLIER_WARNING = {
  wildberries: 'Артикул продавца Wildberries берется из vendorCode карточки, регистр букв не учитывается. Одна цена будет применена ко всем размерам с этим артикулом. Артикулы, отличающиеся только регистром, будут пропущены с ошибкой — для них используйте импорт по баркоду.',
  ozon: 'Артикул продавца Ozon берется из offer_id. Перед загрузкой по артикулу продавца убедитесь, что выполнена синхронизация баркодов/артикулов Ozon.',
  other: 'Выберите маркетплейс, чтобы увидеть правила импорта по артикулу продавца.',
};

function initSetCost() {
  document.getElementById('modal-set-cost')?.addEventListener('show.bs.modal', (event) => {
    const btn = event.relatedTarget;
    document.getElementById('form-set-cost').action = btn.getAttribute('data-action');
    document.getElementById('modal-set-cost-name').textContent = btn.getAttribute('data-listing-name');
    document.getElementById('form-set-cost').reset();
    document.getElementById('set-cost-token').value = btn.getAttribute('data-token');
  });
}

function initImportCost() {
  const modal = document.getElementById('modal-import-cost');
  if (!modal) return;
  const marketplaceSelect = modal.querySelector('select[name="marketplace"]');
  const identifierSelect = document.getElementById('import-cost-identifier-type');
  const formatALabel = document.getElementById('import-cost-format-a');
  const supplierWarning = document.getElementById('import-cost-supplier-warning');
  const supplierWarningText = document.getElementById('import-cost-supplier-warning-text');
  if (!marketplaceSelect || !identifierSelect || !formatALabel || !supplierWarning || !supplierWarningText) return;

  const updateState = () => {
    const isOzon = marketplaceSelect.value === 'ozon';
    const isWildberries = marketplaceSelect.value === 'wildberries';

    Array.from(identifierSelect.options).forEach((option) => {
      if (option.value === 'marketplace_sku') {
        option.disabled = !isOzon;
        option.hidden = !isOzon;
      }
    });
    if (!isOzon && identifierSelect.value === 'marketplace_sku') identifierSelect.value = 'barcode';

    if (identifierSelect.value === 'marketplace_sku') {
      formatALabel.textContent = 'Колонка A — SKU Ozon';
    } else if (identifierSelect.value === 'supplier_sku') {
      if (isWildberries) formatALabel.textContent = 'Колонка A — Артикул продавца Wildberries / vendorCode';
      else if (isOzon) formatALabel.textContent = 'Колонка A — Артикул продавца Ozon / offer_id';
      else formatALabel.textContent = 'Колонка A — Артикул продавца';
    } else {
      formatALabel.textContent = 'Колонка A — Баркод товара';
    }

    supplierWarning.classList.toggle('d-none', identifierSelect.value !== 'supplier_sku');
    supplierWarningText.textContent = SUPPLIER_WARNING[isWildberries ? 'wildberries' : (isOzon ? 'ozon' : 'other')];
  };

  marketplaceSelect.addEventListener('change', updateState);
  identifierSelect.addEventListener('change', updateState);
  modal.addEventListener('show.bs.modal', () => {
    const currentMarket = document.querySelector('[data-inventory-filters] input[name="marketplace"]')?.value ?? '';
    marketplaceSelect.value = ['ozon', 'wildberries'].includes(currentMarket) ? currentMarket : '';
    updateState();
  });
  updateState();
}

function initListNavigation(root) {
  const view = root.querySelector('[data-inventory-view]');
  const exportLink = root.querySelector('[data-inventory-export]');
  const status = root.querySelector('[data-inventory-status]');
  const error = root.querySelector('[data-inventory-error]');
  const retryLink = error.querySelector('a');
  const jobs = root.querySelector('[data-inventory-jobs]');
  const dismissedJobs = new Set();
  let pending;

  jobs.addEventListener('close.bs.alert', (event) => {
    dismissedJobs.add(event.target.dataset.inventoryJob);
  });

  async function load(url, push, focusId, moveToSummary = false) {
    pending?.abort();
    const request = new AbortController();
    pending = request;
    let updated = false;
    view.setAttribute('aria-busy', 'true');
    view.querySelector('[data-inventory-results]').inert = true;
    if (exportLink) exportLink.inert = true;
    error.classList.add('d-none');
    status.textContent = 'Загрузка…';

    try {
      const response = await fetch(url, { signal: request.signal, cache: 'no-store' });
      if (request.signal.aborted) return;
      if (response.status === 401 || response.status === 403) {
        location.assign(response.url || url);
        return;
      }
      if (!response.ok) throw new Error(String(response.status));
      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      if (request.signal.aborted) return;
      const fresh = page.querySelector('[data-inventory-view]');
      const refreshedExport = page.querySelector('[data-inventory-export]');
      if (!fresh || fresh.dataset.company !== view.dataset.company ||
          fresh.dataset.canWrite !== view.dataset.canWrite || Boolean(refreshedExport) !== Boolean(exportLink)) {
        location.assign(response.url || url);
        return;
      }

      if (location.href !== url && push) history.pushState(null, '', url);
      const active = document.activeElement;
      const restoreFocus = active === document.body || view.contains(active);
      view.replaceChildren(...fresh.childNodes);
      if (exportLink && refreshedExport) exportLink.href = refreshedExport.getAttribute('href');
      const freshJobs = page.querySelector('[data-inventory-jobs]');
      if (freshJobs && !jobs.querySelector('.modal.show')) {
        freshJobs.querySelectorAll('[data-inventory-job]').forEach((job) => {
          if (dismissedJobs.has(job.dataset.inventoryJob)) job.remove();
        });
        jobs.replaceChildren(...freshJobs.childNodes);
      }

      updated = true;
      const summary = view.querySelector('[data-inventory-summary]');
      status.textContent = summary.textContent.trim().replace(/\s+/g, ' ');
      if (restoreFocus && push) {
        const original = focusId ? document.getElementById(focusId) : null;
        (original ?? summary).focus({ preventScroll: !moveToSummary });
      }
    } catch {
      if (request.signal.aborted) return;
      retryLink.href = url;
      error.classList.remove('d-none');
      status.textContent = '';
    } finally {
      if (pending === request) {
        pending = undefined;
        view.removeAttribute('aria-busy');
        view.querySelector('[data-inventory-results]').inert = !updated;
        if (exportLink) exportLink.inert = !updated;
      }
    }
  }

  root.addEventListener('submit', (event) => {
    const form = event.target;
    if (!form.matches('[data-inventory-filters]')) return;
    event.preventDefault();
    const url = new URL(form.action);
    for (const [name, value] of new FormData(form)) {
      if (typeof value === 'string' && value.trim() !== '') url.searchParams.set(name, value.trim());
    }
    void load(url.href, true, document.activeElement?.id || 'inventory-search');
  });

  root.addEventListener('change', (event) => {
    if (event.target.matches('[data-inventory-filters] select')) event.target.form.requestSubmit();
  });

  root.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const link = event.target.closest('a[data-inventory-nav], [data-inventory-pagination] a, [data-inventory-error] a');
    if (!link) return;
    event.preventDefault();
    void load(link.href, true, link.id, Boolean(link.closest('[data-inventory-pagination]')));
  });

  window.addEventListener('popstate', () => {
    void load(location.href, false);
  });
}

export function initMarketplaceInventory() {
  const root = document.querySelector('[data-marketplace-inventory]');
  if (!root) return;
  initSetCost();
  initImportCost();
  initListNavigation(root);
}
