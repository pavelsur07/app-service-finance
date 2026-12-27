<?php

declare(strict_types=1);

namespace App\Tests\Support\Cash;

use App\Cash\Application\DTO\BankStatementDayInput;
use App\Cash\Application\DTO\BankStatementLineInput;
use App\Cash\Application\DTO\StatementImportSummary;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashCategorySuggestion;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Facade\CashFacade;
use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Company\Entity\User;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Контрольная выписка: docs/tasks/cash-dds-automation/plan.md, раздел 3.
 * 10 строк банка → 9 операций и 1 дубль, остаток 200 000 → 338 000 ₽.
 */
final class ControlStatement
{
    /** @var array<string, CashflowCategory> */
    public array $categories = [];
    public string $importId = '';

    private function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CashFacade $facade,
        public readonly User $owner,
        public readonly Company $company,
        public readonly MoneyAccount $account,
    ) {
    }

    public static function seed(EntityManagerInterface $em, CashFacade $facade, int $index): self
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $companyId = (string) $company->getId();
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid4()->toString())->forCompany($company)->withCurrency('RUB')->build();
        $account->setOpeningBalance('200000.00');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('today -30 days'));
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Общий', ProjectDirection::CODE_GENERAL);
        $center = new FinancialResponsibilityCenter($companyId, FinancialResponsibilityCenter::CODE_GENERAL, FinancialResponsibilityCenter::NAME_GENERAL);
        foreach ([$owner, $company, $account, $project, $center, new FinancialResponsibilityCenterProject($companyId, $project, $center)] as $entity) {
            $em->persist($entity);
        }
        $self = new self($em, $facade, $owner, $company, $account);
        foreach (['ozon' => ['Поступления Ozon', PaymentPlanType::INFLOW], 'ads' => ['Реклама', PaymentPlanType::OUTFLOW], 'bank' => ['Банковские услуги', PaymentPlanType::OUTFLOW],
            'cloud' => ['Облачные услуги', PaymentPlanType::OUTFLOW], 'interest' => ['Проценты по кредитам', PaymentPlanType::OUTFLOW], 'rent' => ['Аренда', PaymentPlanType::OUTFLOW]] as $code => [$name, $type]) {
            $category = new CashflowCategory(Uuid::uuid4()->toString(), $company);
            $category->setName($name)->setOperationType($type);
            $em->persist($category);
            $self->categories[$code] = $category;
        }
        $em->flush();

        return $self;
    }

    /**
     * @param list<array{string, bool, string, string, string, string}>|null $rows строки вместо контрольных
     *
     * @return array{int, int, int} создано, дубли, ошибки
     */
    public function import(?array $rows = null): array
    {
        $companyId = (string) $this->company->getId();
        $this->importId = $this->facade->startStatementImportLog($companyId, 'bank:alfa');
        $this->em->flush();
        $day = new BankStatementDayInput(new \DateTimeImmutable('today'), $this->lines($rows));
        $result = $this->em->wrapInTransaction(fn () => $this->facade->importBankStatementDay($companyId, (string) $this->account->getId(), 'alfa', $day, $this->importId));
        $this->facade->finishStatementImportLog($companyId, $this->importId, new StatementImportSummary(1, 1, $result->created, $result->skippedDuplicates, $result->errors));
        $this->em->flush();

        return [$result->created, $result->skippedDuplicates, $result->errors];
    }

    /** Состояние после правил и ИИ: 01, 02, 06 по правилу; 03–05 с подсказкой «Реклама». */
    public function classify(): void
    {
        foreach (['01' => 'ozon', '02' => 'ozon', '06' => 'bank'] as $line => $code) {
            $tx = $this->operation($line);
            $tx->setCashflowCategory($this->categories[$code]);
            $tx->replaceSplits([new CashTransactionSplit($tx, $this->categories[$code], $tx->getAmount(), CashTransactionSplitSource::AUTO)]);
        }
        foreach (['03', '04', '05'] as $line) {
            $this->suggest($line, 'ads');
        }
        $this->em->flush();
    }

    public function suggest(string $line, string $code): void
    {
        $suggestion = new CashCategorySuggestion((string) $this->company->getId(), $this->id($line), Uuid::uuid4()->toString(), new \DateTimeImmutable('-1 hour'));
        $suggestion->suggest((string) $this->categories[$code]->getId(), 0.91, 'accepted', 'stub/categorize', 'categorize_transactions/v1', new \DateTimeImmutable());
        $this->em->persist($suggestion);
    }

    public function id(string $line): string
    {
        return (string) $this->em->getConnection()->fetchOne(
            'SELECT id FROM cash_transaction WHERE company_id = :company AND external_id = :external',
            ['company' => $this->company->getId(), 'external' => 'line-'.$line],
        );
    }

    public function operation(string $line): CashTransaction
    {
        return $this->em->find(CashTransaction::class, $this->id($line)) ?? throw new \LogicException('Нет строки '.$line);
    }

    /**
     * @param list<array{string, bool, string, string, string, string}>|null $rows
     *
     * @return list<BankStatementLineInput>
     */
    private function lines(?array $rows): array
    {
        $rows ??= [
            ['01', true, '120000.00', 'Ozon · перечисление выручки', '7704217370', 'Ozon'],
            ['02', true, '80000.00', 'Ozon · перечисление выручки', '7704217370', 'Ozon'],
            ['03', false, '10000.00', 'Яндекс · реклама, счёт 101', '7736207543', 'Яндекс'],
            ['04', false, '15000.00', 'Яндекс · реклама, счёт 102', '7736207543', 'Яндекс'],
            ['05', false, '3000.00', 'Яндекс · облачный сервис', '7736207543', 'Яндекс'],
            ['06', false, '500.00', 'Банк · обслуживание счёта', '7728168971', 'Банк'],
            ['07', false, '4000.00', 'Банк · проценты по кредиту', '7728168971', 'Банк'],
            ['08', true, '500.00', 'Банк · возврат комиссии', '7728168971', 'Банк'],
            ['09', false, '30000.00', 'Арендодатель · склад', '7701234567', 'Арендодатель'],
            // Строка 10 — повтор строки 03 с тем же банковским ID.
            ['03', false, '10000.00', 'Яндекс · реклама, счёт 101', '7736207543', 'Яндекс'],
        ];

        return array_map(static fn (array $row): BankStatementLineInput => new BankStatementLineInput(
            'line-'.$row[0], $row[1], $row[2], 'RUB', new \DateTimeImmutable('today'), $row[3], $row[4], $row[5],
        ), $rows);
    }
}
