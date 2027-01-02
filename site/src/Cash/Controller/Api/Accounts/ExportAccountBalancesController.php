<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Accounts;

use App\Cash\Api\Request\AccountBalancesPeriodRequest;
use App\Cash\Api\Response\AccountBalancesResponse;
use App\Cash\Application\Report\AccountBalancesReportBuilder;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/account-balances/export', name: 'api_cash_account_balances_export', methods: ['GET'])]
final class ExportAccountBalancesController extends AbstractController
{
    public function __construct(
        private readonly \App\Cash\Infrastructure\Export\AccountBalancesXlsxWriter $writer, private readonly ActiveCompanyService $companyService,
        private readonly AccountBalancesReportBuilder $report, private readonly \Psr\Clock\ClockInterface $clock,
    ) {
    }

    #[OA\Response(response: 200, description: 'Отчёт Excel', content: new OA\MediaType(mediaType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', schema: new OA\Schema(type: 'string', format: 'binary')))]
    #[OA\Response(response: 403, description: 'Нет доступа')]
    #[OA\Response(response: 422, description: 'Неверный период')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] AccountBalancesPeriodRequest $period): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $company = $this->companyService->getActiveCompany();
        $from = $period->fromDate();
        $to = $period->toDate();
        $data = new AccountBalancesResponse($from, $to, $company->getFinanceLockBefore() ?? $to->setDate((int) $to->format('Y'), 1, 1), $this->report->build($company, $from, $to), $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow')));
        $file = tempnam(sys_get_temp_dir(), 'cash_balances_');
        if (false === $file) {
            throw new \RuntimeException('Не удалось создать файл отчёта.');
        }
        try {
            $this->writer->write($data, $file);
        } catch (\Throwable $error) {
            unlink($file);
            throw $error;
        }
        $response = new \Symfony\Component\HttpFoundation\BinaryFileResponse($file, public: false);
        $response->deleteFileAfterSend(true);
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response->setContentDisposition('attachment', 'balances-'.$period->from.'-'.$period->to.'.xlsx');
    }
}
