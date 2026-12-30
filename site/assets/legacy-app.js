import './styles/legacy-app.css';
import './styles/components/dds-pickers.css';
import './styles/pages/dds-operation.css';
import './styles/pages/budget.css';
import './styles/pages/settlement.css';
import './styles/pages/cash-category-review.css';
import './styles/pages/moysklad-mappings.css';
import './styles/pages/balance.css';
import './styles/pages/pl-filter-controls.css';
import './styles/pages/pl-preview.css';
import './styles/pages/dashboard.css';
import './styles/pages/integrations.css';
import './styles/pages/auto-rules.css';
import './styles/pages/report-raw.css';
import './styles/pages/marketplace-ads-debug.css';
import './styles/pages/money-account-new.css';
import './styles/pages/marketplace-ads.css';
import './styles/pages/marketplace-inventory.css';
import './page_company.js';
import './bootstrap.js';
import './project_direction_picker.js';
import './counterparty_picker.js';
import './picker_pill.js';
import './confirm_modal.js';
import './autosubmit.js';
import './busy_submit.js';
import { showFlashToasts } from './flash_toasts.js';
import { initDdsTreePickers, observeDdsTreePickers } from './dds_tree_picker.js';
import { initSettlementUi } from './pages/settlement.js';
import { initMoneyAccountForm } from './pages/money_account.js';
import { initPlCategoryEdit } from './pages/pl_category_edit.js';
import { initProductImportStatus } from './pages/product_import_status.js';
import { initTaxProfileFields } from './tax_profile_fields.js';
import { initMonthClose } from './pages/month_close.js';
import { initMarketplaceIndex } from './pages/marketplace_index.js';
import { initCostMappings } from './pages/cost_mappings.js';
import { initCostPlMapping } from './pages/cost_pl_mapping.js';
import { initDefaultSaleMapping } from './pages/default_sale_mapping.js';
import { initMarketplaceAds } from './pages/marketplace_ads.js';
import { initListingsIndex } from './pages/listings_index.js';
import { initListingTags } from './pages/listing_tags.js';
import { initMarketplaceConnections } from './pages/marketplace_connections.js';
import { initPlTree } from './pages/pl_tree.js';
import { initMarketplaceInventory } from './pages/marketplace_inventory.js';
import { initCashflowReport } from './pages/cashflow_report.js';
import { initOzonAdsDebug } from './pages/ozon_ads_debug.js';
import { initMarketplaceUnmapped } from './pages/marketplace_unmapped.js';
import { initMoySkladMappings } from './pages/moysklad_mappings.js';
import { initTelegramIntegration } from './pages/telegram_integration.js';
import { initOzonReconciliation } from './pages/ozon_reconciliation.js';
import { initCompanyMembers } from './pages/company_members.js';
import { initCompanyEditTabs } from './pages/company_edit.js';
import { initProductShow } from './pages/product_show.js';
import { initBillingTariff } from './pages/billing_tariff.js';
import { initIntegrationsMarketplace } from './pages/integrations_marketplace.js';

// Period presets (partials/_period_presets.html.twig): dates come from the server.
document.addEventListener('click', (event) => {
  const button = event.target instanceof Element ? event.target.closest('[data-period-from]') : null;
  const group = button?.closest('[data-period-presets]');
  if (!button || !(group instanceof HTMLElement)) return;
  const from = document.querySelector(group.dataset.periodFromInput ?? '');
  const to = document.querySelector(group.dataset.periodToInput ?? '');
  if (!(from instanceof HTMLInputElement) || !(to instanceof HTMLInputElement)) return;
  from.value = button.dataset.periodFrom ?? '';
  to.value = button.dataset.periodTo ?? '';
});

// Виджеты «Статья ДДС» / «Категория ОПиУ» (partials/_dds_tree_picker.html.twig) поверх
// select формы, в том числе в строках, добавленных позже (коллекция операций документа);
// страница «Операция ДДС» — после виджетов (её снимок формы видит их значения).
const initDds = () => {
  initDdsTreePickers();
  observeDdsTreePickers();
  initSettlementUi();
  initMoneyAccountForm();
  initPlCategoryEdit();
  initProductImportStatus();
  initTaxProfileFields();
  initMonthClose();
  initMarketplaceIndex();
  initCostMappings();
  initCostPlMapping();
  initDefaultSaleMapping();
  initMarketplaceAds();
  initListingsIndex();
  initListingTags();
  initMarketplaceConnections();
  initPlTree();
  initMarketplaceInventory();
  initCashflowReport();
  initOzonAdsDebug();
  initMarketplaceUnmapped();
  initMoySkladMappings();
  initTelegramIntegration();
  initOzonReconciliation();
  initCompanyMembers();
  initCompanyEditTabs();
  initProductShow();
  initBillingTariff();
  initIntegrationsMarketplace();
  showFlashToasts();
};
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initDds);
} else {
  initDds();
}
