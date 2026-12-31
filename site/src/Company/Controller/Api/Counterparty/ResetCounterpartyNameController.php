<?php

declare(strict_types=1);

namespace App\Company\Controller\Api\Counterparty;

use App\Company\Application\ResetCounterpartyDisplayNameAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/counterparties/{id}/display-name', name: 'api_counterparties_name_reset', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
final class ResetCounterpartyNameController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ResetCounterpartyDisplayNameAction $reset,
    ) {
    }

    #[OA\Delete(summary: 'Вернуть исходное название', tags: ['Company'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 204, description: 'Готово; повтор ничего не меняет')]
    #[OA\Response(response: 404, description: 'Контрагент не найден')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — название задано правилами или контрагент в архиве')]
    public function __invoke(string $id): JsonResponse
    {
        ($this->reset)((string) $this->activeCompany->getActiveCompany()->getId(), $id);

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
