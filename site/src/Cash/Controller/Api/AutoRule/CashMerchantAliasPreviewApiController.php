<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashMerchantAliasChangeRequest;
use App\Cash\Api\Response\AutoRule\CashAutoRulePreviewView;
use App\Cash\Application\Service\AutoRule\CashAutoRulePreviewBuilder;
use App\Cash\Application\Service\AutoRule\CashMerchantAliases;
use App\Cash\Domain\Policy\CashAutoRuleText;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Facade\CounterpartyFacade;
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
 * Влияние привязки (или снятия) названия продавца на автоправила: до 50 совпадений среди последних 2 000 операций
 * за шесть месяцев. Ничего не меняет.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/auto-rules/merchant-aliases/preview', name: 'api_cash_auto_rule_merchant_alias_preview', methods: ['POST'])]
final class CashMerchantAliasPreviewApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashMerchantAliases $aliases,
        private readonly CounterpartyFacade $counterparties,
        private readonly CashTransactionRepository $transactions,
        private readonly CashAutoRulePreviewBuilder $previewBuilder,
    ) {
    }

    #[OA\Post(summary: 'Проверить влияние привязки продавца', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashMerchantAliasChangeRequest::class)))]
    #[OA\Response(response: 200, description: 'Влияние', content: new OA\JsonContent(required: ['candidate_count', 'ambiguous', 'preview'], properties: [
        new OA\Property(property: 'candidate_count', description: 'Действующих привязок названия после изменения', type: 'integer'),
        new OA\Property(property: 'ambiguous', description: 'Больше одной привязки — «У названия несколько действующих привязок…»', type: 'boolean'),
        new OA\Property(property: 'preview', ref: new Model(type: CashAutoRulePreviewView::class)),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'validation_failed {fields}; «Укажите название продавца и действующего контрагента.» (domain_rule_violated)')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashMerchantAliasChangeRequest $request): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();
        $candidates = $this->aliases->candidates($companyId, $request->merchant);
        if ($request->unlink) {
            unset($candidates[$request->counterpartyId]);
        } else {
            $selected = $this->counterparties->getLabelsByIds($companyId, [$request->counterpartyId], activeOnly: true);
            if ('' === CashAutoRuleText::normalize($request->merchant) || [] === $selected) {
                throw new \DomainException('Укажите название продавца и действующего контрагента.');
            }
            $candidates += $selected;
        }
        $today = new \DateTimeImmutable('today');
        $sample = $this->transactions->iterateForAutoRulePreview($company, $today->modify('-6 months'), $today);
        $preview = $this->previewBuilder->forMerchantAlias($company, $sample, $request->merchant, $candidates);

        return $this->json([
            'candidate_count' => \count($candidates),
            'ambiguous' => \count($candidates) > 1,
            'preview' => CashAutoRulePreviewView::fromImpact($preview['summary']['scanned'], $preview['impact'])->toArray(),
        ]);
    }
}
