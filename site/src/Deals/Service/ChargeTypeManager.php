<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Company\Repository\CompanyMemberRepository;
use App\Deals\DTO\ChargeTypeFormData;
use App\Deals\Entity\ChargeType;
use App\Deals\Exception\AccessDenied;
use App\Deals\Exception\ValidationFailed;
use App\Deals\Repository\ChargeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

final class ChargeTypeManager
{
    public function __construct(
        private readonly \App\Finance\Facade\FinanceFacade $categories,
        private readonly EntityManagerInterface $em,
        private readonly ChargeTypeRepository $chargeTypeRepository,
        private readonly CompanyMemberRepository $companyMemberRepository,
    ) {
    }

    public function create(ChargeTypeFormData $data, User $user, Company $company, bool $writeCategory = false): ChargeType
    {
        $this->assertCompanyAccess($user, $company);

        return $this->transactional(function () use ($data, $company, $writeCategory): ChargeType {
            $code = (string) $data->code;
            $this->assertCodeUnique($company, $code);

            $chargeType = new ChargeType(
                id: Uuid::uuid4()->toString(),
                company: $company,
                code: $code,
                name: (string) $data->name,
            );

            $this->apply($data, $chargeType, $writeCategory);
            $chargeType->setUpdatedAt(new \DateTimeImmutable());

            $this->em->persist($chargeType);

            return $chargeType;
        });
    }

    public function update(string $id, ChargeTypeFormData $data, User $user, Company $company, bool $writeCategory = false): ChargeType
    {
        $this->assertCompanyAccess($user, $company);
        $chargeType = $this->findChargeType($id, $company);

        return $this->transactional(function () use ($chargeType, $data, $company, $writeCategory): ChargeType {
            $this->em->refresh($chargeType, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $code = (string) $data->code;
            $this->assertCodeUnique($company, $code, $chargeType->getId());

            $this->apply($data, $chargeType, $writeCategory);
            $chargeType->setUpdatedAt(new \DateTimeImmutable());

            return $chargeType;
        });
    }

    private function apply(ChargeTypeFormData $data, ChargeType $type, bool $writeCategory): void
    {
        $data->applyToEntity($type);
        if (!$writeCategory) {
            return;
        }
        $id = null === $data->expenseCategoryId ? null : strtolower($data->expenseCategoryId);
        if (null !== $id) {
            try {
                $this->categories->lockExpenseCategories((string) $type->getCompany()->getId(), [$id]);
            } catch (\DomainException) {
                throw new ValidationFailed('Статья не найдена', ['expenseCategoryId' => 'Статья не найдена']);
            }
        }
        $type->setExpenseCategoryId($id);
    }

    public function setCategory(string $id, \App\Deals\Api\Request\SetChargeTypeCategoryRequest $input, User $user, Company $company, DealSales $sales, \App\Finance\Facade\FinanceFacade $finance): void
    {
        $this->assertCompanyAccess($user, $company);
        $type = $this->findChargeType($id, $company);
        $this->transactional(function () use ($type, $input, $company, $user, $sales, $finance): ChargeType {
            $this->em->lock($company, \Doctrine\DBAL\LockMode::PESSIMISTIC_READ);
            $sales->requireWrite((string) $company->getId(), (string) $user->getId());
            $this->em->refresh($type, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $next = null === $input->categoryId ? null : strtolower($input->categoryId);
            if ($type->expenseCategoryId() !== $input->previousCategoryId && $type->expenseCategoryId() !== $next) {
                throw new \App\Deals\Exception\InvalidDealState('Статья изменилась. Обновите страницу.');
            }
            if (null !== $next) {
                $finance->lockExpenseCategories((string) $company->getId(), [$next]);
            }
            $type->setExpenseCategoryId($next);

            return $type;
        });
    }

    public function setActive(string $id, bool $active, User $user, Company $company): ChargeType
    {
        $this->assertCompanyAccess($user, $company);
        $chargeType = $this->findChargeType($id, $company);
        if ($chargeType->isActive() === $active) {
            return $chargeType;
        }

        return $this->transactional(function () use ($chargeType, $active): ChargeType {
            $chargeType->setIsActive($active);
            $chargeType->setUpdatedAt(new \DateTimeImmutable());

            return $chargeType;
        });
    }

    private function transactional(callable $operation): ChargeType
    {
        $this->em->beginTransaction();

        try {
            $result = $operation();
            $this->em->flush();
            $this->em->commit();

            return $result;
        } catch (\Throwable $exception) {
            $this->rollbackSafely();

            throw $exception;
        }
    }

    private function rollbackSafely(): void
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            $this->em->rollback();
        }
    }

    private function assertCompanyAccess(User $user, Company $company): void
    {
        if ($company->getUser() === $user) {
            return;
        }

        $member = $this->companyMemberRepository->findActiveOneByCompanyAndUser($company, $user);
        if (!$member) {
            throw new AccessDenied('Нет доступа к компании.');
        }
    }

    private function findChargeType(string $id, Company $company): ChargeType
    {
        $chargeType = $this->chargeTypeRepository->findOneByIdForCompany($id, $company);
        if (!$chargeType) {
            throw new ValidationFailed('Тип расходов не найден.');
        }

        return $chargeType;
    }

    private function assertCodeUnique(Company $company, string $code, ?string $excludeId = null): void
    {
        $this->em->getConnection()->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['charge-type:'.$company->getId().':'.$code]);
        $existing = $this->chargeTypeRepository->findOneByCompanyAndCode($company, $code, $excludeId);
        if ($existing) {
            throw new ValidationFailed('Тип расходов с таким кодом уже есть.', ['code' => 'Код уже занят', 'existingId' => $existing->getId()]);
        }
    }
}
