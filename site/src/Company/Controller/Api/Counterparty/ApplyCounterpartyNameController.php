<?php

declare(strict_types=1);

namespace App\Company\Controller\Api\Counterparty;

use App\Company\Application\ApplyCounterpartyDisplayNameAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/counterparties/{id}/display-name', name: 'api_counterparties_name_apply', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class ApplyCounterpartyNameController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ApplyCounterpartyDisplayNameAction $apply,
    ) {
    }

    #[OA\Post(summary: 'Применить предложенное название', tags: ['Company'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Применённое название', content: new OA\JsonContent(required: ['name'], properties: [
        new OA\Property(property: 'name', type: 'string'),
    ]))]
    #[OA\Response(response: 404, description: 'Контрагент не найден')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — предложение устарело, название задано вручную или контрагент в архиве')]
    public function __invoke(string $id): JsonResponse
    {
        return $this->json(['name' => ($this->apply)((string) $this->activeCompany->getActiveCompany()->getId(), $id)]);
    }
}
