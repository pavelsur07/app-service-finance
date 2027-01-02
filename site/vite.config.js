import { defineConfig } from "vite";
import { resolve } from "node:path";
import { fileURLToPath } from "node:url";
import symfonyPlugin from "vite-plugin-symfony";
import react from '@vitejs/plugin-react';

const __dirname = fileURLToPath(new URL('.', import.meta.url));

export default defineConfig({
    plugins: [
        react(),
        symfonyPlugin({ stimulus: true }),
    ],
    resolve: {
        alias: {
            '@': resolve(__dirname, 'assets'),
            'react': resolve(__dirname, 'node_modules/react'),
            'react-dom': resolve(__dirname, 'node_modules/react-dom'),
        },
    },
    // Настройки для продакшен-сборки (внутри Docker)
    build: {
        outDir: "public/build", // Явно говорим, куда класть результат
        rollupOptions: {
            input: {
                app: "./assets/app.js",
                api_settings: "./assets/pages/api_settings.js",
                legacy_app: "./assets/legacy-app.js",
                admin_shell_runtime: "./assets/admin_shell_runtime.js",
                design_tokens: "./assets/styles/design-tokens.css",
                auth: "./assets/pages/auth.js",
                admin_shell: "./assets/styles/pages/admin-shell.css",
                vf_custom_classes: "./assets/styles/vf-custom-classes.css",
                marketplace_economics: "./assets/pages/marketplace_economics.js",
                marketplace_coverage: "./assets/styles/pages/marketplace-coverage.css",
                dashboard: "./assets/react/_legacy/dashboard_started.tsx", // Точка ./ обязательна!
                finance_balance_dynamics: "./assets/react/_legacy/finance-balance-dynamics-page.tsx",
                marketplace_analytics_page: "./assets/react/_legacy/marketplace-analytics-page.tsx",
                unit_extended_page: "./assets/react/entrypoints/unit_extended_page.tsx",
                ad_efficiency_page: "./assets/react/_legacy/ad-efficiency-page.tsx",
                ingestion_verification_coverage_page: "./assets/react/_legacy/ingestion-verification-coverage-page.tsx",
                ingestion_verification_reconciliation_page: "./assets/react/_legacy/ingestion-verification-reconciliation-page.tsx",
                ingestion_verification_issues_page: "./assets/react/_legacy/ingestion-verification-issues-page.tsx",
                ingestion_verification_financial_summary_page: "./assets/react/_legacy/ingestion-verification-financial-summary-page.tsx",
                budget_page: "./assets/react/entrypoints/budget_page.tsx",
                documents_page: "./assets/react/entrypoints/documents_page.tsx",
                document_pages: "./assets/react/entrypoints/document_pages.tsx",
                payroll_page: "./assets/react/entrypoints/payroll_page.tsx",
                cash_transactions_page: "./assets/react/entrypoints/cash_transactions_page.tsx",
                cash_operations_pages: "./assets/react/entrypoints/cash_operations_pages.tsx",
                cash_operation_pages: "./assets/react/entrypoints/cash_operation_pages.tsx",
                cash_transfer_pages: "./assets/react/entrypoints/cash_transfer_pages.tsx",
                cash_import_pages: "./assets/react/entrypoints/cash_import_pages.tsx",
                cash_assignment_page: "./assets/react/entrypoints/cash_assignment_page.tsx",
                onec_documents_page: "./assets/react/entrypoints/onec_documents_page.tsx",
                onec_connection_page: "./assets/react/entrypoints/onec_connection_page.tsx",
                deal_form: "./assets/react/entrypoints/deal_form.tsx",
                deals_page: "./assets/react/entrypoints/deals_page.tsx",
                deal_card_page: "./assets/react/entrypoints/deal_card_page.tsx",
                charge_type_form: "./assets/react/entrypoints/charge_type_form.tsx",
                charge_types_page: "./assets/react/entrypoints/charge_types_page.tsx",
                cashflow_report: "./assets/react/entrypoints/cashflow_report.tsx",
                account_balances_page: "./assets/react/entrypoints/account_balances_page.tsx",
                money_accounts_page: "./assets/react/entrypoints/money_accounts_page.tsx",
                cash_calendar_page: "./assets/react/entrypoints/cash_calendar_page.tsx",
                cash_auto_rules_page: "./assets/react/entrypoints/cash_auto_rules_page.tsx",
                cashflow_categories_page: "./assets/react/entrypoints/cashflow_categories_page.tsx",
                pl_categories_page: "./assets/react/entrypoints/pl_categories_page.tsx",
                counterparties_page: "./assets/react/entrypoints/counterparties_page.tsx",
                balance_structure_page: "./assets/react/entrypoints/balance_structure_page.tsx",
                balance_accounts_page: "./assets/react/entrypoints/balance_accounts_page.tsx",
                balance_report_page: "./assets/react/entrypoints/balance_report_page.tsx",
                balance_movements_page: "./assets/react/entrypoints/balance_movements_page.tsx",
                balance_card_page: "./assets/react/entrypoints/balance_card_page.tsx",
                balance_journal_page: "./assets/react/entrypoints/balance_journal_page.tsx",
                balance_access_page: "./assets/react/entrypoints/balance_access_page.tsx",
                balance_setup_page: "./assets/react/entrypoints/balance_setup_page.tsx",
                balance_sync_page: "./assets/react/entrypoints/balance_sync_page.tsx",
                balance_history_page: "./assets/react/entrypoints/balance_history_page.tsx",
                balance_periods_page: "./assets/react/entrypoints/balance_periods_page.tsx",
                balance_target_page: "./assets/react/entrypoints/balance_target_page.tsx",
                balance_cash_page: "./assets/react/entrypoints/balance_cash_page.tsx",
                balance_document_page: "./assets/react/entrypoints/balance_document_page.tsx",
                pl_report_page: "./assets/react/entrypoints/pl_report_page.tsx",
                partners: "./assets/react/entrypoints/partners.tsx",
                partner_switcher: "./assets/react/entrypoints/partner_switcher.tsx",
                partner_cash: "./assets/react/entrypoints/partner_cash.tsx",
                marketplace_economics_sku_page: "./assets/react/entrypoints/marketplace_economics_sku_page.tsx",
                marketplace_economics_self_buyouts_page: "./assets/react/entrypoints/marketplace_economics_self_buyouts_page.tsx",
                marketplace_funnel_page: "./assets/react/entrypoints/marketplace_funnel_page.tsx",
                marketplace_sales_plan_page: "./assets/react/entrypoints/marketplace_sales_plan_page.tsx",
            },
        }
    },
    // Настройки для локальной разработки, чтобы ничего не сломалось
    server: {
        host: '0.0.0.0',
        port: 5173,
        strictPort: true,
        watch: {
            usePolling: true,
        },
        hmr: {
            host: 'localhost',
        }
    }
});
