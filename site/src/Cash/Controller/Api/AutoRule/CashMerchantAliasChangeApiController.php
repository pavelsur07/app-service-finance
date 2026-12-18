<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashMerchantAliasChangeRequest;
use App\Cash\Application\AutoRule\ChangeCashMerchantAliasAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Привязать название продавца к контрагенту или снять привязку. Без обязательной проверки влияния;
 * изменение привязок делает недействительными выданные подписи формы правила.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
final class CashMerchantAliasChangeApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly ChangeCashMerchantAliasAction $changeAlias,
    ) {
    }

    #[OA\Post(summary: 'Привязать или снять привязку названия продавца', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashMerchantAliasChangeRequest::class)))]
    #[OA\Response(response: 200, description: '«Название привязано.» / «Привязка снята.»', content: new OA\JsonContent(required: ['message'], properties: [
        new OA\Property(property: 'message', type: 'string'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'validation_failed {fields} или текст Action (domain_rule_violated)')]
    #[Route('/api/cash/auto-rules/merchant-aliases/link', name: 'api_cash_auto_rule_merchant_alias_link', defaults: ['link' => true], methods: ['POST'])]
    #[Route('/api/cash/auto-rules/merchant-aliases/unlink', name: 'api_cash_auto_rule_merchant_alias_unlink', defaults: ['link' => false], methods: ['POST'])]
    public function __invoke(bool $link, #[MapRequestPayload(validationFailedStatusCode: 422)] CashMerchantAliasChangeRequest $request): JsonResponse
    {
        ($this->changeAlias)((string) $this->companyService->getActiveCompany()->getId(), $request->merchant, $request->counterpartyId, $link);

        return $this->json(['message' => $link ? 'Название привязано.' : 'Привязка снята.']);
    }
}
