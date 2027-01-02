<?php

declare(strict_types=1);

namespace App\Cash\Application\Service;

use App\Company\Application\DTO\FinancialResponsibilityCenterProjectDTO;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use Ramsey\Uuid\Uuid;

final readonly class CashTransactionResponsibilityCenterResolver
{
    private const UNAVAILABLE_PAIR_MESSAGE = 'Выбранная пара проекта и ЦФО недоступна.';

    public function __construct(
        private FinancialResponsibilityCenterFacade $responsibilityCenterFacade,
    ) {
    }

    public function resolveForCreate(
        string $companyId,
        ?string $projectDirectionId,
        ?string $responsibilityCenterId,
    ): FinancialResponsibilityCenterProjectDTO {
        $this->assertCompanyId($companyId);

        if (null === $projectDirectionId && null === $responsibilityCenterId) {
            return $this->responsibilityCenterFacade->findGeneralPair($companyId)
                ?? throw new \DomainException('Системная пара проекта и ЦФО не настроена для компании.');
        }

        return $this->resolveExplicitPair($companyId, $projectDirectionId, $responsibilityCenterId);
    }

    /** @param list<FinancialResponsibilityCenterProjectDTO>|null $pairs */
    public function resolveChangedPairForUpdate(
        string $companyId,
        ?string $currentProjectDirectionId,
        ?string $currentResponsibilityCenterId,
        ?string $submittedProjectDirectionId,
        ?string $submittedResponsibilityCenterId,
        ?array $pairs = null,
    ): ?FinancialResponsibilityCenterProjectDTO {
        $this->assertCompanyId($companyId);

        if ($currentProjectDirectionId === $submittedProjectDirectionId
            && $currentResponsibilityCenterId === $submittedResponsibilityCenterId) {
            return null;
        }

        return $this->resolveExplicitPair(
            $companyId,
            $submittedProjectDirectionId,
            $submittedResponsibilityCenterId,
            $currentProjectDirectionId,
            $pairs,
        );
    }

    /** @param list<FinancialResponsibilityCenterProjectDTO>|null $pairs */
    private function resolveExplicitPair(
        string $companyId,
        ?string $projectDirectionId,
        ?string $responsibilityCenterId,
        ?string $currentProjectId = null,
        ?array $pairs = null,
    ): FinancialResponsibilityCenterProjectDTO {
        if (null === $projectDirectionId || null === $responsibilityCenterId) {
            throw new \DomainException('Укажите проект и ЦФО.');
        }

        if (!Uuid::isValid($projectDirectionId) || !Uuid::isValid($responsibilityCenterId)) {
            throw new \DomainException(self::UNAVAILABLE_PAIR_MESSAGE);
        }

        $pairs ??= $this->responsibilityCenterFacade->getActivePairs($companyId, forAllocation: true);
        foreach ($pairs as $pair) {
            if ($pair->projectDirectionId === $projectDirectionId && $pair->responsibilityCenterId === $responsibilityCenterId) {
                if (!$pair->selectable && $currentProjectId !== $projectDirectionId) {
                    throw new \DomainException(CompanyFacade::ALLOCATION_PROJECT_ERROR);
                }

                return $pair;
            }
        }

        throw new \DomainException(self::UNAVAILABLE_PAIR_MESSAGE);
    }

    private function assertCompanyId(string $companyId): void
    {
        if (!Uuid::isValid($companyId)) {
            throw new \DomainException('Компания не найдена.');
        }
    }
}
