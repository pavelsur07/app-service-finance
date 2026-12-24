<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Cash\Application\DTO\CashflowCategoryNode;
use App\Cash\Enum\Transaction\CashflowFlowKind;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Company\Repository\ProjectDirectionRepository;
use App\Finance\Infrastructure\Normalizer\CashflowReportJsonFormatter;
use App\Report\Cashflow\CashflowReportBuilder;
use App\Report\Cashflow\CashflowReportParams;
use App\Report\Cashflow\CashflowReportRequestMapper;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
class ReportCashflowController extends AbstractController
{
    public function __construct(
        private ActiveCompanyService $activeCompanyService,
        private CashflowReportRequestMapper $mapper,
        private CashflowReportBuilder $builder,
        private CashflowReportJsonFormatter $jsonFormatter,
        private FinancialResponsibilityCenterFacade $responsibilityCenters,
        private ProjectDirectionRepository $projectDirections,
    ) {
    }

    #[Route('/finance/reports/cashflow/export.json', name: 'report_cashflow_export_json', methods: ['GET'])]
    public function exportJson(Request $request): JsonResponse
    {
        $company = $this->activeCompanyService->getActiveCompany();
        /** @var CashflowReportParams $params */
        $params = $this->mapper->fromRequest($request, $company, allowDashboardReconciliation: true);
        $payload = $this->builder->build($params);

        $formatted = $this->jsonFormatter->format($payload, [
            'include_exported_at' => true,
            'dataset' => 'cashflow',
            'include_filters' => true,
        ]);
        $dateFrom = $formatted['date_from'];
        $dateTo = $formatted['date_to'];

        $response = new JsonResponse($formatted);
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set(
            'Content-Disposition',
            \sprintf('attachment; filename="cashflow-report-%s_%s.json"', $dateFrom, $dateTo),
        );

        return $response;
    }

    #[Route('/finance/reports/cashflow', name: 'report_cashflow_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $company = $this->activeCompanyService->getActiveCompany();
        $projectDirections = $this->projectDirections->findByCompany($company);
        $responsibilityCenters = $this->responsibilityCenters->getActiveChoices((string) $company->getId());
        /** @var CashflowReportParams $params */
        $params = $this->mapper->fromRequest(
            $request,
            $company,
            $projectDirections,
            $responsibilityCenters,
            allowDashboardReconciliation: true,
            allowRubView: true,
        );
        $payload = $this->builder->build($params);
        $legacyResponsibilityCenterFilter = null === $params->responsibilityCenterIds
            && null !== $params->responsibilityCenterId;
        $selectedResponsibilityCenterIds = $params->responsibilityCenterIds;
        if ($legacyResponsibilityCenterFilter) {
            $selectedResponsibilityCenterIds = [$params->responsibilityCenterId];
        }

        return $this->render('report/cashflow.html.twig', $payload + [
            'tables' => $this->tables($payload),
            'projectDirections' => $projectDirections,
            'responsibilityCenters' => $responsibilityCenters,
            'selectedProjectDirectionIds' => $params->projectDirectionIds,
            'selectedResponsibilityCenterIds' => $selectedResponsibilityCenterIds,
            'selectedResponsibilityCenterId' => $params->responsibilityCenterId,
            'legacyResponsibilityCenterFilter' => $legacyResponsibilityCenterFilter,
            // Выбранный вид: остаётся «в рублях» и тогда, когда отчёт откатился к валютам из-за курса.
            'rubRequested' => $params->inRub,
        ]);
    }

    /**
     * Строки в порядке показа. Ссылки формируем на сервере, как в отчёте до переноса.
     *
     * @param array<string, mixed> $report
     *
     * @return list<array<string, mixed>>
     */
    private function tables(array $report): array
    {
        $tables = [];
        foreach ($report['visibleCurrencies'] as $currency) {
            $rows = [];
            $append = function (string $label, array $values, ?CashflowCategoryNode $category = null, bool $strong = false) use (&$rows, $report, $currency): void {
                $cells = [];
                foreach ($report['periods'] as $i => $period) {
                    $value = $values[$i] ?? 0;
                    $href = null;
                    if (null !== $category && null !== $report['drilldown'] && 0 != $value) {
                        $href = $this->generateUrl('cash_transaction_index', $report['drilldown'] + [
                            'categoryId' => $category->id,
                            'dateFrom' => max($period['start'], $report['date_from'])->format('Y-m-d'),
                            'dateTo' => $period['end']->format('Y-m-d'),
                            'currency' => null === $report['rub'] ? $currency : null,
                            'includeChildren' => $category->children ? 1 : null,
                        ]);
                    }
                    // Как VfMoneyExtension::normalize для float, без экспоненциальной записи.
                    $cells[] = ['value' => number_format($value, 6, '.', ''), 'href' => $href];
                }
                $rows[] = [
                    'label' => $label,
                    'strong' => $strong,
                    'id' => $category?->id,
                    'parent' => $category?->parentId,
                    'level' => $category?->level,
                    'expandable' => !empty($category->children),
                    'cells' => $cells,
                ];
            };
            $append('Сальдо на начало', $report['openings'][$currency], strong: true);
            $visit = static function (CashflowCategoryNode $node) use (&$visit, $append, $report, $currency): void {
                $append($node->name, $report['categoryTotals'][$node->id]['totals'][$currency] ?? [], $node);
                foreach ($node->children as $child) {
                    $visit($child);
                }
            };
            $technical = [];
            foreach ($report['categories'] as $root) {
                if (CashflowFlowKind::TECHNICAL === $root->flowKind) {
                    $technical[] = $root;
                } else {
                    $visit($root);
                }
            }
            if ($technical) {
                $rows[] = ['label' => 'Переводы и конвертации', 'strong' => true, 'cells' => []];
                foreach ($technical as $root) {
                    $visit($root);
                }
            }
            if (null !== $report['rub']) {
                $append('Курсовая разница', $report['rub']['fxDifference']);
            }
            $append('Сальдо на конец', $report['closings'][$currency], strong: true);
            $tables[] = ['currency' => $currency, 'rows' => $rows];
        }

        return $tables;
    }
}
