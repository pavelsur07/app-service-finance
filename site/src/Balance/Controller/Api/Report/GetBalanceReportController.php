<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Report;

use App\Balance\Api\Response\BalanceReportSync;
use App\Balance\Api\Response\BalanceReportView;
use App\Balance\Application\CashPostingSettings;
use App\Balance\Application\SyncOverview;
use App\Balance\Infrastructure\Query\ReportPageQuery;
use App\Balance\Security\BalanceAccess;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/report', name: 'api_balance_report', methods: ['GET'])]
final class GetBalanceReportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly ReportPageQuery $query,
        private readonly SyncOverview $overview,
    ) {
    }

    #[OA\Get(summary: 'Баланс на дату со сравнением', tags: ['Balance'])]
    #[OA\Parameter(name: 'date', in: 'query', description: 'По умолчанию сегодня по Москве', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'compare', in: 'query', description: 'Дата раньше `date` или `none`; без параметра — конец предыдущего месяца, если учёт уже вёлся', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Отчёт', content: new OA\JsonContent(ref: new Model(type: BalanceReportView::class)))]
    #[OA\Response(response: 422, description: 'balance_validation_failed — неверная дата')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $permissions = $this->access->permissions($companyId);
        $date = $request->query->getString('date', CashPostingSettings::today());

        return $this->json($this->query->view(
            $companyId,
            $date,
            $request->query->getString('compare'),
            $permissions,
            fn (): BalanceReportSync => BalanceReportSync::of($this->overview->forDate($companyId, $date, $this->isGranted(ModuleAccess::MARKETPLACE_READ)), $date),
        ));
    }
}
