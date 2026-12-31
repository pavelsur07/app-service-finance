<?php

declare(strict_types=1);

namespace App\Company\Controller\Api\Counterparty;

use App\Company\Api\Request\CounterpartyFormRequest;
use App\Company\Application\CreateCounterpartyAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/counterparties', name: 'api_counterparties_create', methods: ['POST'])]
final class CreateCounterpartyController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly CreateCounterpartyAction $create,
    ) {
    }

    #[OA\Post(summary: 'Создать контрагента', tags: ['Company'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CounterpartyFormRequest::class)))]
    #[OA\Response(response: 201, description: 'Создан (или уже был создан этим ключом)', content: new OA\JsonContent(required: ['id'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    ]))]
    #[OA\Response(response: 409, description: 'counterparty_already_saved — контрагент с этим ключом записан с другими данными')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields, в том числе занятый ИНН; domain_rule_violated — нет ключа повтора или он занят')]
    public function __invoke(#[MapRequestPayload(serializationContext: CounterpartyFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] CounterpartyFormRequest $request): JsonResponse
    {
        if (null === $request->id) {
            throw new \DomainException('Нужен ключ повтора.');
        }
        $id = strtolower($request->id);
        ($this->create)($this->activeCompany->getActiveCompany(), $id, $request->toFormData());

        return $this->json(['id' => $id], JsonResponse::HTTP_CREATED);
    }
}
