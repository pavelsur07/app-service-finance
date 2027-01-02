<?php

declare(strict_types=1);

namespace App\Company\Facade;

use App\Company\Application\DTO\FinancialResponsibilityCenterDTO;
use App\Company\Application\DTO\FinancialResponsibilityCenterProjectDTO;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Company\Repository\FinancialResponsibilityCenterProjectRepository;
use App\Company\Repository\FinancialResponsibilityCenterRepository;

readonly class FinancialResponsibilityCenterFacade
{
    public function __construct(
        private FinancialResponsibilityCenterRepository $centerRepository,
        private FinancialResponsibilityCenterProjectRepository $projectRepository,
        private CompanyFacade $companies,
    ) {
    }

    /**
     * @return list<FinancialResponsibilityCenterDTO>
     */
    public function getActiveChoices(string $companyId): array
    {
        return \array_map(
            self::toDTO(...),
            $this->centerRepository->findActiveByCompanyId($companyId),
        );
    }

    public function findByIdAndCompany(string $id, string $companyId): ?FinancialResponsibilityCenterDTO
    {
        $center = $this->centerRepository->findOneByIdAndCompanyId($id, $companyId);

        return null === $center ? null : self::toDTO($center);
    }

    /**
     * ЦФО компании по списку идентификаторов, включая архивные, — одним запросом.
     * Чужие и несуществующие идентификаторы в ответ не попадают.
     *
     * @param list<string> $ids
     *
     * @return list<FinancialResponsibilityCenterDTO>
     */
    public function getByIds(string $companyId, array $ids): array
    {
        return array_map(
            self::toDTO(...),
            $this->centerRepository->findByIdsAndCompanyId(array_values(array_unique($ids)), $companyId),
        );
    }

    /**
     * Названия ЦФО компании по списку идентификаторов — одним запросом на страницу списка.
     * Чужие и несуществующие идентификаторы в ответ не попадают.
     *
     * @param list<string> $ids
     *
     * @return array<string, string> id => название
     */
    public function getNamesByIds(string $companyId, array $ids): array
    {
        $names = [];
        foreach ($this->centerRepository->findByIdsAndCompanyId(array_values(array_unique($ids)), $companyId) as $center) {
            $names[$center->getId()] = $center->getName();
        }

        return $names;
    }

    public function findGeneralPair(string $companyId): ?FinancialResponsibilityCenterProjectDTO
    {
        $pair = $this->projectRepository->findGeneralByCompanyId($companyId);

        return null === $pair ? null : new FinancialResponsibilityCenterProjectDTO(
            projectDirectionId: (string) $pair->getProjectDirection()->getId(),
            responsibilityCenterId: $pair->getResponsibilityCenter()->getId(),
        );
    }

    /**
     * @return list<FinancialResponsibilityCenterProjectDTO>
     */
    public function getActivePairs(string $companyId, bool $forAllocation = false): array
    {
        $availability = $forAllocation ? array_column($this->companies->allocationProjects($companyId), 'selectable', 'id') : [];

        return \array_map(
            static fn (FinancialResponsibilityCenterProject $pair): FinancialResponsibilityCenterProjectDTO => new FinancialResponsibilityCenterProjectDTO(
                projectDirectionId: (string) $pair->getProjectDirection()->getId(),
                responsibilityCenterId: $pair->getResponsibilityCenter()->getId(),
                responsibilityCenterName: $pair->getResponsibilityCenter()->getName(),
                selectable: !$forAllocation || ($availability[(string) $pair->getProjectDirection()->getId()] ?? false),
                system: ProjectDirection::CODE_GENERAL === $pair->getProjectDirection()->getSystemCode()
                    && $pair->getResponsibilityCenter()->isSystem(),
            ),
            $this->projectRepository->findActiveByCompanyId($companyId),
        );
    }

    public function isProjectAllowed(
        string $companyId,
        string $projectDirectionId,
        string $responsibilityCenterId,
    ): bool {
        return $this->projectRepository->isAllowed(
            $companyId,
            $projectDirectionId,
            $responsibilityCenterId,
        );
    }

    /**
     * @return list<string>
     */
    public function getAllowedProjectIds(string $companyId, string $responsibilityCenterId): array
    {
        return $this->projectRepository->findProjectIds($companyId, $responsibilityCenterId);
    }

    private static function toDTO(FinancialResponsibilityCenter $center): FinancialResponsibilityCenterDTO
    {
        return new FinancialResponsibilityCenterDTO(
            id: $center->getId(),
            code: $center->getCode(),
            name: $center->getName(),
            sort: $center->getSort(),
            status: $center->getStatus()->value,
            system: $center->isSystem(),
            version: $center->getVersion(),
        );
    }
}
