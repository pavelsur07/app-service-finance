<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\Transaction;

use App\Cash\Application\AddCashTransactionAction;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\DTO\CashTransactionSplitInput;
use App\Cash\Application\DTO\CashTransactionSplitsInput;
use App\Cash\Application\Transaction\SaveCashTransactionSplitsAction;
use App\Cash\Application\Transaction\UpdateCashTransactionAction;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Infrastructure\Query\CashTransactionAutoRuleCandidateQuery;
use App\Company\Domain\Service\CounterpartyNameNormalizer;
use App\Company\Entity\Counterparty;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Company\Enum\CounterpartyType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class CashTransactionServiceTest extends IntegrationTestCase
{
    private AddCashTransactionAction $addTransaction;
    private UpdateCashTransactionAction $updateTransaction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->addTransaction = self::getContainer()->get(AddCashTransactionAction::class);
        $this->updateTransaction = self::getContainer()->get(UpdateCashTransactionAction::class);
    }

    public function testPhraseHistoryUsesManualCreationAndLatestSplitConfirmation(): void
    {
        $fixture = $this->tenantSafetyFixture();
        $company = $fixture['company'];
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        $this->em->persist($party);
        $category = $this->extraCategory($company);
        $other = $this->extraCategory($company);
        $dto = $this->tenantSafetyDto((string) $company->getId(), (string) $fixture['account']->getId());
        $dto->occurredAt = new \DateTimeImmutable('today');
        $dto->cashflowCategoryId = $category->getId();
        $dto->counterpartyId = $party->getId();
        $dto->description = 'Лицензии по договору';

        $imported = ($this->addTransaction)($dto);
        $importedSplit = $imported->getSplits()->first();
        self::assertInstanceOf(CashTransactionSplit::class, $importedSplit);
        $importedSplit->changeSource(CashTransactionSplitSource::IMPORT);
        $this->em->flush();
        $history = self::getContainer()->get(CashTransactionAutoRuleCandidateQuery::class);
        $ids = static fn () => array_column(iterator_to_array($history->phraseHistory($dto->companyId, $dto->counterpartyId, $dto->direction->value)), 'id');
        self::assertSame([], $ids());

        $requests = self::getContainer()->get(RequestStack::class);
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $requests->push(new Request());
        $user = $company->getUser();
        self::assertNotNull($user);
        $tokens->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));
        try {
            $importedSplit->changeSource(CashTransactionSplitSource::AUTO);
            $this->em->flush();
            ($this->updateTransaction)($imported, $dto);
            self::assertSame(CashTransactionSplitSource::AUTO, $importedSplit->getSource());
            self::assertSame([], $ids(), 'Обычная правка сохраняет происхождение автоматической статьи.');

            $manual = ($this->addTransaction)($dto);
            $manualSplit = $manual->getSplits()->first();
            self::assertInstanceOf(CashTransactionSplit::class, $manualSplit);
            self::assertSame(CashTransactionSplitSource::MANUAL, $manualSplit->getSource());
            self::assertSame($user->getId(), $this->connection->fetchOne("SELECT actor_user_id FROM audit_log WHERE company_id = ? AND entity_id = ? AND action = 'CREATE'", [$dto->companyId, $manual->getId()]));
            self::assertSame([$manual->getId()], $ids(), 'При ручном создании выбор статьи подтверждают CREATE и единственная строка manual.');
            $saveSplits = self::getContainer()->get(SaveCashTransactionSplitsAction::class);
            $row = new CashTransactionSplitInput();
            $row->cashflowCategoryId = $category->getId();
            $row->amount = $dto->amount;
            $input = new CashTransactionSplitsInput();
            $input->rows = [$row];
            $saveSplits($imported, $input);
            self::assertEqualsCanonicalizing([$manual->getId(), $imported->getId()], $ids(), 'Подтверждение импортированной статьи создаёт только split-аудит.');
            $dto->cashflowCategoryId = $other->getId();
            ($this->updateTransaction)($manual, $dto);
            $this->em->flush();
            $verified = iterator_to_array($history->phraseHistory($dto->companyId, $dto->counterpartyId, $dto->direction->value));
            self::assertSame($other->getId(), array_column($verified, 'categoryId', 'id')[$manual->getId()] ?? null, 'Ручная правка должна учитываться по фактическому журналу.');
        } finally {
            $tokens->setToken(null);
            $requests->pop();
        }
        $row->cashflowCategoryId = $category->getId();
        $saveSplits($manual, $input);
        self::assertSame([$imported->getId()], $ids(), 'Позднейшее изменение статьи системой отменяет исходное ручное подтверждение.');
    }

    public function testAddPersistsAllFields(): void
    {
        $user = UserBuilder::aUser()
            ->withEmail('t@example.com')
            ->withPasswordHash('pass')
            ->build();

        $company = CompanyBuilder::aCompany()
            ->withOwner($user)
            ->withName('Test')
            ->build();

        $account = new MoneyAccount(
            Uuid::uuid4()->toString(),
            $company,
            MoneyAccountType::BANK,
            'Main',
            'USD'
        );
        $account->setOpeningBalance('0');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01'));

        $category = new CashflowCategory(Uuid::uuid4()->toString(), $company);
        $category->setName('Sales');

        $counterparty = new Counterparty(
            Uuid::uuid4()->toString(),
            $company,
            (new CounterpartyNameNormalizer())->normalize('Client'),
            CounterpartyType::LEGAL_ENTITY
        );
        $systemPair = $this->persistSystemPair($company);

        $this->em->persist($user);
        $this->em->persist($company);
        $this->em->persist($account);
        $this->em->persist($category);
        $this->em->persist($counterparty);
        $this->em->flush();

        $dto = new CashTransactionDTO();
        $dto->companyId = $company->getId();
        $dto->moneyAccountId = $account->getId();
        $dto->direction = CashDirection::INFLOW;
        $dto->amount = '10';
        $dto->currency = 'USD';
        $dto->occurredAt = new \DateTimeImmutable('2024-01-10');
        $dto->description = 'Test tx';
        $dto->cashflowCategoryId = $category->getId();
        $dto->counterpartyId = $counterparty->getId();
        $dto->importSource = 'telegram';
        $dto->externalId = 'telegram:service:test';
        $dto->dedupeHash = 'telegram:dedupe:test';
        $dto->rawData = ['source' => 'telegram', 'message_id' => 12345];

        $tx = ($this->addTransaction)($dto);

        $this->assertSame('Test tx', $tx->getDescription());
        $this->assertSame($category->getId(), $tx->getCashflowCategory()->getId());
        $this->assertSame($counterparty->getId(), $tx->getCounterparty()->getId());
        $this->assertSame($systemPair['project']->getId(), $tx->getProjectDirection()?->getId());
        $this->assertSame($systemPair['center']->getId(), $tx->getResponsibilityCenterId());
        $this->assertSame('telegram', $tx->getImportSource());
        $this->assertSame('telegram:service:test', $tx->getExternalId());
        $this->assertSame('telegram:dedupe:test', $tx->getDedupeHash());
        $this->assertSame(['source' => 'telegram', 'message_id' => 12345], $tx->getRawData());

        // Повторный импорт той же операции не должен пересоздавать разбивку: ручной
        // разбор пользователя пережил бы иначе ровно один прогон импорта и исчез молча.
        $tx->replaceSplits([
            new CashTransactionSplit($tx, $category, '6', CashTransactionSplitSource::MANUAL),
            new CashTransactionSplit($tx, $this->extraCategory($company), '4', CashTransactionSplitSource::MANUAL),
        ]);
        $this->em->flush();
        $splitIds = array_map(
            static fn (CashTransactionSplit $split): string => $split->getId(),
            $tx->getSplits()->toArray(),
        );

        $repeated = ($this->addTransaction)($dto);

        $this->assertSame($tx->getId(), $repeated->getId(), 'Повторный импорт обязан вернуть ту же операцию.');
        $this->assertCount(2, $repeated->getSplits(), 'Разбивка не должна схлопываться повторным импортом.');
        $this->assertEqualsCanonicalizing(
            $splitIds,
            array_map(
                static fn (CashTransactionSplit $split): string => $split->getId(),
                $repeated->getSplits()->toArray(),
            ),
            'Строки не должны пересоздаваться: это стёрло бы источник и историю.',
        );
    }

    public function testAddWithoutImportFieldsKeepsBackwardCompatibility(): void
    {
        $user = UserBuilder::aUser()
            ->withEmail('compat@example.com')
            ->withPasswordHash('pass')
            ->build();

        $company = CompanyBuilder::aCompany()
            ->withOwner($user)
            ->withName('Compat')
            ->build();

        $account = new MoneyAccount(
            Uuid::uuid4()->toString(),
            $company,
            MoneyAccountType::BANK,
            'Main',
            'USD'
        );
        $account->setOpeningBalance('0');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01'));
        $systemPair = $this->persistSystemPair($company);

        $this->em->persist($user);
        $this->em->persist($company);
        $this->em->persist($account);
        $this->em->flush();

        $dto = new CashTransactionDTO();
        $dto->companyId = $company->getId();
        $dto->moneyAccountId = $account->getId();
        $dto->direction = CashDirection::OUTFLOW;
        $dto->amount = '11.50';
        $dto->currency = 'USD';
        $dto->occurredAt = new \DateTimeImmutable('2024-01-11');
        $dto->description = 'Legacy tx';

        $tx = ($this->addTransaction)($dto);

        $this->assertSame('Legacy tx', $tx->getDescription());
        $this->assertSame($systemPair['project']->getId(), $tx->getProjectDirection()?->getId());
        $this->assertSame($systemPair['center']->getId(), $tx->getResponsibilityCenterId());
        $this->assertNull($tx->getImportSource());
        $this->assertNull($tx->getExternalId());
        $this->assertNull($tx->getDedupeHash());
        $this->assertSame([], $tx->getRawData());
    }

    /**
     * Сервис не полагается на валидацию формы: без суммы вызов в обход формы
     * (фасад, импорт) получает понятную ошибку, а не неинициализированное свойство.
     */
    public function testAddWithoutAmountIsRejectedWithoutPersisting(): void
    {
        $user = UserBuilder::aUser()->withEmail('no-amount@example.com')->withPasswordHash('pass')->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->withName('No amount')->build();
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::BANK, 'Main', 'RUB');
        $account->setOpeningBalance('0');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01'));
        $this->persistSystemPair($company);
        $this->em->persist($user);
        $this->em->persist($company);
        $this->em->persist($account);
        $this->em->flush();

        foreach ([null, ''] as $amount) {
            $dto = new CashTransactionDTO();
            $dto->companyId = (string) $company->getId();
            $dto->moneyAccountId = (string) $account->getId();
            $dto->direction = CashDirection::OUTFLOW;
            $dto->amount = $amount;
            $dto->currency = 'RUB';
            $dto->occurredAt = new \DateTimeImmutable('2024-01-11');

            try {
                ($this->addTransaction)($dto);
                self::fail('Transaction without amount must be rejected.');
            } catch (\DomainException $exception) {
                self::assertSame('Укажите сумму.', $exception->getMessage());
            }
        }

        self::assertCount(0, $this->em->getRepository(\App\Cash\Entity\Transaction\CashTransaction::class)->findBy(['company' => $company]));
    }

    public function testAddPersistsExplicitAllowedResponsibilityPair(): void
    {
        $user = UserBuilder::aUser()
            ->withEmail('explicit-pair@example.com')
            ->withPasswordHash('pass')
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withOwner($user)
            ->withName('Explicit Pair')
            ->build();
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::BANK, 'Main', 'USD');
        $account->setOpeningBalance('0');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01'));
        $customProject = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Продажа компьютеров');
        $customCenter = new FinancialResponsibilityCenter($company->getId(), 'CFO_CUSTOM', 'Краснодар');

        $this->persistSystemPair($company);
        foreach ([$user, $company, $account, $customProject, $customCenter] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->persist(new FinancialResponsibilityCenterProject($company->getId(), $customProject, $customCenter));
        $this->em->flush();

        $dto = new CashTransactionDTO();
        $dto->companyId = $company->getId();
        $dto->moneyAccountId = $account->getId();
        $dto->direction = CashDirection::OUTFLOW;
        $dto->amount = '20';
        $dto->currency = 'USD';
        $dto->occurredAt = new \DateTimeImmutable('2024-01-12');
        $dto->projectDirectionId = $customProject->getId();
        $dto->responsibilityCenterId = $customCenter->getId();

        $tx = ($this->addTransaction)($dto);

        self::assertSame($customProject->getId(), $tx->getProjectDirection()?->getId());
        self::assertSame($customCenter->getId(), $tx->getResponsibilityCenterId());
    }

    public function testAddRejectsPartialResponsibilityPairBeforePersist(): void
    {
        $user = UserBuilder::aUser()
            ->withEmail('partial-pair@example.com')
            ->withPasswordHash('pass')
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withOwner($user)
            ->withName('Partial Pair')
            ->build();
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::BANK, 'Main', 'USD');
        $account->setOpeningBalance('0');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01'));
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Проект');

        $this->persistSystemPair($company);
        foreach ([$user, $company, $account, $project] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $dto = new CashTransactionDTO();
        $dto->companyId = $company->getId();
        $dto->moneyAccountId = $account->getId();
        $dto->direction = CashDirection::OUTFLOW;
        $dto->amount = '20';
        $dto->currency = 'USD';
        $dto->occurredAt = new \DateTimeImmutable('2024-01-12');
        $dto->projectDirectionId = $project->getId();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Укажите проект и ЦФО.');

        ($this->addTransaction)($dto);
    }

    public function testUpdatePreservesUnchangedResponsibilityPair(): void
    {
        $user = UserBuilder::aUser()
            ->withEmail('update-pair@example.com')
            ->withPasswordHash('pass')
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withOwner($user)
            ->withName('Update Pair')
            ->build();
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::BANK, 'Main', 'USD');
        $account->setOpeningBalance('0');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01'));
        $customProject = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Продажа компьютеров');
        $customCenter = new FinancialResponsibilityCenter($company->getId(), 'CFO_UPDATE', 'Ростов');

        $this->persistSystemPair($company);
        foreach ([$user, $company, $account, $customProject, $customCenter] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->persist(new FinancialResponsibilityCenterProject($company->getId(), $customProject, $customCenter));
        $this->em->flush();

        $create = new CashTransactionDTO();
        $create->companyId = $company->getId();
        $create->moneyAccountId = $account->getId();
        $create->direction = CashDirection::OUTFLOW;
        $create->amount = '30';
        $create->currency = 'USD';
        $create->occurredAt = new \DateTimeImmutable('2024-01-13');
        $create->projectDirectionId = $customProject->getId();
        $create->responsibilityCenterId = $customCenter->getId();
        $tx = ($this->addTransaction)($create);

        $update = new CashTransactionDTO();
        $update->moneyAccountId = $account->getId();
        $update->direction = CashDirection::OUTFLOW;
        $update->amount = '31';
        $update->currency = 'USD';
        $update->occurredAt = new \DateTimeImmutable('2024-01-13');
        $update->description = 'Updated only amount';

        ($this->updateTransaction)($tx, $update);

        self::assertSame('31', $tx->getAmount());
        self::assertSame('Updated only amount', $tx->getDescription());
        self::assertSame($customProject->getId(), $tx->getProjectDirection()?->getId());
        self::assertSame($customCenter->getId(), $tx->getResponsibilityCenterId());
    }

    public function testAddRejectsMoneyAccountFromAnotherCompany(): void
    {
        $fixture = $this->tenantSafetyFixture();
        $dto = $this->tenantSafetyDto($fixture['company']->getId(), $fixture['foreignAccount']->getId());

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Счёт не найден.');

        ($this->addTransaction)($dto);
    }

    public function testAddRejectsCounterpartyFromAnotherCompany(): void
    {
        $fixture = $this->tenantSafetyFixture();
        $dto = $this->tenantSafetyDto($fixture['company']->getId(), $fixture['account']->getId());
        $dto->counterpartyId = $fixture['foreignCounterparty']->getId();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Контрагент не найден.');

        ($this->addTransaction)($dto);
    }

    public function testAddRejectsCashflowCategoryFromAnotherCompany(): void
    {
        $fixture = $this->tenantSafetyFixture();
        $dto = $this->tenantSafetyDto($fixture['company']->getId(), $fixture['account']->getId());
        $dto->cashflowCategoryId = $fixture['foreignCategory']->getId();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Категория ДДС не найдена.');

        ($this->addTransaction)($dto);
    }

    public function testUpdateRejectsMoneyAccountFromAnotherCompany(): void
    {
        $fixture = $this->tenantSafetyFixture();
        $create = $this->tenantSafetyDto($fixture['company']->getId(), $fixture['account']->getId());
        $transaction = ($this->addTransaction)($create);

        $update = $this->tenantSafetyDto($fixture['company']->getId(), $fixture['foreignAccount']->getId());
        $update->amount = '15.00';

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Счёт не найден.');

        ($this->updateTransaction)($transaction, $update);
    }

    public function testAddRejectsCurrencyDifferentFromAccountCurrency(): void
    {
        $fixture = $this->tenantSafetyFixture();
        $dto = $this->tenantSafetyDto($fixture['company']->getId(), $fixture['account']->getId());
        $dto->currency = 'EUR';

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Валюта транзакции должна совпадать с валютой счёта.');

        ($this->addTransaction)($dto);
    }

    public function testUpdateChangesAccountAndDerivedCurrencyTogether(): void
    {
        $fixture = $this->tenantSafetyFixture();
        $create = $this->tenantSafetyDto($fixture['company']->getId(), $fixture['account']->getId());
        $transaction = ($this->addTransaction)($create);

        $update = $this->tenantSafetyDto($fixture['company']->getId(), $fixture['eurAccount']->getId());
        $update->currency = 'EUR';
        ($this->updateTransaction)($transaction, $update);

        self::assertSame($fixture['eurAccount']->getId(), $transaction->getMoneyAccount()->getId());
        self::assertSame('EUR', $transaction->getCurrency());
    }

    /**
     * @return array{project: ProjectDirection, center: FinancialResponsibilityCenter}
     */
    private function persistSystemPair(\App\Company\Entity\Company $company): array
    {
        $project = new ProjectDirection(
            Uuid::uuid4()->toString(),
            $company,
            'Общий',
            ProjectDirection::CODE_GENERAL,
        );
        $center = new FinancialResponsibilityCenter(
            $company->getId(),
            FinancialResponsibilityCenter::CODE_GENERAL,
            FinancialResponsibilityCenter::NAME_GENERAL,
        );

        $this->em->persist($project);
        $this->em->persist($center);
        $this->em->persist(new FinancialResponsibilityCenterProject($company->getId(), $project, $center));

        return ['project' => $project, 'center' => $center];
    }

    private function extraCategory(\App\Company\Entity\Company $company): CashflowCategory
    {
        $category = new CashflowCategory(Uuid::uuid4()->toString(), $company);
        $category->setName('Прочее '.substr(Uuid::uuid4()->toString(), 0, 8));
        $this->em->persist($category);
        $this->em->flush();

        return $category;
    }

    /**
     * @return array{
     *     company: \App\Company\Entity\Company,
     *     account: MoneyAccount,
     *     eurAccount: MoneyAccount,
     *     foreignAccount: MoneyAccount,
     *     foreignCounterparty: Counterparty,
     *     foreignCategory: CashflowCategory
     * }
     */
    private function tenantSafetyFixture(): array
    {
        $user = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail('tenant-a-'.Uuid::uuid4().'@example.test')
            ->build();
        $foreignUser = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail('tenant-b-'.Uuid::uuid4().'@example.test')
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($user)
            ->withName('Tenant A '.Uuid::uuid4())
            ->build();
        $foreignCompany = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($foreignUser)
            ->withName('Tenant B '.Uuid::uuid4())
            ->build();
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::BANK, 'Tenant A account', 'USD');
        $eurAccount = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::CASH, 'Tenant A EUR account', 'EUR');
        $foreignAccount = new MoneyAccount(Uuid::uuid4()->toString(), $foreignCompany, MoneyAccountType::BANK, 'Tenant B account', 'USD');
        $foreignCounterparty = new Counterparty(
            Uuid::uuid4()->toString(),
            $foreignCompany,
            (new CounterpartyNameNormalizer())->normalize('Foreign counterparty'),
            CounterpartyType::LEGAL_ENTITY,
        );
        $foreignCategory = new CashflowCategory(Uuid::uuid4()->toString(), $foreignCompany);
        $foreignCategory->setName('Foreign category');
        $this->persistSystemPair($company);

        foreach ([$user, $foreignUser, $company, $foreignCompany, $account, $eurAccount, $foreignAccount, $foreignCounterparty, $foreignCategory] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return [
            'company' => $company,
            'account' => $account,
            'eurAccount' => $eurAccount,
            'foreignAccount' => $foreignAccount,
            'foreignCounterparty' => $foreignCounterparty,
            'foreignCategory' => $foreignCategory,
        ];
    }

    private function tenantSafetyDto(string $companyId, string $accountId): CashTransactionDTO
    {
        $dto = new CashTransactionDTO();
        $dto->companyId = $companyId;
        $dto->moneyAccountId = $accountId;
        $dto->direction = CashDirection::OUTFLOW;
        $dto->amount = '10.00';
        $dto->currency = 'USD';
        $dto->occurredAt = new \DateTimeImmutable('2024-01-15');

        return $dto;
    }
}
