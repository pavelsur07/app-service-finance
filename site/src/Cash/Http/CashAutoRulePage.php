<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\AutoRule\SaveCashTransactionAutoRuleAction;
use App\Cash\Application\DTO\CashTransactionAutoRulePreviewFilter;
use App\Cash\Application\DTO\CashTransactionAutoRulePreviewResult;
use App\Cash\Application\Service\AutoRule\CashAssignmentRuleDraft;
use App\Cash\Application\Service\AutoRule\CashAutoRuleConfirmation;
use App\Cash\Application\Service\AutoRule\CashAutoRulePreviewBuilder;
use App\Cash\Application\Service\AutoRule\CashRuleCandidateDraft;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRulePrefiller;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleTargetValidator;
use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Exception\CashAutoRuleNotFoundException;
use App\Cash\Form\Transaction\CashTransactionAutoRuleType;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Application\DTO\FinancialResponsibilityCenterDTO;
use App\Company\Entity\Company;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Общая логика формы и проверки автоправила для JSON API: подготовка черновика
 * (new/edit, кандидат, операция-источник, исключение), форма с вариантами компании, проверка
 * пары проект/ЦФО, предпросмотр с подписью и сохранение.
 */
final readonly class CashAutoRulePage
{
    public function __construct(
        private CashAutoRulePreviewBuilder $previewBuilder,
        private CashTransactionRepository $transactions,
        private CashAutoRuleConfirmation $confirmation,
        private SaveCashTransactionAutoRuleAction $save,
        private CashflowCategoryRepository $categories,
        private CashTransactionAutoRuleRepository $rules,
        private MoneyAccountRepository $moneyAccounts,
        private CompanyFacade $companies,
        private FinancialResponsibilityCenterFacade $responsibilityCenters,
        private CashTransactionAutoRuleTargetValidator $targetValidator,
        private CashRuleCandidateDraft $candidateDraft,
        private CashTransactionAutoRulePrefiller $prefiller,
        private CashAssignmentRuleDraft $assignmentDraft,
        private FormFactoryInterface $forms,
    ) {
    }

    /**
     * Статьи дерева компании для формы и подготовки черновика.
     *
     * @return list<CashflowCategory>
     */
    public function categoryTree(Company $company): array
    {
        return array_values($this->categories->findTreeByCompany($company));
    }

    /** Черновик правки: копия правила; отключённое по умолчанию предлагается включить. */
    public function draftForEdit(CashTransactionAutoRule $original, ?string $actorId): CashTransactionAutoRule
    {
        $rule = $original->editableDraft();
        if (CashTransactionAutoRuleMode::DISABLED === $rule->getMode()) {
            $rule->setMode(CashTransactionAutoRuleMode::AUTOMATIC, $actorId);
        }

        return $rule;
    }

    /** @param list<CashflowCategory> $categories */
    public function fillFromCandidate(CashTransactionAutoRule $rule, string $key, array $categories): void
    {
        if (!$this->candidateDraft->fill($rule, $key, $categories)) {
            throw new CashAutoRuleNotFoundException('Кандидат уже недоступен. Обновите список предложений.');
        }
    }

    public function sourceTransaction(string $companyId, string $id): CashTransaction
    {
        return (Uuid::isValid($id) ? $this->transactions->findOneByIdAndCompanyId($id, $companyId) : null)
            ?? throw new CashAutoRuleNotFoundException('Операция не найдена.');
    }

    /** @param list<CashflowCategory> $categories */
    public function prefill(CashTransactionAutoRule $rule, CashTransaction $source, array $categories): void
    {
        $this->prefiller->prefill($rule, $source, $categories);
    }

    /**
     * @param list<CashflowCategory> $categories
     *
     * @return array{id: string, category_name: string, count: int, examples: list<array{id: string, occurred_at: string, description: string|null, category_name: string|null, matches: bool}>}
     */
    public function fillFromBatch(CashTransactionAutoRule $rule, string $actorId, string $batchId, array $categories): array
    {
        $companyId = (string) $rule->getCompany()->getId();
        if (Uuid::isValid($batchId) && null !== $this->rules->findOneByIdAndCompanyId($batchId, $companyId)) {
            throw new CashAutoRuleNotFoundException('Правило по этому назначению уже создано.');
        }

        return (Uuid::isValid($batchId) ? $this->assignmentDraft->fill($rule, $actorId, $batchId, $categories) : null)
            ?? throw new CashAutoRuleNotFoundException('Назначение не найдено или отменено.');
    }

    /** ID нового правила: пакет, если это своё действующее назначение без правила; иначе — новый UUID, чужой ID не принимаем. */
    public function draftId(string $companyId, ?string $actorId, ?string $draftId): ?string
    {
        $applied = null === $draftId || null === $actorId ? null : $this->assignmentDraft->isApplied($companyId, $actorId, $draftId);
        if (null === $applied) {
            return null;
        }
        if (null !== $this->rules->findOneByIdAndCompanyId((string) $draftId, $companyId)) {
            throw new CashAutoRuleNotFoundException('Правило по этому назначению уже создано.');
        }

        return $applied ? $draftId : throw new CashAutoRuleNotFoundException('Назначение не найдено или отменено.');
    }

    public function addExclusion(CashTransactionAutoRule $rule, string $searchId): void
    {
        if (!$this->candidateDraft->addExclusion($rule, $searchId)) {
            throw new CashAutoRuleNotFoundException('Предложение для этой редакции уже недоступно.');
        }
    }

    /**
     * Форма правила с вариантами компании; `$currentCenterId` — сохранённый ЦФО (архивный остаётся в списке).
     *
     * @param list<CashflowCategory> $categories
     * @param array<string, mixed> $options
     *
     * @return FormInterface<CashTransactionAutoRule>
     */
    public function createForm(CashTransactionAutoRule $draft, array $categories, ?string $currentCenterId, array $options = []): FormInterface
    {
        $company = $draft->getCompany();
        $companyId = (string) $company->getId();

        return $this->forms->create(CashTransactionAutoRuleType::class, $draft, $options + [
            'categories' => $categories,
            'company_id' => $companyId,
            'moneyAccounts' => $this->moneyAccounts->findBy(['company' => $company], ['name' => 'ASC']),
            'projectDirections' => $this->companies->listProjectDirectionEntities($companyId, treeOrder: false),
            'responsibilityCenterChoices' => $this->getResponsibilityCenterChoices($this->responsibilityCenters, $companyId, $currentCenterId),
        ]);
    }

    /**
     * Форма правила из JSON API: черновик готовится как у `GET /api/cash/auto-rules/form`, данные (`$formData` — уже в
     * формате формы) проверяет та же CashTransactionAutoRuleType без CSRF формы — запрос защищает
     * CashApiCsrfListener. `$confirmation` null — проверка, иначе сохранение. `$exclusion` при проверке заново
     * сверяет предложение исключения с текущей редакцией правила (404, если правило успели изменить).
     *
     * @param array<string, mixed> $formData
     *
     * @return array{form: FormInterface<CashTransactionAutoRule>, draft: CashTransactionAutoRule, result: array{saved: bool, preview: ?CashTransactionAutoRulePreviewResult, confirmation: ?string, confirmationError: ?string, oppositeDirection?: bool}}
     */
    public function submit(Company $company, ?string $ruleId, ?string $draftId, array $formData, ?string $actorId, ?string $confirmation, ?string $exclusion = null): array
    {
        $original = null;
        if (null !== $ruleId) {
            $original = (Uuid::isValid($ruleId) ? $this->rules->findOneByIdAndCompanyId($ruleId, (string) $company->getId()) : null)
                ?? throw new CashAutoRuleNotFoundException();
            $draft = $this->draftForEdit($original, $actorId);
            if (null === $confirmation && null !== $exclusion && '' !== $exclusion) {
                $this->addExclusion($draft, $exclusion);
            }
        } else {
            $draft = $this->save->createDraft($company, $actorId, null !== $draftId && Uuid::isValid($draftId) ? $draftId : null);
        }
        $currentProjectId = $draft->getProjectDirection()?->getId();
        $currentCenterId = $draft->getResponsibilityCenterId();
        $form = $this->createForm($draft, $this->categoryTree($company), $currentCenterId, ['csrf_protection' => false]);
        $form->submit($formData);
        $this->validatePairTarget($form, $currentProjectId, $currentCenterId, $draft);

        return ['form' => $form, 'draft' => $draft, 'result' => $this->processForm($form, $draft, $original, $actorId, $confirmation)];
    }

    /**
     * 422 `{error: {code: validation_failed, message, fields}}`: `fields` — первая ошибка поля по пути через
     * точку (`name`, `cashflowCategory`, `conditions.0.value`); ошибка формы целиком — `message`.
     *
     * @template T
     *
     * @param FormInterface<T> $form
     */
    public static function formErrorResponse(FormInterface $form): JsonResponse
    {
        $fields = [];
        foreach ($form->getErrors(true) as $error) {
            $path = [];
            for ($node = $error->getOrigin(); null !== $node?->getParent(); $node = $node->getParent()) {
                array_unshift($path, $node->getName());
            }
            $fields[implode('.', $path)] ??= $error->getMessage();
        }
        $message = $fields[''] ?? 'Проверьте поля формы.';
        unset($fields['']);

        return new JsonResponse(['error' => ['code' => 'validation_failed', 'message' => $message, 'fields' => (object) $fields]], 422);
    }

    /** Проверка сохранённого правила на операциях периода: отключённое считается так, будто его включили. */
    public function check(CashTransactionAutoRule $rule, CashTransactionAutoRulePreviewFilter $filter): CashTransactionAutoRulePreviewResult
    {
        $company = $rule->getCompany();
        // Загружаем родителей и детей для проверки всех победителей одним запросом.
        $this->categories->findTreeByCompany($company);
        $candidate = CashTransactionAutoRuleMode::DISABLED === $rule->getMode()
            ? $rule->editableDraft()->setMode(CashTransactionAutoRuleMode::AUTOMATIC)
            : $rule;

        return $this->previewBuilder->forRule($candidate, $this->transactions->iterateForAutoRulePreview($company, $filter->dateFrom, $filter->dateTo), $filter->limit);
    }

    /**
     * @param FormInterface<CashTransactionAutoRule> $form
     *
     * `$confirmation` null — проверка (предпросмотр и подпись), иначе сохранение по подписи; отказ сохранения —
     * ошибка формы и `confirmationError`
     *
     * @return array{saved: bool, preview: ?CashTransactionAutoRulePreviewResult, confirmation: ?string, confirmationError: ?string, oppositeDirection?: bool}
     */
    private function processForm(
        FormInterface $form,
        CashTransactionAutoRule $draft,
        ?CashTransactionAutoRule $original,
        ?string $actorId,
        ?string $confirmation,
    ): array {
        $result = ['saved' => false, 'preview' => null, 'confirmation' => null, 'confirmationError' => null];
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $result;
        }
        $issue = CashTransactionAutoRuleTargetValidator::categoryIssue($draft);
        if (null !== $issue) {
            $form->get('cashflowCategory')->addError(new FormError($issue));

            return $result;
        }
        if (null === $actorId) {
            throw new AccessDeniedException();
        }
        if (null !== $confirmation) {
            try {
                ($this->save)($draft, $original, $actorId, $confirmation);
                $result['saved'] = true;
            } catch (\DomainException $exception) {
                $form->addError(new FormError($exception->getMessage()));
                $result['confirmationError'] = $exception->getMessage();
            }

            return $result;
        }

        $today = new \DateTimeImmutable('today');
        $transactions = $this->transactions->iterateForAutoRulePreview($draft->getCompany(), $today->modify('-6 months'), $today);
        $preview = $this->previewBuilder->forRule($draft, $transactions, 200);

        $category = $draft->getCashflowCategory();
        $flow = null === $category ? 'both' : CashflowCategoryTreeBuilder::flow($category);

        return [
            'oppositeDirection' => match ($draft->getOperationType()) {
                CashTransactionAutoRuleOperationType::INFLOW => 'out' === $flow,
                CashTransactionAutoRuleOperationType::OUTFLOW => 'in' === $flow,
                CashTransactionAutoRuleOperationType::ANY => false,
            },
            'saved' => false,
            'confirmationError' => null,
            'preview' => $preview,
            'confirmation' => $this->confirmation->issue($draft, $actorId, $original?->getRevision() ?? 0, $preview->activeVersions),
        ];
    }

    /** @return array<string, string> */
    public function getResponsibilityCenterChoices(
        FinancialResponsibilityCenterFacade $facade,
        string $companyId,
        ?string $currentId = null,
    ): array {
        $centers = $facade->getActiveChoices($companyId);
        $activeIds = array_map(
            static fn (FinancialResponsibilityCenterDTO $center): string => $center->id,
            $centers,
        );
        if (null !== $currentId && !in_array($currentId, $activeIds, true)) {
            $current = $facade->findByIdAndCompany($currentId, $companyId);
            if (null !== $current) {
                $centers[] = $current;
            }
        }

        $choices = [];
        foreach ($centers as $center) {
            $choices[sprintf(
                '%s [%s]%s',
                $center->name,
                $center->code,
                $center->isActive() ? '' : ' — архив, только сохранение',
            )] = $center->id;
        }

        return $choices;
    }

    /** @param FormInterface<CashTransactionAutoRule> $form */
    private function validatePairTarget(
        FormInterface $form,
        ?string $currentProjectDirectionId,
        ?string $currentResponsibilityCenterId,
        CashTransactionAutoRule $rule,
    ): void {
        if (!$form->isSubmitted() || !$form->isSynchronized()) {
            return;
        }

        try {
            $this->targetValidator->assertValidChange(
                (string) $rule->getCompany()->getId(),
                $currentProjectDirectionId,
                $currentResponsibilityCenterId,
                $rule->getProjectDirection()?->getId(),
                $rule->getResponsibilityCenterId(),
            );
        } catch (\DomainException $exception) {
            $field = CompanyFacade::ALLOCATION_PROJECT_ERROR === $exception->getMessage() ? 'projectDirection' : 'responsibilityCenterId';
            $form->get($field)->addError(new FormError($exception->getMessage()));
        }
    }
}
