<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Response\AutoRule\CashAutoRuleRunResponse;
use App\Cash\Infrastructure\Query\CashAutoRuleRunStore;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Последние 20 подтверждённых запусков компании. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/auto-rule-runs', name: 'api_cash_auto_rule_run_list', methods: ['GET'])]
final class CashAutoRuleRunListApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashAutoRuleRunStore $runs,
    ) {
    }

    #[OA\Get(summary: 'Последние запуски автоправил', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Запуски, новые — первыми', content: new OA\JsonContent(required: ['items'], properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['id', 'confirmed_at'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'confirmed_at', type: 'string', format: 'date-time'),
        ], type: 'object')),
    ]))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(): JsonResponse
    {
        return $this->json(['items' => array_map(
            static fn (array $run): array => ['id' => $run['id'], 'confirmed_at' => CashAutoRuleRunResponse::moment($run['confirmed_at'])],
            $this->runs->recent((string) $this->companyService->getActiveCompany()->getId()),
        )]);
    }
}
