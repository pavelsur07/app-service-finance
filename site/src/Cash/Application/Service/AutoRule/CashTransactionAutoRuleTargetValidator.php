<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use Ramsey\Uuid\Uuid;

final readonly class CashTransactionAutoRuleTargetValidator
{
    private const UNAVAILABLE_MESSAGE = 'Выбранный ЦФО недоступен для автоправила.';

    public function __construct(
        private FinancialResponsibilityCenterFacade $responsibilityCenterFacade,
    ) {
    }

    public static function categoryIssue(CashTransactionAutoRule $rule, ?CashDirection $direction = null): ?string
    {
        $category = $rule->getCashflowCategory();
        if (null === $category) {
            return null; // Отсутствие цели при сохранении проверяет NotNull.
        }
        if ($category->getCompany()->getId() !== $rule->getCompany()->getId()) {
            return 'Статья ДДС недоступна для этой компании.';
        }
        if (CashflowCategoryStatus::ACTIVE !== $category->getStatus()) {
            return 'Статья ДДС отключена. Выберите действующую статью.';
        }
        if ($category->isSystem() || in_array($category->getCode(), [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED], true)) {
            return 'Системную статью ДДС нельзя назначать автоправилом.';
        }
        if (!$category->getChildren()->isEmpty()) {
            return 'Выберите статью ДДС без вложенных статей.';
        }

        // Для сторно финансист явно задаёт направление операции, его уже проверил matcher.
        if (null !== $direction && CashTransactionAutoRuleOperationType::ANY === $rule->getOperationType()) {
            $flow = CashflowCategoryTreeBuilder::flow($category);
            if ('both' !== $flow && $flow !== (CashDirection::INFLOW === $direction ? 'in' : 'out')) {
                return 'Направление статьи не совпадает с операцией. Для сторно задайте направление правила явно.';
            }
        }

        return null;
    }

    public function assertValidChange(
        string $companyId,
        ?string $currentProjectDirectionId,
        ?string $currentResponsibilityCenterId,
        ?string $submittedProjectDirectionId,
        ?string $submittedResponsibilityCenterId,
    ): void {
        if ($currentProjectDirectionId === $submittedProjectDirectionId
            && $currentResponsibilityCenterId === $submittedResponsibilityCenterId) {
            return;
        }

        if (null !== $submittedProjectDirectionId && null === $submittedResponsibilityCenterId) {
            throw new \DomainException('Для проекта автоправила укажите ЦФО.');
        }

        if (null === $submittedResponsibilityCenterId) {
            return;
        }

        if (!Uuid::isValid($companyId) || !Uuid::isValid($submittedResponsibilityCenterId)) {
            throw new \DomainException(self::UNAVAILABLE_MESSAGE);
        }

        $center = $this->responsibilityCenterFacade->findByIdAndCompany(
            $submittedResponsibilityCenterId,
            $companyId,
        );
        if (null === $center || !$center->isActive()) {
            throw new \DomainException(self::UNAVAILABLE_MESSAGE);
        }

        if (null === $submittedProjectDirectionId) {
            return;
        }

        foreach ($this->responsibilityCenterFacade->getActivePairs($companyId, forAllocation: true) as $pair) {
            if ($pair->projectDirectionId === $submittedProjectDirectionId && $pair->responsibilityCenterId === $submittedResponsibilityCenterId) {
                if (!$pair->selectable && $submittedProjectDirectionId !== $currentProjectDirectionId) {
                    throw new \DomainException(CompanyFacade::ALLOCATION_PROJECT_ERROR);
                }

                return;
            }
        }

        throw new \DomainException('Выбранная пара проекта и ЦФО недоступна для автоправила.');
    }
}
