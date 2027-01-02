<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Accounts;

use App\Cash\Api\Request\SaveMoneyAccountRequest;
use App\Cash\Api\Response\MoneyAccountSavedResponse;
use App\Cash\Application\Accounts\SaveMoneyAccountAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/accounts/{id}', name: 'api_cash_accounts_update', methods: ['PUT'])]
final class UpdateMoneyAccountController extends AbstractController
{
    public function __construct(private readonly ActiveCompanyService $companyService,
        private readonly SaveMoneyAccountAction $save,
    ) {
    }

    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: SaveMoneyAccountRequest::class)))]
    #[OA\Response(response: 200, description: 'Счета и кассы', content: new OA\JsonContent(ref: new Model(type: MoneyAccountSavedResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет прав или неверный CSRF')]
    #[OA\Response(response: 404, description: 'Счёт не найден')]
    #[OA\Response(response: 422, description: 'Ошибка ввода или отказ в закрытии (account_not_empty, account_bank_connected)')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] SaveMoneyAccountRequest $input): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $account = $this->save->existing($company, $id);
        ($this->save)($account, $input);

        return $this->json(new MoneyAccountSavedResponse((string) $account->getId(), !$account->isActive()));
    }
}
