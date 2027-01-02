<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Response\CashTransactionFormResponse;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Http\CashTransactionForm;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Варианты выбора формы операции: счета, статьи, проекты, ЦФО и дата по умолчанию.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/transactions/form', name: 'api_cash_transaction_form', methods: ['GET'])]
final class CashTransactionFormApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionForm $form,
        private readonly \App\Company\Facade\CompanyFacade $companies,
    ) {
    }

    #[OA\Get(summary: 'Варианты выбора формы операции ДДС', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Варианты', content: new OA\JsonContent(ref: new Model(type: CashTransactionFormResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $form = $this->form->create($company, new CashTransactionDTO());

        return $this->json(CashTransactionFormResponse::fromForm($form, new \DateTimeImmutable('today'), $this->companies->allocationProjectFlags((string) $company->getId()))->toArray());
    }
}
