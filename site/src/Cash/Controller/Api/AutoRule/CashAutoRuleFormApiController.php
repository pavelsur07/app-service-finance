<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleFormQuery;
use App\Cash\Api\Response\AutoRule\CashAutoRuleFormResponse;
use App\Cash\Application\AutoRule\SaveCashTransactionAutoRuleAction;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Exception\CashAutoRuleNotFoundException;
use App\Cash\Http\CashAutoRulePage;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Company\Facade\CounterpartyFacade;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Форма правила для острова: значения черновика (как у страниц new/edit), варианты выбора и подписи той же
 * `CashTransactionAutoRuleType`. Права как у страниц: ROLE_USER, `candidate|fromTransaction|fromBatch|exclusion` — FINANCE_READ.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[Route('/api/cash/auto-rules/form', name: 'api_cash_auto_rule_form', methods: ['GET'])]
final class CashAutoRuleFormApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionAutoRuleRepository $rules,
        private readonly SaveCashTransactionAutoRuleAction $save,
        private readonly CashAutoRulePage $page,
        private readonly AuditContextProvider $audit,
        private readonly CounterpartyFacade $counterparties,
        private readonly \App\Company\Facade\CompanyFacade $companies,
    ) {
    }

    #[OA\Get(summary: 'Форма автоправила: значения и варианты выбора', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Форма', content: new OA\JsonContent(ref: new Model(type: CashAutoRuleFormResponse::class)))]
    #[OA\Response(response: 403, description: 'candidate, fromTransaction, fromBatch или exclusion без доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Нет правила; «Кандидат уже недоступен. Обновите список предложений.»; «Операция не найдена.»; «Назначение не найдено или отменено.»; «Правило по этому назначению уже создано.»; «Предложение для этой редакции уже недоступно.»')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] CashAutoRuleFormQuery $query = new CashAutoRuleFormQuery(),
    ): JsonResponse {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();
        $actorId = $this->audit->getActorUserId();
        $categories = $this->page->categoryTree($company);
        $ruleId = (string) $query->id;
        $original = null;
        $source = null;
        $batch = null;
        if ('' !== $ruleId) {
            $original = (Uuid::isValid($ruleId) ? $this->rules->findOneByIdAndCompanyId($ruleId, $companyId) : null)
                ?? throw new CashAutoRuleNotFoundException();
            $draft = $this->page->draftForEdit($original, $actorId);
            if ('' !== (string) $query->exclusion) {
                $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_READ);
                $this->page->addExclusion($draft, (string) $query->exclusion);
            }
        } else {
            $draft = $this->save->createDraft($company, $actorId);
            if ('' !== (string) $query->candidate) {
                $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_READ);
                $this->page->fillFromCandidate($draft, (string) $query->candidate, $categories);
            }
            $sourceId = trim((string) $query->fromTransaction);
            if ('' !== $sourceId) {
                $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_READ);
                $source = $this->page->sourceTransaction($companyId, $sourceId);
                $this->page->prefill($draft, $source, $categories);
            }
            $batchId = trim((string) $query->fromBatch);
            if ('' !== $batchId) {
                $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_READ);
                $batch = $this->page->fillFromBatch($draft, (string) $actorId, $batchId, $categories);
            }
        }
        $form = $this->page->createForm($draft, $categories, $draft->getResponsibilityCenterId(), ['csrf_protection' => false]);
        $counterpartyIds = array_map(static fn (CashTransactionAutoRuleCondition $condition): ?string => $condition->getCounterparty()?->getId(), $draft->getConditions()->toArray());
        $counterpartyIds[] = $draft->getCounterparty()?->getId();

        return $this->json(CashAutoRuleFormResponse::build(
            null === $original ? null : $ruleId,
            $draft,
            $form->createView(),
            $categories,
            array_values($form->get('projectDirection')->getConfig()->getOption('choices')),
            $this->companies->allocationProjectFlags($companyId),
            $this->counterparties->getLabelsByIds($companyId, array_values(array_unique(array_filter($counterpartyIds)))),
            $source,
            $batch,
            $this->isGranted(ModuleAccess::FINANCE_WRITE),
        )->toArray());
    }
}
