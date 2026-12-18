<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleCheckRequest;
use App\Cash\Api\Response\AutoRule\CashAutoRuleCheckResponse;
use App\Cash\Exception\CashAutoRuleNotFoundException;
use App\Cash\Http\CashAutoRulePage;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Проверка сохранённого правила на операциях периода (до 366 дней, до 200 строк). Отключённое правило
 * считается так, будто его включили. Ничего не меняет. Права как у страницы — ROLE_USER.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[Route('/api/cash/auto-rules/{id}/check', name: 'api_cash_auto_rule_check', requirements: ['id' => '[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}'], methods: ['GET'])]
final class CashAutoRuleCheckApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionAutoRuleRepository $rules,
        private readonly CashAutoRulePage $page,
    ) {
    }

    #[OA\Get(summary: 'Проверка автоправила на операциях периода', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Результат проверки', content: new OA\JsonContent(ref: new Model(type: CashAutoRuleCheckResponse::class)))]
    #[OA\Response(response: 404, description: 'Нет такого правила у компании')]
    #[OA\Response(response: 422, description: 'Неверный период или лимит: {error: {code: invalid_filter, message}}')]
    public function __invoke(
        string $id,
        #[MapQueryString(validationFailedStatusCode: 422)] CashAutoRuleCheckRequest $request = new CashAutoRuleCheckRequest(),
    ): JsonResponse {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $rule = $this->rules->findOneByIdAndCompanyId($id, $companyId) ?? throw new CashAutoRuleNotFoundException();
        $filter = $request->filter();

        return $this->json(CashAutoRuleCheckResponse::fromPreview($rule, $filter, $this->page->check($rule, $filter))->toArray());
    }
}
