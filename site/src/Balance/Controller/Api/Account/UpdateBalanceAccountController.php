<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Account;

use App\Balance\Api\Request\BalanceAccountFormRequest;
use App\Balance\Application\SaveBalanceAccountAction;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/accounts/{id}', name: 'api_balance_accounts_update', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
final class UpdateBalanceAccountController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly SaveBalanceAccountAction $save,
    ) {
    }

    #[OA\Put(summary: 'Изменить счёт учёта', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: BalanceAccountFormRequest::class)))]
    #[OA\Response(response: 200, description: 'Сохранён', content: new OA\JsonContent(required: ['id'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid')]))]
    #[OA\Response(response: 404, description: 'Счёт или статья не найдены')]
    #[OA\Response(response: 409, description: 'Код занят одновременным запросом')]
    #[OA\Response(response: 422, description: 'balance_validation_failed — ошибки полей в fields, занятый код, закреплённые статья и правило минуса')]
    public function __invoke(string $id, #[MapRequestPayload(serializationContext: BalanceAccountFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] BalanceAccountFormRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        return $this->json(['id' => ($this->save)($companyId, $actor, $request->articleId, $request->name, $request->code, $request->allowNegative, $id)]);
    }
}
