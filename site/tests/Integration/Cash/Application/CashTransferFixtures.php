<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Cash\Application\Service\Category\CashflowSystemCategoryService;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Компания с двумя счетами и системными категориями для тестов переводов.
 *
 * @property EntityManagerInterface $em
 */
trait CashTransferFixtures
{
    /**
     * @return array{Company, MoneyAccount, MoneyAccount}
     */
    private function fixture(
        string $sourceCurrency,
        string $targetCurrency,
        bool $withCategories = true,
        MoneyAccountType $sourceType = MoneyAccountType::BANK,
        MoneyAccountType $targetType = MoneyAccountType::BANK,
    ): array {
        $user = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail('transfer-'.Uuid::uuid4().'@example.test')
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($user)
            ->withName('Transfer company '.Uuid::uuid4())
            ->build();
        $sourceAccount = new MoneyAccount(
            Uuid::uuid4()->toString(),
            $company,
            $sourceType,
            'Source '.$sourceCurrency.' '.Uuid::uuid4(),
            $sourceCurrency,
        );
        $targetAccount = new MoneyAccount(
            Uuid::uuid4()->toString(),
            $company,
            $targetType,
            'Target '.$targetCurrency.' '.Uuid::uuid4(),
            $targetCurrency,
        );
        $sourceAccount->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01'));
        $targetAccount->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01'));
        $project = new ProjectDirection(
            Uuid::uuid4()->toString(),
            $company,
            'Общий',
            ProjectDirection::CODE_GENERAL,
        );
        $center = new FinancialResponsibilityCenter(
            (string) $company->getId(),
            FinancialResponsibilityCenter::CODE_GENERAL,
            FinancialResponsibilityCenter::NAME_GENERAL,
        );

        foreach ([$user, $company, $sourceAccount, $targetAccount, $project, $center] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->persist(new FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center));
        $this->em->flush();
        if ($withCategories) {
            self::getContainer()->get(CashflowSystemCategoryService::class)->ensureStructure($company);
            $this->em->flush();
        }

        return [$company, $sourceAccount, $targetAccount];
    }

    private function extraAccount(Company $company, string $currency): MoneyAccount
    {
        $account = new MoneyAccount(
            Uuid::uuid4()->toString(),
            $company,
            MoneyAccountType::BANK,
            'Extra '.$currency.' '.Uuid::uuid4(),
            $currency,
        );
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01'));
        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}
