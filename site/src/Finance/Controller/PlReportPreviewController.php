<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Company\Application\DTO\FinancialResponsibilityCenterDTO;
use App\Company\Application\Service\AccountBootstrapper;
use App\Company\Entity\ProjectDirection;
use App\Company\Security\ModuleAccess;
use App\Finance\Application\Service\PLRegisterUpdater;
use App\Finance\Infrastructure\Export\PlReportXlsxExporter;
use App\Finance\Infrastructure\Http\PlReportPreviewParamsResolver;
use App\Finance\Report\PlReportPeriod;
use App\Finance\Report\PlReportPreviewBuilder;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class PlReportPreviewController extends AbstractController
{
    /**
     * Shell React-острова `pl-report`: справочники фильтров и адреса. Сам отчёт остров берёт
     * с `/api/finance/pl-report` с теми же параметрами, что в адресе страницы.
     */
    #[Route('/finance/report/preview', name: 'finance_report_preview', methods: ['GET'])]
    public function preview(
        Request $request,
        ActiveCompanyService $activeCompany,
        AccountBootstrapper $accountBootstrapper,
        PlReportPreviewParamsResolver $paramsResolver,
    ): Response {
        $company = $activeCompany->getActiveCompany();
        $companyId = (string) $company->getId();

        if ($accountBootstrapper->ensurePlSeeded($company)) {
            $this->addFlash(
                'info',
                'Для компании создана базовая структура ОПиУ. Настроить статьи можно в разделе "Справочники → ОПиУ (структура)".'
            );
        }

        $params = $paramsResolver->resolve($companyId, $request->query);
        $monthEnd = new \DateTimeImmutable('last day of this month');
        $preset = static fn (string $label, \DateTimeImmutable $from, \DateTimeImmutable $to): array => [
            'label' => $label,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
        ];

        return $this->render('finance/report/preview.html.twig', ['props' => [
            'companyId' => $companyId,
            'filters' => $params->filters(),
            'projects' => array_map(
                static fn (ProjectDirection $project): array => ['id' => (string) $project->getId(), 'name' => $project->getName()],
                $params->projects,
            ),
            'centers' => array_map(
                static fn (FinancialResponsibilityCenterDTO $center): array => ['id' => $center->id, 'name' => $center->name],
                $params->responsibilityCenters,
            ),
            'presets' => [
                $preset('С начала года', $monthEnd->setDate((int) $monthEnd->format('Y'), 1, 1), $monthEnd),
                $preset('Последние 3 месяца', new \DateTimeImmutable('first day of -2 months'), $monthEnd),
                $preset('Предыдущий месяц', new \DateTimeImmutable('first day of last month'), new \DateTimeImmutable('last day of last month')),
                $preset('Текущий месяц', new \DateTimeImmutable('first day of this month'), $monthEnd),
            ],
            'routes' => [
                'api' => $this->generateUrl('api_finance_pl_report'),
                'xlsx' => $this->generateUrl('finance_report_preview_xlsx'),
                'json' => $this->generateUrl('finance_report_preview_json'),
            ],
        ]]);
    }

    /**
     * Экспорт отчёта P&L в JSON для отладки и проверки.
     * Принимает те же query-параметры, что и /finance/report/preview.
     * Скачивает файл вида pl_report_2024-01-01_2024-03-31.json.
     */
    #[Route('/finance/report/preview/json', name: 'finance_report_preview_json', methods: ['GET'])]
    public function exportJson(
        Request $request,
        ActiveCompanyService $activeCompany,
        PlReportPreviewParamsResolver $paramsResolver,
        PlReportPreviewBuilder $reports,
    ): JsonResponse {
        $company = $activeCompany->getActiveCompany();
        $companyId = (string) $company->getId();
        $params = $paramsResolver->resolve($companyId, $request->query);
        $report = $reports->build($company, $params);
        $byProjects = null === $report->periods;

        $payload = [
            'meta' => [
                'company' => (string) $company->getName(),
                'company_id' => $companyId,
                'from' => $params->from->format('Y-m-d'),
                'to' => $params->to->format('Y-m-d'),
                ...($byProjects ? [] : ['grouping' => $params->grouping]),
                'layout' => $params->layout,
                ...($byProjects ? [] : ['project_direction_id' => $params->legacyProjectId]),
                'responsibility_center_id' => $params->legacyResponsibilityCenterId,
                'project_direction_ids' => $params->plural ? $params->selectedProjectIds : null,
                'responsibility_center_ids' => $params->plural ? $params->selectedResponsibilityCenterIds : null,
                'generated_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            ],
            ...($byProjects
                ? ['projects' => $report->projects, 'rows' => $report->rows]
                : [
                    'periods' => array_map(
                        static fn (PlReportPeriod $period): array => [
                            'id' => $period->id,
                            'label' => $period->label,
                            'from' => $period->from->format('Y-m-d'),
                            'to' => $period->to->format('Y-m-d'),
                        ],
                        $report->periods,
                    ),
                    'rows' => array_map(
                        static fn (array $row): array => [...$row, 'raw_values' => $report->rawValues[$row['id']] ?? []],
                        $report->rows,
                    ),
                ]),
            'warnings' => $report->warnings,
        ];

        $filename = sprintf(
            'pl_report_%s_%s.json',
            $params->from->format('Y-m-d'),
            $params->to->format('Y-m-d')
        );

        $response = new JsonResponse($payload, Response::HTTP_OK, [], false);
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set('Content-Disposition', sprintf('attachment; filename="%s"', $filename));

        return $response;
    }

    #[Route('/finance/report/preview/xlsx', name: 'finance_report_preview_xlsx', methods: ['GET'])]
    public function exportXlsx(
        Request $request,
        ActiveCompanyService $activeCompany,
        PlReportPreviewParamsResolver $paramsResolver,
        PlReportPreviewBuilder $reports,
        PlReportXlsxExporter $exporter,
    ): Response {
        $company = $activeCompany->getActiveCompany();
        $params = $paramsResolver->resolve((string) $company->getId(), $request->query);
        $report = $reports->build($company, $params);

        $file = tempnam(sys_get_temp_dir(), 'pl_report_export_');
        if (false === $file) {
            throw new \RuntimeException('Unable to create temporary file for export');
        }

        try {
            $exporter->export(
                null === $report->periods ? 'По проектам' : 'По периодам',
                array_map(
                    static fn (array $column): array => [
                        'id' => $column['id'],
                        'label' => $column['label'].($column['is_shared'] ? ' (Shared)' : ''),
                    ],
                    $report->columns(),
                ),
                $report->rows,
                $report->rawValues,
                $report->formats,
                $params->showMeta,
                $file,
                $report->warnings,
            );
        } catch (\Throwable $exception) {
            if (is_file($file)) {
                unlink($file);
            }

            throw $exception;
        }

        $response = new BinaryFileResponse($file);
        $response->deleteFileAfterSend(true);
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->setContentDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            sprintf(
                'pl-report_%s_%s_%s.xlsx',
                $params->layout,
                $params->from->format('Y-m-d'),
                $params->to->format('Y-m-d'),
            ),
        );
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate');
        $response->headers->set('Accept-Ranges', 'none');

        return $response;
    }

    #[Route('/finance/report/preview/recalc', name: 'finance_report_preview_recalc', methods: ['POST'])]
    #[IsGranted(ModuleAccess::FINANCE_WRITE)]
    public function recalc(
        Request $request,
        ActiveCompanyService $activeCompany,
        PLRegisterUpdater $registerUpdater,
    ): RedirectResponse {
        if (!$this->isCsrfTokenValid('recalc_pl_preview', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Неверный CSRF-токен.');

            return $this->redirectToRoute('finance_report_preview', $this->previewRedirectParameters($request));
        }

        $company = $activeCompany->getActiveCompany();

        $fromInput = (string) $request->request->get('recalc_from');
        $toInput = (string) ($request->request->get('recalc_to') ?? $request->request->get('to'));

        try {
            $from = (new \DateTimeImmutable($fromInput))->setTime(0, 0, 0);
        } catch (\Throwable) {
            $this->addFlash('danger', 'Неверная дата начала пересчёта.');

            return $this->redirectToRoute('finance_report_preview', $this->previewRedirectParameters($request));
        }

        try {
            $to = $toInput
                ? (new \DateTimeImmutable((string) $toInput))->setTime(0, 0, 0)
                : (new \DateTimeImmutable('today'))->setTime(0, 0, 0);
        } catch (\Throwable) {
            $this->addFlash('danger', 'Неверная дата окончания пересчёта.');

            return $this->redirectToRoute('finance_report_preview', $this->previewRedirectParameters($request));
        }

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        try {
            $registerUpdater->recalcRange($company, $from, $to);
            $this->addFlash('success', sprintf(
                'Пересчёт P&L выполнен: %s — %s.',
                $from->format('d.m.Y'),
                $to->format('d.m.Y')
            ));
        } catch (\Throwable $exception) {
            $this->addFlash('danger', 'Ошибка пересчёта: '.$exception->getMessage());
        }

        return $this->redirectToRoute('finance_report_preview', $this->previewRedirectParameters(
            $request,
            $from->format('Y-m-d'),
            $to->format('Y-m-d'),
        ));
    }

    /** @return array<string, mixed> */
    private function previewRedirectParameters(
        Request $request,
        ?string $defaultFrom = null,
        ?string $defaultTo = null,
    ): array {
        $parameters = [
            'grouping' => $request->request->get('grouping', 'month'),
            'from' => $request->request->get('from', $defaultFrom),
            'to' => $request->request->get('to', $defaultTo),
            'layout' => $request->request->get('layout', 'periods'),
            'show_meta' => $request->request->getBoolean('show_meta'),
            'projectDirectionId' => $request->request->get('projectDirectionId'),
            'responsibilityCenterId' => $request->request->get('responsibilityCenterId'),
        ];

        $submitted = $request->request->all();
        if ($request->request->getBoolean('dimensionFiltersPresent')) {
            $parameters['dimensionFiltersPresent'] = 1;
        }
        if ($request->request->getBoolean('projectFiltersPresent')) {
            $parameters['projectFiltersPresent'] = 1;
        }
        if ($request->request->getBoolean('responsibilityCenterFiltersPresent')) {
            $parameters['responsibilityCenterFiltersPresent'] = 1;
        }
        if ($request->request->has('projectDirectionIds')) {
            $parameters['projectDirectionIds'] = $this->listParameter($submitted['projectDirectionIds'] ?? []);
        }
        if ($request->request->has('responsibilityCenterIds')) {
            $parameters['responsibilityCenterIds'] = $this->listParameter($submitted['responsibilityCenterIds'] ?? []);
        }

        return $parameters;
    }

    /** @return list<mixed> */
    private function listParameter(mixed $value): array
    {
        return \is_array($value) ? array_values($value) : [$value];
    }
}
