<?php

declare(strict_types=1);

namespace App\Company\Facade;

use App\Company\Application\CreateCompanyOwnerAccountAction;
use App\Company\Application\DTO\ProjectDirectionDTO;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\Counterparty;
use App\Company\Entity\ProjectDirection;
use App\Company\Entity\User;
use App\Company\Enum\BusinessProfile;
use App\Company\Exception\CompanyNotFoundException;
use App\Company\Infrastructure\Repository\CompanyRepository;
use App\Company\Repository\CompanyMemberRepository;
use App\Company\Repository\CounterpartyRepository;
use App\Company\Repository\ProjectDirectionRepository;
use App\Company\Repository\UserRepository;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Company\Security\ModuleAccessResolver;
use Ramsey\Uuid\Uuid;

/**
 * Публичный контракт модуля Company для других модулей.
 */
final class CompanyFacade
{
    public const ALLOCATION_PROJECT_ERROR = 'Выберите конкретный проект. Для общих сумм есть проект „Общий“';

    // Must match companies_public_id_seq in Version20260913090000.
    private const MIN_PUBLIC_ID = 100_000;

    public function __construct(
        private readonly CompanyRepository $repository,
        private readonly CreateCompanyOwnerAccountAction $accountCreator,
        private readonly CounterpartyRepository $counterpartyRepository,
        private readonly CompanyMemberRepository $companyMemberRepository,
        private readonly ProjectDirectionRepository $projectDirectionRepository,
        private readonly UserRepository $userRepository,
        private readonly ModuleAccessResolver $moduleAccess,
    ) {
    }

    public function findById(string $companyId): ?Company
    {
        return $this->repository->findById($companyId);
    }

    /**
     * Профиль бизнеса компании — по нему модули выбирают стартовые шаблоны.
     *
     * @throws CompanyNotFoundException
     */
    public function getBusinessProfile(string $companyId): BusinessProfile
    {
        return ($this->repository->findById($companyId) ?? throw new CompanyNotFoundException($companyId))->getBusinessProfile();
    }

    /**
     * Global public identity lookup; this does not grant access to company data.
     */
    public function findByPublicId(int $publicId): ?Company
    {
        return $publicId < self::MIN_PUBLIC_ID ? null : $this->repository->findByPublicId($publicId);
    }

    /** @return list<array{id: string, label: string}> */
    public function listMembers(string $companyId): array
    {
        $company = $this->repository->findById($companyId);
        if (null === $company) {
            return [];
        }
        $choices = [];
        $owner = $company->getUser();
        if (null !== $owner && null !== $owner->getId()) {
            $choices[$owner->getId()] = ['id' => $owner->getId(), 'label' => (string) $owner->getEmail()];
        }
        foreach ($this->companyMemberRepository->findActiveUserChoicesByCompany($companyId) as $choice) {
            $choices[$choice['id']] = $choice;
        }

        return array_values($choices);
    }

    /**
     * E-mail пользователей по id — подписи авторов в журналах изменений, в том числе ушедших из компании.
     * Компанию не проверяет: id берутся из записей журнала самой компании.
     *
     * @param list<string> $userIds
     *
     * @return array<string, string> id → e-mail
     */
    public function userEmails(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, static fn (string $id): bool => Uuid::isValid($id))));
        if ([] === $userIds) {
            return [];
        }
        $emails = [];
        foreach ($this->userRepository->findBy(['id' => $userIds]) as $user) {
            $emails[(string) $user->getId()] = (string) $user->getEmail();
        }

        return $emails;
    }

    /**
     * Fresh financial rights, optionally serialized with membership/role changes.
     * Lock order for callers: company first, then module-specific resources.
     *
     * @return array{owner:bool,read:bool,write:bool}
     */
    public function financialAccess(string $companyId, string $userId, bool $lock = false): array
    {
        if (!Uuid::isValid($companyId) || !Uuid::isValid($userId)) {
            return ['owner' => false, 'read' => false, 'write' => false];
        }

        return $this->repository->financialAccess($companyId, $userId, $lock);
    }

    /** @return array<string,bool> */
    public function memberFinancialWrites(string $companyId): array
    {
        return $this->repository->memberFinancialWrites($companyId);
    }

    public function getFinanceLockBefore(string $companyId): ?\DateTimeImmutable
    {
        return $this->repository->getFinanceLockBefore($companyId);
    }

    /** Любое изменение строки компании ждёт commit вызывающего; параллельные загрузки друг другу не мешают. */
    public function lockFinancePeriodUntilCommit(string $companyId): void
    {
        $this->repository->lockFinancePeriodUntilCommit($companyId);
    }

    public function lockFinancialMaintenance(string $companyId): void
    {
        $this->repository->lockFinancialMaintenance($companyId);
    }

    public function isOwner(string $companyId, string $userId): bool
    {
        if (!Uuid::isValid($companyId) || !Uuid::isValid($userId)) {
            return false;
        }

        return $this->repository->findById($companyId)?->getUser()?->getId() === $userId;
    }

    /**
     * Создаёт пользователя-владельца, компанию и активного CompanyMember OWNER.
     *
     * @param list<string> $disabled
     */
    public function createOwnerAccount(string $email, string $plainPassword, string $companyName, BusinessProfile $businessProfile = BusinessProfile::DEFAULT, array $disabled = [], ?string $actorId = null): Company
    {
        $user = new User(Uuid::uuid7()->toString());
        $user->setEmail($email);

        return ($this->accountCreator)($user, $plainPassword, $companyName, businessProfile: $businessProfile, disabled: $disabled, actorId: $actorId);
    }

    /**
     * Возвращает список ID всех активных (не помеченных к удалению) компаний в системе.
     * Используется воркерами и CLI-командами других модулей.
     *
     * @return list<string>
     */
    public function getAllActiveCompanyIds(): array
    {
        return $this->repository->getAllActiveCompanyIds();
    }

    /**
     * ID компаний, помеченных владельцем к удалению: фоновые задачи других модулей
     * (напоминания биллинга) их пропускают.
     *
     * @return list<string>
     */
    public function getDeletionRequestedCompanyIds(): array
    {
        return $this->repository->getDeletionRequestedCompanyIds();
    }

    /**
     * Возвращает компании по списку ID как простые DTO-массивы,
     * чтобы вызывающий модуль не тянул Entity.
     *
     * @param list<string> $companyIds
     *
     * @return list<array{id: string, name: string}>
     */
    public function getCompaniesByIds(array $companyIds): array
    {
        return $this->repository->findByIds($companyIds);
    }

    /**
     * Контрагент строго в рамках компании — защита от обращения к чужим данным по id.
     */
    public function findCounterpartyByIdAndCompany(string $counterpartyId, string $companyId): ?Counterparty
    {
        if (!Uuid::isValid($counterpartyId) || !Uuid::isValid($companyId)) {
            return null;
        }

        return $this->counterpartyRepository->findOneByIdAndCompany($counterpartyId, $companyId);
    }

    public function findProjectDirectionByIdAndCompany(string $projectDirectionId, string $companyId): ?ProjectDirection
    {
        if (!Uuid::isValid($projectDirectionId) || !Uuid::isValid($companyId)) {
            return null;
        }

        return $this->projectDirectionRepository->findOneByIdAndCompanyId($projectDirectionId, $companyId);
    }

    /**
     * Компании, доступные пользователю: которыми он владеет, либо в которых
     * состоит активным участником. Используется для выбора компании при
     * межкомпанийных операциях (например, импорт справочников).
     *
     * @return list<array{id: string, name: string}>
     */
    public function listAccessibleCompaniesForUser(string $userId): array
    {
        return array_map(
            static fn (Company $company): array => [
                'id' => (string) $company->getId(),
                'name' => (string) $company->getName(),
            ],
            $this->accessibleCompaniesForUser($userId),
        );
    }

    /**
     * ID компаний, которыми пользователь владеет (без компаний, где он только участник).
     *
     * @return list<string>
     */
    public function ownedCompanyIds(string $userId): array
    {
        if (!Uuid::isValid($userId)) {
            return [];
        }

        return array_values(array_map(static fn (Company $company): string => (string) $company->getId(), $this->repository->findByUserId($userId)));
    }

    /**
     * Владелец компании либо активный CompanyMember — единственные, у кого
     * есть доступ к данным компании. Помеченная к удалению компания недоступна.
     */
    public function userHasAccess(string $companyId, string $userId): bool
    {
        return Uuid::isValid($companyId) && Uuid::isValid($userId)
            && $this->repository->isAccessibleByUser($companyId, $userId);
    }

    /**
     * Право пользователя на модуль компании без HTTP-сессии (фоновые задачи от имени пользователя):
     * владелец либо активный участник с уровнем не ниже $level. Компания, помеченная к удалению, недоступна.
     */
    public function userHasModuleAccess(string $companyId, string $userId, Module $module, AccessLevel $level): bool
    {
        if (!Uuid::isValid($companyId) || !Uuid::isValid($userId)) {
            return false;
        }
        $company = $this->repository->findById($companyId);
        $user = $this->userRepository->find($userId);
        if (null === $company || !$user instanceof User) {
            return false;
        }

        return $this->moduleAccess->allowsForCompany($user, $company, $this->companyMemberRepository->findActiveOneByCompanyAndUser($company, $user), $module, $level);
    }

    /**
     * Пользователь с таким id существует (без проверки доступа к компании).
     */
    public function userExists(string $userId): bool
    {
        return Uuid::isValid($userId) && null !== $this->userRepository->find($userId);
    }

    /**
     * Проекты компании для пикера в формах, связанных с сущностью (legacy-ассоциации
     * `ProjectDirection`): `$treeOrder` — обход дерева, иначе по названию.
     *
     * @return list<ProjectDirection>
     */
    public function listProjectDirectionEntities(string $companyId, bool $treeOrder): array
    {
        $company = $this->findById($companyId);
        if (null === $company) {
            return [];
        }

        /** @var list<ProjectDirection> $projects */
        $projects = array_values($treeOrder
            ? $this->projectDirectionRepository->findTreeByCompany($company)
            : $this->projectDirectionRepository->findBy(['company' => $company], ['name' => 'ASC']));

        return $projects;
    }

    /**
     * Проекты компании в порядке дерева — для отчётов и фильтров без legacy-ассоциаций.
     *
     * @return list<ProjectDirectionDTO>
     */
    public function listProjectDirections(string $companyId): array
    {
        return array_map(
            static fn (ProjectDirection $project): ProjectDirectionDTO => new ProjectDirectionDTO(
                (string) $project->getId(),
                $project->getName(),
                $project->getLevel(),
            ),
            $this->listProjectDirectionEntities($companyId, treeOrder: true),
        );
    }

    /** @return list<array{id:string,name:string,level:int,selectable:bool}> */
    public function allocationProjects(string $companyId): array
    {
        $projects = $this->listProjectDirectionEntities($companyId, treeOrder: true);
        $parents = [];
        foreach ($projects as $project) {
            if (null !== $parent = $project->getParent()) {
                $parents[(string) $parent->getId()] = true;
            }
        }

        return array_map(static fn (ProjectDirection $project): array => [
            'id' => (string) $project->getId(),
            'name' => $project->getName(),
            'level' => $project->getLevel(),
            'selectable' => ProjectDirection::CODE_GENERAL === $project->getSystemCode() || !isset($parents[$project->getId()]),
        ], $projects);
    }

    /** @return array<string, bool> */
    public function allocationProjectFlags(string $companyId): array
    {
        return array_column($this->allocationProjects($companyId), 'selectable', 'id');
    }

    /** @param list<string> $projectIds */
    public function assertAllocationProjects(string $companyId, array $projectIds): void
    {
        if ([] === $projectIds) {
            return;
        }
        $selectable = $this->allocationProjectFlags($companyId);
        foreach ($projectIds as $id) {
            if (!($selectable[$id] ?? false)) {
                throw new \DomainException(self::ALLOCATION_PROJECT_ERROR);
            }
        }
    }

    /**
     * Системный проект «Основной» компании — для документов, которым проект не указан.
     */
    public function findDefaultProjectDirection(string $companyId): ?ProjectDirection
    {
        $company = $this->findById($companyId);

        return null === $company ? null : $this->projectDirectionRepository->findDefaultForCompany($company);
    }

    /**
     * @return list<Company>
     */
    private function accessibleCompaniesForUser(string $userId): array
    {
        // The paginated SPA discovery and legacy access checks use the same policy.
        return $this->repository->findAccessibleByUserId($userId);
    }
}
