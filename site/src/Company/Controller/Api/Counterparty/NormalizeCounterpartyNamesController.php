<?php

declare(strict_types=1);

namespace App\Company\Controller\Api\Counterparty;

use App\Company\Application\RefreshCounterpartyDisplayNamesAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/counterparties/display-names/normalize', name: 'api_counterparties_normalize_apply', methods: ['POST'])]
final class NormalizeCounterpartyNamesController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly RefreshCounterpartyDisplayNamesAction $refresh,
    ) {
    }

    #[OA\Post(summary: 'Нормализация названий: применить', tags: ['Company'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Записаны только названия по правилам; ручные не меняются', content: new OA\JsonContent(required: ['changed', 'skippedConcurrent'], properties: [
        new OA\Property(property: 'changed', type: 'integer'),
        new OA\Property(property: 'skippedConcurrent', description: 'Изменили во время обработки — пропущены', type: 'integer'),
    ]))]
    public function __invoke(): JsonResponse
    {
        $result = ($this->refresh)(false, 0, (string) $this->activeCompany->getActiveCompany()->getId());

        return $this->json(['changed' => $result->changed, 'skippedConcurrent' => $result->skippedConcurrent]);
    }
}
