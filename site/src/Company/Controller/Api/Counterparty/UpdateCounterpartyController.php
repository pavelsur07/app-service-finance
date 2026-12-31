<?php

declare(strict_types=1);

namespace App\Company\Controller\Api\Counterparty;

use App\Company\Api\Request\CounterpartyFormRequest;
use App\Company\Application\SaveCounterpartyAction;
use App\Company\Exception\CounterpartyNotFoundException;
use App\Company\Repository\CounterpartyRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/counterparties/{id}', name: 'api_counterparties_update', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
final class UpdateCounterpartyController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly CounterpartyRepository $counterparties,
        private readonly SaveCounterpartyAction $save,
    ) {
    }

    #[OA\Put(summary: 'Изменить контрагента', tags: ['Company'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CounterpartyFormRequest::class)))]
    #[OA\Response(response: 200, description: 'Сохранён', content: new OA\JsonContent(required: ['id'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    ]))]
    #[OA\Response(response: 404, description: 'Контрагент не найден')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields, в том числе занятый ИНН')]
    public function __invoke(string $id, #[MapRequestPayload(serializationContext: CounterpartyFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] CounterpartyFormRequest $request): JsonResponse
    {
        if (null !== $request->id) {
            throw new \DomainException('Ключ повтора нужен только новому контрагенту.');
        }
        $company = $this->activeCompany->getActiveCompany();
        $item = $this->counterparties->findOneByIdAndCompany($id, (string) $company->getId()) ?? throw new CounterpartyNotFoundException();
        ($this->save)($company, $request->toFormData(), $item);

        return $this->json(['id' => $id]);
    }
}
