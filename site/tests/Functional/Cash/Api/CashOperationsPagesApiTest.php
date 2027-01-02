<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Message\EnqueueCashAutoRuleRun;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Db\DbReset;
use App\Tests\Support\Kernel\WebTestCaseBase;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * JSON API вкладок «История», «Удалённые» и «Авто-правило применено» раздела «Операции ДДС».
 */
final class CashOperationsPagesApiTest extends WebTestCaseBase
{
    private const RUNS = '/api/cash/auto-rule-runs';

    /** Предпросмотр сам задаёт REPEATABLE READ, поэтому общей транзакции теста у него быть не может. */
    private bool $committed = false;

    protected function tearDown(): void
    {
        if ($this->committed) {
            (new DbReset())->reset($this->em());
        }
        parent::tearDown();
    }

    public function testAuditShowsOwnTransactionsWithAuthorNewestFirst(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9401);
        [, $foreign] = $this->seedCompany(9402);
        $id = Uuid::uuid7()->toString();
        $companyId = (string) $company->getId();
        $diff = ['description' => ['Было', 'Стало'], 'updatedAt' => [null, null]];
        foreach ([
            new AuditLog($companyId, CashTransaction::class, $id, AuditLogAction::CREATE, null, null, new \DateTimeImmutable('2026-12-01 10:00:00')),
            new AuditLog($companyId, CashTransaction::class, $id, AuditLogAction::UPDATE, $diff, $owner->getId(), new \DateTimeImmutable('2026-12-02 11:30:15')),
            new AuditLog($companyId, CashTransactionAutoRule::class, $id, AuditLogAction::DELETE),
            new AuditLog((string) $foreign->getId(), CashTransaction::class, Uuid::uuid7()->toString(), AuditLogAction::CREATE),
        ] as $log) {
            $this->em()->persist($log);
        }
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->request('GET', '/api/cash/transactions/audit');

        self::assertResponseIsSuccessful();
        $body = $this->decode($client);
        self::assertSame([2, 1, 50], [$body['total'], $body['page'], $body['limit']]);
        self::assertSame(['UPDATE', 'CREATE'], array_column($body['items'], 'action'));
        self::assertSame([$id, $id], array_column($body['items'], 'transaction_id'));
        self::assertSame([$owner->getEmail(), null], array_column($body['items'], 'actor'));
        self::assertSame($diff, $body['items'][0]['diff']);
        self::assertNull($body['items'][1]['diff']);
        self::assertNull($body['items'][1]['operation']);
        self::assertStringStartsWith('2026-12-02T11:30:15', $body['items'][0]['created_at']);

        $client->request('GET', '/api/cash/transactions/audit?page=2');
        self::assertSame([[], 2], [$this->decode($client)['items'], $this->decode($client)['total']]);
        $client->request('GET', '/api/cash/transactions/audit?page=0');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation_failed', $this->decode($client)['error']['code']);
    }

    public function testAuditCombinesPeriodAuthorActionAndSearchAcrossDeletedTransactions(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9461);
        [$other, $foreign, $foreignAccount] = $this->seedCompany(9462);
        $party = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Север')->build();
        $this->em()->persist($party);
        $tx = $this->tx($company, $account)->setCounterparty($party)->setDescription('Платёж за аренду');
        $tx->markDeleted(null);
        $this->tx($foreign, $foreignAccount);
        $this->em()->flush();
        $date = new \DateTimeImmutable('2026-12-01 23:59:59');
        $this->em()->persist(new AuditLog((string) $company->getId(), CashTransaction::class, (string) $tx->getId(), AuditLogAction::UPDATE, null, $owner->getId(), $date));
        $this->em()->persist(new AuditLog((string) $foreign->getId(), CashTransaction::class, (string) $tx->getId(), AuditLogAction::UPDATE, null, $other->getId(), $date));
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $url = '/api/cash/transactions/audit?';
        $filter = 'from=2026-12-01&to=2026-12-01&action=UPDATE&actor='.$owner->getId();
        foreach (['Север', 'аренду', '1 000,00', '−1 000,00 ₽'] as $term) {
            $client->request('GET', $url.$filter.'&q='.rawurlencode($term));
            self::assertResponseIsSuccessful();
            $data = $this->decode($client);
            self::assertSame(1, $data['total']);
            self::assertSame([$owner->getId()], array_column($data['actors'], 'id'));
            self::assertSame('Север', $data['items'][0]['operation']['label']);
            self::assertSame('-1000.00', $data['items'][0]['operation']['amount']);
        }
        foreach ([$filter.'&q=100', 'actor=system&action=UPDATE', 'from=2026-12-02&action=UPDATE', 'action=DELETE'] as $query) {
            $client->request('GET', $url.$query);
            self::assertSame(0, $this->decode($client)['total']);
        }
        $client->request('GET', $url.'actor='.$other->getId());
        self::assertResponseStatusCodeSame(404);
        foreach (['from=', 'to=', 'from=2026-02-31', 'from=2026-02-01&to=2026-01-01', 'action=oops', 'actor=invalid'] as $query) {
            $client->request('GET', $url.$query);
            self::assertResponseStatusCodeSame(422);
        }
    }

    /** Форма `diff`, которую разбирает auditChanges.ts: сущность в журнале — `{}`, из API приходит как `[]`. */
    public function testAuditKeepsShapeOfRelationChanges(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9416);
        $this->em()->persist(new AuditLog((string) $company->getId(), CashTransaction::class, Uuid::uuid7()->toString(), AuditLogAction::UPDATE, ['moneyAccount' => [null, $account]]));
        $this->em()->flush();
        $this->em()->clear();
        $this->login($client, $owner, $company);

        $client->request('GET', '/api/cash/transactions/audit');

        self::assertSame(['moneyAccount' => [null, []]], $this->decode($client)['items'][0]['diff']);
    }

    public function testDeletedShowsOwnDeletedRowsAndTransferLegs(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9403);
        [, $foreign, $foreignAccount] = $this->seedCompany(9404);
        $this->tx($company, $account);
        $this->tx($foreign, $foreignAccount)->markDeleted(null);
        $category = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Аренда')->build();
        $this->em()->persist($category);
        $counterparty = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Арендодатель')->build();
        $this->em()->persist($counterparty);
        $deleted = $this->tx($company, $account)->setCounterparty($counterparty)->setDescription('Оплата офиса');
        $deleted->replaceSplits([new CashTransactionSplit($deleted, $category, '1000.00', CashTransactionSplitSource::MANUAL)]);
        $deleted->markDeleted((string) $owner->getId());
        $this->em()->persist(new AuditLog((string) $company->getId(), CashTransaction::class, (string) $deleted->getId(), AuditLogAction::SOFT_DELETE, null, $owner->getId()));
        $source = $this->tx($company, $account, transfer: true);
        $cash = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->withName('Касса')->build();
        $this->em()->persist($cash);
        $target = $this->tx($company, $cash, CashDirection::INFLOW, transfer: true);
        $transfer = new CashTransfer(Uuid::uuid7()->toString(), $company, $source, $target, 'transfer-9403');
        $source->markDeleted(null);
        $target->markDeleted(null);
        $this->em()->persist($transfer);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->request('GET', '/api/cash/transactions/deleted');

        self::assertResponseIsSuccessful();
        $body = $this->decode($client);
        self::assertSame(3, $body['total']);
        $rows = array_column($body['items'], null, 'id');
        $row = $rows[(string) $deleted->getId()];
        self::assertSame($owner->getEmail(), $row['deleted_by']);
        self::assertNull($rows[(string) $source->getId()]['deleted_by']);
        self::assertSame('1000.00', $row['amount']);
        self::assertSame('OUTFLOW', $row['direction']);
        self::assertSame($account->getName(), $row['account']);
        self::assertSame(['Аренда'], $row['categories']);
        self::assertSame('Арендодатель', $row['counterparty']);
        self::assertSame('Оплата офиса', $row['description']);
        self::assertNull($row['transfer_id']);
        self::assertNotNull($row['deleted_at']);
        self::assertSame((string) $transfer->getId(), $rows[(string) $source->getId()]['transfer_id']);
        self::assertSame((string) $transfer->getId(), $rows[(string) $target->getId()]['transfer_id']);
    }

    public function testDeletedQueryCountDoesNotDependOnRows(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9405);
        $this->tx($company, $account)->markDeleted(null);
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $count = function () use ($client): int {
            $client->enableProfiler();
            $client->request('GET', '/api/cash/transactions/deleted');
            self::assertResponseIsSuccessful();
            $collector = $client->getProfile() ? $client->getProfile()->getCollector('db') : null;
            self::assertInstanceOf(\Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector::class, $collector);

            return $collector->getQueryCount();
        };
        $count(); // Первый запрос прогревает кэши контейнера и сеанса.
        $one = $count();
        $company = $this->em()->find(Company::class, $company->getId());
        self::assertInstanceOf(Company::class, $company);
        for ($i = 0; $i < 5; ++$i) {
            $own = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->withName('Счёт '.$i)->build();
            $this->em()->persist($own);
            $counterparty = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->build();
            $category = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Статья '.$i)->build();
            $this->em()->persist($counterparty);
            $this->em()->persist($category);
            $tx = $this->tx($company, $own)->setCounterparty($counterparty);
            $tx->replaceSplits([new CashTransactionSplit($tx, $category, '1000.00', CashTransactionSplitSource::MANUAL)]);
            $tx->markDeleted(null);
        }
        $this->em()->flush();

        self::assertSame($one, $count());
        self::assertCount(6, $this->decode($client)['items']);
    }

    #[SkipDatabaseRollback]
    public function testRunIsPreviewedThenConfirmedOnlyByItsAuthor(): void
    {
        $this->committed = true;
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9406);
        $tx = $this->seedMatchingRule($company, $account);
        $colleague = $this->member($company, 9407, 'write');
        [$stranger, $foreign] = $this->seedCompany(9408);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $this->call($client, 'POST', self::RUNS, $this->filter());
        self::assertResponseStatusCodeSame(201);
        $runId = $this->decode($client)['id'];
        self::assertTrue(Uuid::isValid($runId));
        self::assertSame([], $this->sent($client));

        $client->request('GET', self::RUNS.'/'.$runId);
        self::assertResponseIsSuccessful();
        $run = $this->decode($client);
        self::assertNull($run['confirmed_at']);
        self::assertTrue($run['can_confirm']);
        self::assertSame(1, $run['pending']);
        self::assertSame(['from' => $this->filter()['from'], 'to' => $this->filter()['to'], 'mode' => 'safe', 'accounts' => [], 'rules' => []], $run['filter']);
        self::assertSame([['currency' => 'RUB', 'direction' => 'OUTFLOW', 'count' => 1, 'amount' => '1000.00']], $run['totals']);
        self::assertSame([['reason' => 'first_assignment', 'count' => 1]], $run['reasons']);
        self::assertSame([['reason' => 'first_assignment', 'currency' => 'RUB', 'direction' => 'OUTFLOW', 'count' => 1, 'amount' => '1000.00']], $run['totals_by_reason']);
        self::assertSame(1, $run['total']);
        $item = $run['items'][0];
        self::assertSame((string) $tx->getId(), $item['transaction_id']);
        self::assertSame('to_apply', $item['result']);
        self::assertSame([['field' => 'cashflowCategory', 'before' => null, 'after' => 'Хостинг', 'rule' => 'HOSTKEY', 'revision' => 1]], $item['changes']);

        $client->request('GET', self::RUNS);
        self::assertSame(['items' => []], $this->decode($client), 'Неподтверждённый предпросмотр в «Последние запуски» не попадает.');

        // Чужой предпросмотр: коллеге и другой компании — 404, подтвердить нельзя.
        $this->login($client, $colleague, $company);
        $client->request('GET', self::RUNS.'/'.$runId);
        self::assertResponseStatusCodeSame(404);
        $this->call($client, 'POST', self::RUNS.'/'.$runId.'/confirm', ['confirm_replace' => false]);
        self::assertResponseStatusCodeSame(422);
        $this->login($client, $stranger, $foreign);
        $client->request('GET', self::RUNS.'/'.$runId);
        self::assertResponseStatusCodeSame(404);
        $this->call($client, 'POST', self::RUNS.'/'.$runId.'/confirm', ['confirm_replace' => false]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->sent($client));

        $this->login($client, $owner, $company);
        $this->call($client, 'POST', self::RUNS.'/'.$runId.'/confirm', ['confirm_replace' => false]);
        self::assertResponseStatusCodeSame(204);
        $sent = $this->sent($client);
        self::assertCount(1, $sent);
        self::assertSame([(string) $company->getId(), $runId], [$sent[0]->companyId, $sent[0]->runId]);
        $this->call($client, 'POST', self::RUNS.'/'.$runId.'/confirm', ['confirm_replace' => false]);
        self::assertResponseStatusCodeSame(204, 'Повтор отправляет ожидающие операции того же запуска.');

        // Подтверждённый запуск видит вся компания, но отправляет повторно только автор.
        $this->login($client, $colleague, $company);
        $client->request('GET', self::RUNS);
        self::assertSame([$runId], array_column($this->decode($client)['items'], 'id'));
        $client->request('GET', self::RUNS.'/'.$runId);
        self::assertResponseIsSuccessful();
        $shown = $this->decode($client);
        self::assertNotNull($shown['confirmed_at']);
        self::assertFalse($shown['can_confirm']);
        self::assertSame([['status' => 'pending', 'count' => 1]], $shown['counts']);
        self::assertSame('pending', $shown['items'][0]['result']);
    }

    #[SkipDatabaseRollback]
    public function testRunRejectsInvalidSelection(): void
    {
        $this->committed = true;
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9409);
        [, , $foreignAccount] = $this->seedCompany(9410);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        foreach ([
            [['from' => '2026-13-01'], 'validation_failed'],
            [['from' => '2026-12-31', 'to' => '2026-12-01'], 'validation_failed'],
            [['from' => '2024-01-01', 'to' => '2026-12-01'], 'validation_failed'],
            [['mode' => 'force'], 'validation_failed'],
            [['accounts' => null], 'validation_failed'],
            [['accounts' => ['не-uuid']], 'validation_failed'],
            [['accounts' => [(string) $foreignAccount->getId()]], 'domain_rule_violated'],
            [['rules' => [Uuid::uuid7()->toString()]], 'domain_rule_violated'],
        ] as [$change, $code]) {
            $this->call($client, 'POST', self::RUNS, array_replace($this->filter(), $change));
            self::assertResponseStatusCodeSame(422, json_encode($change, \JSON_THROW_ON_ERROR));
            self::assertSame($code, $this->decode($client)['error']['code']);
        }
        // Пустой список — «все»: пропущенное поле не должно молча расширять выборку.
        foreach (['accounts', 'rules'] as $field) {
            $this->call($client, 'POST', self::RUNS, array_diff_key($this->filter(), [$field => true]));
            self::assertResponseStatusCodeSame(422, $field);
            self::assertSame('validation_failed', $this->decode($client)['error']['code']);
        }
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_auto_rule_run WHERE company_id = ?', [$company->getId()]));
        $client->request('GET', self::RUNS.'/'.Uuid::uuid7()->toString());
        self::assertResponseStatusCodeSame(404);
    }

    #[SkipDatabaseRollback]
    public function testReplacementNeedsExplicitConsent(): void
    {
        $this->committed = true;
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9411);
        $this->seedMatchingRule($company, $account);
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $this->call($client, 'POST', self::RUNS, array_replace($this->filter(), ['mode' => 'replace_auto_assigned']));
        $runId = $this->decode($client)['id'];

        $this->call($client, 'POST', self::RUNS.'/'.$runId.'/confirm', ['confirm_replace' => false]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Подтвердите замену автоматически назначенных значений.', $this->decode($client)['error']['message']);
        self::assertSame([], $this->sent($client));

        $this->call($client, 'POST', self::RUNS.'/'.$runId.'/confirm', ['confirm_replace' => true]);
        self::assertResponseStatusCodeSame(204);
        self::assertCount(1, $this->sent($client));
    }

    #[SkipDatabaseRollback]
    public function testQueueFailureLeavesRunUnconfirmed(): void
    {
        $this->committed = true;
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9412);
        $this->seedMatchingRule($company, $account);
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $this->call($client, 'POST', self::RUNS, $this->filter());
        $runId = $this->decode($client)['id'];
        $token = $this->csrfToken($client, 'cash_api');
        $client->disableReboot();
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new TransportException('redis://secret unavailable'));
        $connection = $client->getContainer()->get('doctrine.dbal.default_connection');
        $client->getContainer()->set(
            \App\Cash\Application\AutoRule\EnqueueCashAutoRulesAction::class,
            new \App\Cash\Application\AutoRule\EnqueueCashAutoRulesAction($bus, $connection, new \App\Cash\Infrastructure\Query\CashAutoRuleRunStore($connection)),
        );

        $client->request('POST', self::RUNS.'/'.$runId.'/confirm', server: ['HTTP_X_CSRF_TOKEN' => $token, 'CONTENT_TYPE' => 'application/json'], content: '{"confirm_replace":false}');

        self::assertResponseStatusCodeSame(503);
        self::assertSame(
            ['code' => 'auto_rule_run_dispatch_failed', 'message' => 'Не удалось отправить запуск в очередь. Повторите отправку.'],
            $this->decode($client)['error'],
        );
        self::assertNull($connection->fetchOne('SELECT confirmed_at FROM cash_auto_rule_run WHERE id = ?', [$runId]));
    }

    public function testReaderSeesPagesButCannotStartRun(): void
    {
        $client = static::createClient();
        [, $company] = $this->seedCompany(9413);
        $reader = $this->member($company, 9414, 'read');
        $outsider = $this->member($company, 9415, 'none');
        $this->em()->flush();
        $urls = ['/api/cash/transactions/audit', '/api/cash/transactions/deleted', self::RUNS];

        $this->login($client, $reader, $company);
        foreach ($urls as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }
        $this->call($client, 'POST', self::RUNS, $this->filter());
        self::assertResponseStatusCodeSame(403);
        $this->call($client, 'POST', self::RUNS.'/'.Uuid::uuid7()->toString().'/confirm', ['confirm_replace' => false]);
        self::assertResponseStatusCodeSame(403);

        $this->login($client, $outsider, $company);
        foreach ($urls as $url) {
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    /** @return array{from: string, to: string, mode: string, accounts: list<string>, rules: list<string>} */
    private function filter(): array
    {
        return ['from' => (new \DateTimeImmutable('today -30 days'))->format('Y-m-d'), 'to' => (new \DateTimeImmutable('today'))->format('Y-m-d'), 'mode' => 'safe', 'accounts' => [], 'rules' => []];
    }

    private function seedMatchingRule(Company $company, MoneyAccount $account): CashTransaction
    {
        $category = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Хостинг')->build();
        $this->em()->persist($category);
        $this->em()->persist(new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category));

        return $this->tx($company, $account);
    }

    /** @return list<EnqueueCashAutoRuleRun> Без сообщений, которые рождает само сохранение операций. */
    private function sent(KernelBrowser $client): array
    {
        $transport = $client->getContainer()->get('messenger.transport.async_pipeline');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $messages = array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent());

        return array_values(array_filter($messages, static fn (object $message): bool => $message instanceof EnqueueCashAutoRuleRun));
    }

    /** @return array{0: User, 1: Company, 2: MoneyAccount} */
    private function seedCompany(int $index): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->build();
        foreach ([$owner, $company, $account] as $entity) {
            $this->em()->persist($entity);
        }

        return [$owner, $company, $account];
    }

    private function member(Company $company, int $index, string $finance): User
    {
        $user = UserBuilder::aUser()->withIndex($index)->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Роль '.$index, ['finance' => $finance], $company);
        $member = CompanyMemberBuilder::aMember()->withId(Uuid::uuid7()->toString())->withCompany($company)->withUser($user)->withAccessRole($role)->build();
        foreach ([$user, $role, $member] as $entity) {
            $this->em()->persist($entity);
        }

        return $user;
    }

    private function tx(Company $company, MoneyAccount $account, CashDirection $direction = CashDirection::OUTFLOW, bool $transfer = false): CashTransaction
    {
        $builder = CashTransactionBuilder::aCashTransaction()
            ->withId(Uuid::uuid7()->toString())
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->withAmount('1000.00')
            ->withDirection($direction)
            ->withOccurredAt(new \DateTimeImmutable('today -3 days'));
        $tx = ($transfer ? $builder->asTransfer() : $builder)->build();
        $this->em()->persist($tx);

        return $tx;
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }

    /** @param array<string, mixed> $json */
    private function call(KernelBrowser $client, string $method, string $url, array $json): void
    {
        $client->request($method, $url, server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api'), 'CONTENT_TYPE' => 'application/json'], content: json_encode($json, \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function decode(KernelBrowser $client): array
    {
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
