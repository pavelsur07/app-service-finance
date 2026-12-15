<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashAutoRuleApplyRequest;
use App\Cash\Api\Response\CashAutoRulePreviewResponse;
use App\Cash\Application\AutoRule\ApplyAutoRuleToTransactionAction;
use App\Cash\Application\DTO\CashTransactionAutoRuleApplicationPlan;
use App\Cash\Application\DTO\CashTransactionAutoRuleMatchResult;
use App\Cash\Application\Service\AutoRule\CashAutoRuleConfirmation;
use App\Cash\Application\Service\AutoRule\CashAutoRuleSuggestions;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleService;
use App\Cash\Exception\CashTransactionNotFoundException;
use App\Cash\Infrastructure\Query\CashCategorizationQuery;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Facade\CompanyFacade;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Окно «Автоправило» одной операции: предпросмотр и применение правила-победителя.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
final class CashAutoRuleApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
        private readonly CashTransactionAutoRuleService $autoRules,
        private readonly ApplyAutoRuleToTransactionAction $apply,
        private readonly CashAutoRuleConfirmation $confirmation,
        private readonly AuditContextProvider $auditContextProvider,
        private readonly CashCategoryReviewQuery $categoryReviews,
        private readonly CompanyFacade $companies,
        private readonly CashAutoRuleSuggestions $suggestions,
        private readonly CashCategorizationQuery $categorization,
    ) {
    }

    #[OA\Get(summary: 'Предпросмотр автоправила для операции', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Что сделает правило', content: new OA\JsonContent(ref: new Model(type: CashAutoRulePreviewResponse::class)))]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    #[IsGranted(ModuleAccess::FINANCE_READ)]
    #[Route('/api/cash/transactions/{id}/auto-rule', name: 'api_cash_transaction_auto_rule_preview', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function preview(string $id): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $tx = $this->transactions->findOneByIdAndCompanyId($id, $companyId) ?? throw new CashTransactionNotFoundException();

        $preview = $this->autoRules->previewTransaction($tx);
        $actorId = $this->auditContextProvider->getActorUserId();
        $confirmation = null;
        if (null !== $actorId && $this->isGranted(ModuleAccess::FINANCE_WRITE)
            && ($preview['plan'] ?? null) instanceof CashTransactionAutoRuleApplicationPlan
            && ($preview['match'] ?? null) instanceof CashTransactionAutoRuleMatchResult && $preview['plan']->hasChanges()) {
            $confirmation = $this->confirmation->issueApplication($tx, $actorId, $preview['match'], $preview['plan']);
        }

        $categoryId = $tx->getCashflowCategory()?->getId();
        $assignment = null === $categoryId || $tx->getSplits()->count() > 1
            ? null
            : $this->categoryReviews->latestAssignment($companyId, $id, $categoryId);

        if (null !== $assignment) {
            $assignmentActor = $assignment['actor_id'] ?? null;
            $members = \is_string($assignmentActor) ? array_column($this->companies->listMembers($companyId), 'label', 'id') : [];
            $assignment['actor_label'] = \is_string($assignmentActor) ? ($members[$assignmentActor] ?? null) : null;
        }

        $suggestions = null === $actorId ? [] : $this->suggestions->forTransaction($tx, $actorId);

        return $this->json(CashAutoRulePreviewResponse::fromPreview(
            $preview,
            $confirmation,
            $assignment,
            $suggestions,
            $this->isGranted(ModuleAccess::FINANCE_WRITE),
            $this->categorization->shownSuggestions($companyId, [$id])[$id] ?? null,
        )->toArray());
    }

    #[OA\Post(summary: 'Применить автоправило к операции', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashAutoRuleApplyRequest::class)))]
    #[OA\Response(response: 200, description: 'message поясняет отказ или пропуск статьи при частичном применении', content: new OA\JsonContent(required: ['ok'], properties: [
        new OA\Property(property: 'ok', type: 'boolean'),
        new OA\Property(property: 'changed', type: 'boolean'),
        new OA\Property(property: 'stale', type: 'boolean'),
        new OA\Property(property: 'message', type: 'string'),
        new OA\Property(property: 'rule_name', type: 'string'),
    ]))]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    #[IsGranted(ModuleAccess::FINANCE_WRITE)]
    #[Route('/api/cash/transactions/{id}/auto-rule', name: 'api_cash_transaction_auto_rule_apply', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function apply(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] CashAutoRuleApplyRequest $request): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $result = ($this->apply)($companyId, $id, $request->ruleId, $request->confirmation) ?? throw new CashTransactionNotFoundException();

        return $this->json(array_filter([
            'ok' => (bool) ($result['ok'] ?? false),
            'changed' => (bool) ($result['changed'] ?? false),
            'stale' => $result['stale'] ?? null,
            'message' => $result['message'] ?? null,
            'rule_name' => $result['ruleName'] ?? null,
        ], static fn (mixed $value): bool => null !== $value));
    }
}
