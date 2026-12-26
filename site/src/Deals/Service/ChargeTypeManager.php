<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Company\Repository\CompanyMemberRepository;
use App\Deals\DTO\ChargeTypeFormData;
use App\Deals\Entity\ChargeType;
use App\Deals\Exception\AccessDenied;
use App\Deals\Exception\InvalidDealState;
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
            if ($writeCategory && \array_key_exists('previousCategoryId', get_object_vars($data))
                && strtolower((string) $data->expenseCategoryId) !== (string) $chargeType->expenseCategoryId()
                && strtolower((string) $data->previousCategoryId) !== (string) $chargeType->expenseCategoryId()) {
                throw new InvalidDealState('Статью изменили, обновите страницу.');
            }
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
            throw new ValidationFailed('Тип расходов с таким кодом уже есть.', ['code' => 'Код уже занят', 'existingId' => $existing->getId(), 'existingName' => $existing->getName()]);
        }
    }
}
