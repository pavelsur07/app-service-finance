<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Review;

use App\Billing\Facade\BillingFacadeInterface;
use App\Cash\Application\AiCategorization\RequestCashAiCategorizationAction;
use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\DTO\CashCategoryReviewRow;
use App\Cash\Application\Review\CloseCashCategoryReviewAction;
use App\Cash\Application\Service\AiCategorization\CashCategorizationBatchPayload;
use App\Cash\Application\Service\AiCategorization\CashCategorizationPayloadMapper;
use App\Cash\Application\Service\AiCategorization\CashCategorizationResultConsumer;
use App\Cash\Application\Service\AiCategorization\CashCategoryAiCheckGate;
use App\Cash\Application\Service\AiCategorization\CashCategoryAiCheckResultConsumer;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Review\CashCategoryReviewReason as Reason;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Exception\CashCategoryReviewStateException;
use App\Cash\Infrastructure\Query\CashCategorizationQuery;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Message\RequestCashCategoryAiCheckMessage;
use App\Cash\MessageHandler\RequestCashCategoryAiCheckHandler;
use App\Cash\Repository\Review\CashCategoryAiCheckRepository;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Company\Entity\User;
use App\ServiceGateway\Application\DTO\AiCompanyBudget;
use App\ServiceGateway\Application\DTO\AiTaskResult;
use App\ServiceGateway\Enum\AiResultStatus;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use App\Tests\Builders\Cash\CashCategoryAiCheckBuilder;
use App\Tests\Builders\Cash\CashCategoryReviewItemBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;

/**
 * ИИ-перепроверка статей месяца: слепой запрос, ответ, повтор, доступность.
 */
final class CashCategoryAiCheckTest extends IntegrationTestCase
{
    private User $user;
    private Company $company;
    private MoneyAccount $account;
    private CashflowCategory $rent;
    private CashflowCategory $phone;
    private Counterparty $landlord;
    private MockClock $clock;
    /** @var list<array{taskId: string, payload: array<string, mixed>, userId: ?string}> */
    private array $requests = [];
    private ?\Closure $whilePreparing = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = UserBuilder::aUser()->withEmail('ai-check@example.com')->build();
        $this->company = CompanyBuilder::aCompany()->withOwner($this->user)->withName('AiCheck')->build();
        $this->account = new MoneyAccount(Uuid::uuid4()->toString(), $this->company, MoneyAccountType::BANK, 'Main', 'RUB');
        $this->account->setOpeningBalance('0');
        $this->account->setOpeningBalanceDate(new \DateTimeImmutable('2025-01-01'));
        $this->rent = $this->category('Аренда');
        $this->phone = $this->category('Связь');
        $this->landlord = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid4()->toString())->withCompany($this->company)->withName('Арендодатель')->withInn(null)->build();
        foreach ([$this->user, $this->company, $this->account, $this->rent, $this->phone, $this->landlord] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->clock = new MockClock();
    }

    public function testRequestIsBlind(): void
    {
        $month = $this->month()->start;
        // Решение прошлых месяцев — законный пример и история.
        $this->tx($this->phone, $month->modify('-20 days'));
        $first = $this->tx($this->rent);
        $second = $this->tx($this->rent);

        $this->handle();

        self::assertCount(1, $this->requests);
        self::assertSame((string) $this->user->getId(), $this->requests[0]['userId']);
        $payload = $this->requests[0]['payload'];
        self::assertIsArray($payload['operations']);
        self::assertEqualsCanonicalizing([$first, $second], array_column($payload['operations'], 'id'));
        // Текущей статьи проверяемых операций нет ни в примерах, ни в истории.
        self::assertSame([$this->phone->getId()], array_column($payload['examples'], 'category_id'));
        foreach ($payload['operations'] as $operation) {
            self::assertSame([$this->phone->getId()], array_column($operation['history'], 'category_id'));
            self::assertEqualsCanonicalizing(['id', 'direction', 'amount', 'currency', 'date', 'description', 'counterparty', 'history'], array_keys($operation));
        }
    }

    public function testOnlyUncheckedCategorizedOperationsOfTheMonthAreSent(): void
    {
        $expected = $this->tx($this->rent);
        $this->tx(null);
        $this->tx($this->rent, $this->month()->next());
        $reviewed = $this->tx($this->rent);
        $this->em->persist(CashCategoryReviewItemBuilder::anItem()->forCompanyId($this->companyId())->forTransactionId($reviewed)->corrected((string) $this->rent->getId())->build());
        $deleted = $this->tx($this->rent);
        $this->em->flush();
        $this->connection->executeStatement('UPDATE cash_transaction SET deleted_at = now() WHERE id = ?', [$deleted]);
        $multi = $this->tx($this->rent);
        $this->connection->executeStatement('INSERT INTO cash_transaction_split (id, cash_transaction_id, company_id, cashflow_category_id, amount, source) SELECT gen_random_uuid(), cash_transaction_id, company_id, ?, 1, source FROM cash_transaction_split WHERE cash_transaction_id = ?', [$this->phone->getId(), $multi]);

        $this->handle();

        self::assertSame([$expected], $this->sent());
    }

    public function testSameOperationIsNotPaidTwice(): void
    {
        $tx = $this->tx($this->rent);
        $this->handle();
        // Повтор сообщения, пока ответа нет.
        $this->handle();
        self::assertSame([$tx], $this->sent());

        $this->answer($tx, $this->rent);
        $new = $this->tx($this->rent);
        $this->handle();
        self::assertSame([$tx, $new], $this->sent());

        // Статью сменили после ответа — прежний ответ не о ней.
        $this->answer($new, $this->rent);
        $this->connection->executeStatement('UPDATE cash_transaction SET cashflow_category_id = ? WHERE id = ?', [$this->phone->getId(), $tx]);
        $this->em->clear();
        $this->handle();
        self::assertSame([$tx, $new, $tx], $this->sent());
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT count(*) FROM cash_category_ai_check WHERE company_id = ?', [$this->companyId()]));
    }

    public function testRequestWithoutAnswerIsRepeatedAfterADay(): void
    {
        $tx = $this->tx($this->rent);
        $this->handle();
        $lost = $this->requests[0]['taskId'];
        $this->clock->modify('+25 hours');
        $this->handle();

        self::assertSame([$tx, $tx], $this->sent());
        // Ответ потерянной задачи чужой: операция ждёт новую.
        $this->consume($this->aiResult($lost, [['operation_id' => $tx, 'category_id' => $this->phone->getId(), 'confidence' => 0.9]]));
        self::assertNull($this->rows()[$tx]->aiCategoryName);
    }

    public function testDisagreementGoesToQueueAndDoesNotChangeCategory(): void
    {
        $disputed = $this->tx($this->rent);
        $agreed = $this->tx($this->rent);
        // Старая подсказка спорила со статьёй; свежий ответ согласен — спора больше нет.
        $this->connection->insert('cash_category_suggestion', [
            'id' => Uuid::uuid7()->toString(), 'company_id' => $this->companyId(), 'transaction_id' => $agreed, 'task_id' => Uuid::uuid4()->toString(),
            'status' => 'suggested', 'category_id' => $this->phone->getId(), 'confidence' => '0.9100', 'verdict' => 'accepted',
            'requested_at' => (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'),
        ]);
        self::assertContains(Reason::AI_DISAGREEMENT, $this->rows()[$agreed]->reasons);
        $this->handle();

        $this->consume($this->aiResult($this->requests[0]['taskId'], [
            ['operation_id' => $disputed, 'category_id' => $this->phone->getId(), 'confidence' => 0.87],
            ['operation_id' => $agreed, 'category_id' => $this->rent->getId(), 'confidence' => 0.95],
        ]));

        $rows = $this->rows();
        self::assertContains(Reason::AI_DISAGREEMENT, $rows[$disputed]->reasons);
        self::assertSame('Связь', $rows[$disputed]->aiCategoryName);
        self::assertSame(87, $rows[$disputed]->aiConfidencePercent);
        self::assertSame($this->rent->getId(), $rows[$disputed]->categoryId);
        self::assertNotContains(Reason::AI_DISAGREEMENT, $rows[$agreed]->reasons);
        $stats = $this->reviewQuery()->aiCheckStats($this->companyId(), $this->month());
        self::assertSame([2, 1], [$stats->checked, $stats->disagreed]);
    }

    public function testForeignCompanyResultChangesNothing(): void
    {
        $tx = $this->tx($this->rent);
        $this->handle();

        $this->consume($this->aiResult($this->requests[0]['taskId'], [['operation_id' => $tx, 'category_id' => $this->phone->getId(), 'confidence' => 0.9]], Uuid::uuid4()->toString()));

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM cash_category_ai_check WHERE answered_at IS NULL'));
    }

    public function testSuggestionsIgnoreCheckAnswer(): void
    {
        $tx = $this->tx($this->rent);
        $this->handle();

        // Импорт вызывает всех потребителей этого task_type: подсказки чужой ответ не трогают.
        self::getContainer()->get(CashCategorizationResultConsumer::class)->consume($this->aiResult($this->requests[0]['taskId'], [['operation_id' => $tx, 'category_id' => $this->phone->getId(), 'confidence' => 0.99]]));
        $this->em->flush();

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM cash_category_suggestion'));
        self::assertSame($this->rent->getId(), $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$tx]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM cash_category_ai_check WHERE answered_at IS NULL'));
    }

    public function testParallelPressSendsOnce(): void
    {
        $tx = $this->tx($this->rent);
        $other = $this->tx($this->rent);
        // Второе нажатие записало запрос, пока первое собирало пачки.
        $this->whilePreparing = function () use ($other): void {
            $this->connection->insert('cash_category_ai_check', [
                'transaction_id' => $other, 'company_id' => $this->companyId(), 'task_id' => Uuid::uuid4()->toString(), 'checked_category_id' => $this->rent->getId(),
                'requested_by_user_id' => $this->user->getId(), 'requested_at' => $this->clock->now()->format('Y-m-d H:i:s'),
            ]);
        };

        $this->handle();

        self::assertSame([], $this->sent());
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM cash_category_ai_check WHERE transaction_id = ?', [$tx]));
    }

    public function testAnswerReceivedWhilePreparingIsNotPaidAgain(): void
    {
        $tx = $this->tx($this->rent);
        // Первое нажатие успело и отправить, и получить ответ, пока второе собирало пачки.
        $this->whilePreparing = function () use ($tx): void {
            $this->connection->insert('cash_category_ai_check', [
                'transaction_id' => $tx, 'company_id' => $this->companyId(), 'task_id' => Uuid::uuid4()->toString(), 'checked_category_id' => $this->rent->getId(),
                'requested_by_user_id' => $this->user->getId(), 'requested_at' => $this->clock->now()->format('Y-m-d H:i:s'),
                'answered_at' => $this->clock->now()->format('Y-m-d H:i:s'), 'ai_category_id' => $this->rent->getId(), 'confidence' => '0.9000',
            ]);
        };

        $this->handle();

        self::assertSame([], $this->sent());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM cash_category_ai_check WHERE answered_at IS NOT NULL'));
    }

    public function testMonthClosedWhilePreparingIsNotSent(): void
    {
        $this->tx($this->rent);
        $this->whilePreparing = fn () => $this->closeMonth();

        $this->handle();

        self::assertSame([], $this->sent());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM cash_category_ai_check'));
    }

    public function testMonthIsNotClosedUntilAnswer(): void
    {
        $tx = $this->tx($this->rent);
        $check = CashCategoryAiCheckBuilder::aCheck()->forCompanyId($this->companyId())->forTransactionId($tx)->requestedAt(new \DateTimeImmutable())->build();
        $this->em->persist($check);
        $this->em->flush();

        $this->expectException(CashCategoryReviewStateException::class);
        $this->expectExceptionMessage('ИИ ещё');
        self::getContainer()->get(CloseCashCategoryReviewAction::class)($this->companyId(), Uuid::uuid7()->toString(), $this->month(), (string) $this->user->getId());
    }

    public function testForeignCompanyOperationsAreNotSent(): void
    {
        $this->tx($this->rent);

        self::assertSame([], (new CashCategorizationQuery($this->connection))->findAiCheckCandidates(Uuid::uuid4()->toString(), $this->month()->start, $this->month()->next(), $this->clock->now(), 100));
    }

    public function testFailedTaskCanBeRequestedAgain(): void
    {
        $tx = $this->tx($this->rent);
        $this->handle();
        $this->consume($this->aiResult($this->requests[0]['taskId'], null));

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM cash_category_ai_check'));
        $this->handle();
        self::assertSame([$tx, $tx], $this->sent());
    }

    public function testClosedMonthIsNotSent(): void
    {
        $this->tx($this->rent);
        $this->closeMonth();

        $this->handle();

        self::assertSame([], $this->sent());
    }

    /** @return iterable<string, array{bool, bool, float, bool, ?string}> */
    public static function gates(): iterable
    {
        yield 'доступна' => [true, true, 0.0, false, null];
        yield 'не в тарифе' => [false, true, 0.0, false, 'тариф'];
        yield 'ИИ не подключён' => [true, false, 0.0, false, 'не подключён'];
        yield 'лимит исчерпан' => [true, true, 500.0, false, 'лимит'];
        yield 'ждём ответа' => [true, true, 0.0, true, 'прошлый запрос'];
    }

    #[DataProvider('gates')]
    public function testGate(bool $feature, bool $enabled, float $spent, bool $waiting, ?string $refusal): void
    {
        $tx = $this->tx($this->rent);
        if ($waiting) {
            $this->em->persist(CashCategoryAiCheckBuilder::aCheck()->forCompanyId($this->companyId())->forTransactionId($tx)->requestedAt($this->clock->now())->build());
            $this->em->flush();
        }

        $actual = $this->gate($feature, $enabled, $spent)->refusal($this->companyId());

        null === $refusal ? self::assertNull($actual) : self::assertStringContainsString($refusal, (string) $actual);
        $this->handle($feature, $enabled, $spent);
        self::assertCount(null === $refusal ? 1 : 0, $this->requests);
    }

    private function closeMonth(): void
    {
        $this->connection->insert('cash_category_review', [
            'id' => Uuid::uuid7()->toString(), 'company_id' => $this->companyId(),
            'period_from' => $this->month()->start->format('Y-m-d H:i:s'), 'period_to' => $this->month()->end()->format('Y-m-d H:i:s'),
            'closed_at' => $this->clock->now()->format('Y-m-d H:i:s'), 'closed_by_user_id' => $this->user->getId(), 'materiality_source' => 'top',
            'checked_count' => 0, 'corrected_count' => 0, 'self_checked_count' => 0,
        ]);
    }

    private function handle(bool $feature = true, bool $enabled = true, float $spent = 0.0): void
    {
        $query = new CashCategorizationQuery($this->connection);
        $mapper = new CashCategorizationPayloadMapper();
        $handler = new RequestCashCategoryAiCheckHandler(
            $this->gate($feature, $enabled, $spent),
            $query,
            $this->reviewQuery(),
            self::getContainer()->get(CashCategoryAiCheckRepository::class),
            $mapper,
            new CashCategorizationBatchPayload($query, $mapper),
            $this->ai($enabled, $spent),
            $this->em,
            $this->clock,
            new NullLogger(),
        );
        $handler(new RequestCashCategoryAiCheckMessage($this->companyId(), $this->month()->key(), (string) $this->user->getId()));
    }

    private function gate(bool $feature, bool $enabled, float $spent): CashCategoryAiCheckGate
    {
        $billing = $this->createStub(BillingFacadeInterface::class);
        $billing->method('hasFeature')->willReturn($feature);

        return new CashCategoryAiCheckGate($billing, $this->ai($enabled, $spent), self::getContainer()->get(CashCategoryAiCheckRepository::class), $this->clock);
    }

    private function ai(bool $enabled, float $spent): AiTaskFacadeInterface
    {
        $ai = $this->createStub(AiTaskFacadeInterface::class);
        $ai->method('isEnabledForCompany')->willReturn($enabled);
        $ai->method('budgetFor')->willReturn(new AiCompanyBudget(500.0, $spent, 5000.0, $spent, 90));
        $ai->method('taskIdFor')->willReturnCallback(function (string $companyId, string $type, string $key): string {
            null === $this->whilePreparing || ($this->whilePreparing)();

            return Uuid::uuid5(Uuid::NAMESPACE_OID, $key)->toString();
        });
        $ai->method('requestTask')->willReturnCallback(function (string $companyId, string $type, array $payload, string $key, ?string $userId = null): string {
            $taskId = Uuid::uuid5(Uuid::NAMESPACE_OID, $key)->toString();
            $this->requests[] = ['taskId' => $taskId, 'payload' => $payload, 'userId' => $userId];

            return $taskId;
        });

        return $ai;
    }

    private function answer(string $txId, CashflowCategory $category): void
    {
        $last = end($this->requests);
        self::assertIsArray($last);
        $this->consume($this->aiResult($last['taskId'], [['operation_id' => $txId, 'category_id' => $category->getId(), 'confidence' => 0.9]]));
    }

    private function consume(AiTaskResult $result): void
    {
        $consumer = new CashCategoryAiCheckResultConsumer(
            self::getContainer()->get(CashCategoryAiCheckRepository::class),
            new CashCategorizationQuery($this->connection),
            $this->em,
            $this->clock,
            new NullLogger(),
        );
        self::assertTrue($consumer->supports($result->taskType));
        $consumer->consume($result);
        $this->em->flush();
    }

    /** @param list<array<string, mixed>>|null $items */
    private function aiResult(string $taskId, ?array $items, ?string $companyId = null): AiTaskResult
    {
        return new AiTaskResult(
            taskId: $taskId,
            taskType: RequestCashAiCategorizationAction::TASK_TYPE,
            companyId: $companyId ?? $this->companyId(),
            status: null === $items ? AiResultStatus::FAILED : AiResultStatus::ACCEPTED,
            output: null === $items ? null : ['items' => $items],
            checks: [],
            confidence: 0.9,
            traceId: 'trace',
            models: ['model'],
            promptVersion: RequestCashAiCategorizationAction::PROMPT_VERSION,
            inputTokens: 1,
            outputTokens: 1,
            errorCode: null === $items ? 'boom' : null,
            completedAt: new \DateTimeImmutable(),
        );
    }

    /** @return list<string> */
    private function sent(): array
    {
        $ids = [];
        foreach ($this->requests as $request) {
            self::assertIsArray($request['payload']['operations']);
            $ids = [...$ids, ...array_column($request['payload']['operations'], 'id')];
        }

        return $ids;
    }

    /** @return array<string, CashCategoryReviewRow> */
    private function rows(): array
    {
        $rows = [];
        foreach ($this->reviewQuery()->rows($this->companyId(), $this->month(), $this->reviewQuery()->materiality($this->companyId(), new \DateTimeImmutable())) as $row) {
            $rows[$row->transactionId] = $row;
        }

        return $rows;
    }

    private function reviewQuery(): CashCategoryReviewQuery
    {
        return new CashCategoryReviewQuery($this->connection);
    }

    private function tx(?CashflowCategory $category, ?\DateTimeImmutable $occurredAt = null): string
    {
        $company = $this->em->getReference(Company::class, $this->companyId());
        $account = $this->em->getReference(MoneyAccount::class, $this->account->getId());
        self::assertNotNull($company);
        self::assertNotNull($account);
        $tx = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid4()->toString())
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->withDirection(CashDirection::OUTFLOW)->withAmount('1500.00')
            ->withCashflowCategory(null === $category ? null : $this->em->getReference(CashflowCategory::class, $category->getId()))
            ->withOccurredAt($occurredAt ?? $this->month()->start->modify('+14 days'))
            ->build();
        $tx->setDescription('Оплата по договору');
        $tx->setCounterparty($this->em->getReference(Counterparty::class, $this->landlord->getId()));
        if (null !== $category && $tx->getSplits()->isEmpty()) {
            self::getContainer()->get(\App\Cash\Application\Service\Transaction\CashTransactionSplitSynchronizer::class)->sync($tx, CashTransactionSplitSource::MANUAL);
        }
        $this->em->persist($tx);
        $this->em->flush();

        return (string) $tx->getId();
    }

    private function category(string $name): CashflowCategory
    {
        $category = new CashflowCategory(Uuid::uuid4()->toString(), $this->company);
        $category->setName($name);
        $category->setOperationType(PaymentPlanType::OUTFLOW);

        return $category;
    }

    private function month(): CashCategoryReviewMonth
    {
        return CashCategoryReviewMonth::choices(new \DateTimeImmutable())[0];
    }

    private function companyId(): string
    {
        return (string) $this->company->getId();
    }
}
