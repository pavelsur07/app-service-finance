<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Facade\CashFacade;
use App\Cash\Infrastructure\Query\CashCategorizationQuery;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Finance\Entity\Document;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Cash\ControlStatement;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class CashAssignmentBatchApiTest extends WebTestCaseBase
{
    private KernelBrowser $client;
    private ControlStatement $statement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->statement = $this->statement(9701);
        $this->login($this->statement);
    }

    public function testPlanConfirmRepeatAndUndo(): void
    {
        $before = $this->money();
        $untouched = $this->row('01');
        $plan = $this->plan('ads', ['03', '04']);
        self::assertSame([['currency' => 'RUB', 'direction' => 'OUTFLOW', 'count' => 2, 'amount' => '25000.00']], $plan['totals']);
        self::assertSame([null, null], [$this->row('03')['category'], $this->row('04')['category']], 'План ничего не меняет.');

        $body = ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03', '04'])];
        $batch = $this->post($plan['id'].'/confirm', $body);
        self::assertSame([2, 'Реклама', false], [$batch['count'], $batch['category']['name'], $batch['undone']]);
        self::assertSame([$this->category('ads'), 'manual'], [$this->row('03')['category'], strtolower((string) $this->row('03')['source'])]);
        $audit = $this->auditCount();

        // Двойной клик: тот же результат, ни одной новой записи.
        self::assertSame($batch, $this->post($plan['id'].'/confirm', $body));
        self::assertSame($audit, $this->auditCount());
        $this->post($plan['id'].'/confirm', ['key' => $body['key'], 'ids' => $this->ids(['03'])], 409);

        self::assertTrue($this->post($plan['id'].'/undo')['undone']);
        self::assertTrue($this->post($plan['id'].'/undo')['undone']);
        self::assertSame([null, null], [$this->row('03')['category'], $this->row('03')['source']]);
        self::assertSame($untouched, $this->row('01'));
        self::assertSame($before, $this->money(), 'Дата, счёт, сумма, направление и текст не меняются.');
        self::assertSame($audit + 2, $this->auditCount(), 'Отмена дописывает историю.');

        // Разнести снова можно только новым планом.
        $this->post($plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $body['ids']], 409);
        $again = $this->plan('ads', ['03', '04']);
        self::assertSame(2, $this->post($again['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $body['ids']])['count']);
    }

    public function testChangedRowRollsBackTheWholeBatch(): void
    {
        $plan = $this->plan('ads', ['03', '04', '05']);
        $this->sql('UPDATE cash_transaction SET description = ? WHERE id = ?', ['Исправлено коллегой', $this->statement->id('04')]);

        $error = $this->post($plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03', '04', '05'])], 409)['error'];

        self::assertSame(['cash_assignment_conflict', [$this->statement->id('04') => 'Операция изменилась.']], [$error['code'], $error['fields']]);
        self::assertNull($this->row('03')['category']);
        // Спорную строку можно исключить и подтвердить оставшиеся.
        self::assertSame(2, $this->post($plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03', '05'])])['count']);
        self::assertNull($this->row('04')['category']);
    }

    #[DataProvider('laterChanges')]
    public function testAnyLaterChangeStopsConfirmAndUndo(string $sql, string $reason): void
    {
        $id = $this->statement->id('04');
        $change = fn () => $this->sql($sql, array_fill(0, substr_count($sql, '?'), $id));
        $plan = $this->plan('ads', ['03', '04']);
        $this->em()->getConnection()->executeStatement('SAVEPOINT preview');
        $change();
        $body = ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03', '04'])];
        self::assertSame([$id => $reason], $this->post($plan['id'].'/confirm', $body, 409)['error']['fields']);
        self::assertNull($this->row('03')['category']);

        $this->em()->getConnection()->executeStatement('ROLLBACK TO SAVEPOINT preview');
        $this->em()->clear();
        self::assertSame(2, $this->post($plan['id'].'/confirm', $body)['count']);
        $change();
        self::assertSame([$id => $reason], $this->post($plan['id'].'/undo', [], 409)['error']['fields']);
        self::assertSame($this->category('ads'), $this->row('03')['category']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function laterChanges(): iterable
    {
        yield 'сумма' => ['UPDATE cash_transaction SET amount = amount + 1 WHERE id = ?', 'Операция изменилась.'];
        yield 'дата' => ['UPDATE cash_transaction SET occurred_at = occurred_at - INTERVAL \'1 day\' WHERE id = ?', 'Операция изменилась.'];
        yield 'контрагент' => ['UPDATE cash_transaction SET counterparty_id = NULL WHERE id = ?', 'Операция изменилась.'];
        yield 'удаление' => ['UPDATE cash_transaction SET deleted_at = now() WHERE id = ?', 'Операция удалена.'];
        yield 'документ ОПиУ' => ["INSERT INTO documents (id, company_id, cash_transaction_id, date, type, status) SELECT gen_random_uuid(), company_id, id, occurred_at, 'OTHER', 'ACTIVE' FROM cash_transaction WHERE id = ?", 'По операции есть документ ОПиУ. Сначала проверьте его.'];
    }

    public function testPlanExcludesUnavailableRowsWithReasons(): void
    {
        $this->sql('UPDATE cash_transaction SET occurred_at = CURRENT_DATE - 1 WHERE id = ?', [$this->statement->id('07')]);
        $this->sql('UPDATE cash_transaction SET deleted_at = now() WHERE id = ?', [$this->statement->id('09')]);
        $this->lockBefore('CURRENT_DATE');

        $plan = $this->plan('ads', ['01', '03', '07', '08', '09']);

        self::assertEqualsCanonicalizing([[$this->statement->id('01'), 'assigned'], [$this->statement->id('07'), 'locked'], [$this->statement->id('09'), 'deleted']],
            array_map(static fn (array $row): array => [$row['id'], $row['reason']], $plan['excluded']));
        $items = array_column($plan['items'], 'reversal', 'id');
        self::assertSame([false, true], [$items[$this->statement->id('03')], $items[$this->statement->id('08')]], 'Сторно допустимо, но отмечено.');
        // Подтвердить исключённую строку нельзя.
        $this->post($plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03', '07'])], 409);
    }

    public function testPeriodClosedAfterPreviewStopsConfirmAndUndo(): void
    {
        $plan = $this->plan('ads', ['03']);
        $this->lockBefore('CURRENT_DATE + 1');
        $error = $this->post($plan['id'].'/confirm', $body = ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03'])], 409)['error'];
        self::assertSame(['Период закрыт.'], array_values($error['fields']));

        $this->lockBefore('CURRENT_DATE');
        $this->post($plan['id'].'/confirm', $body);
        $this->lockBefore('CURRENT_DATE + 1');
        $error = $this->post($plan['id'].'/undo', [], 409)['error'];
        self::assertSame(['Период закрыт.'], array_values($error['fields']));
        self::assertSame($this->category('ads'), $this->row('03')['category']);
    }

    public function testUndoStopsOnLaterChangeAndOnlyTheLastBatchCanBeUndone(): void
    {
        $first = $this->confirmed('ads', ['03', '04']);
        $second = $this->confirmed('cloud', ['05']);
        $this->post($first.'/undo', [], 409);
        $this->sql('UPDATE cash_transaction SET description = ? WHERE id = ?', ['Уточнено', $this->statement->id('05')]);

        self::assertSame([$this->statement->id('05') => 'Операция изменилась.'], $this->post($second.'/undo', [], 409)['error']['fields']);
        self::assertSame($this->category('cloud'), $this->row('05')['category']);
    }

    public function testUndoReturnsTheUnallocatedCategoryWithItsSource(): void
    {
        $rest = new CashflowCategory(Uuid::uuid4()->toString(), $this->statement->company);
        $rest->setName('Нераспределено')->setSystemCode(CashflowCategory::SYSTEM_UNALLOCATED);
        $this->em()->persist($rest);
        $tx = $this->statement->operation('09');
        $tx->setCashflowCategory($rest);
        $tx->replaceSplits([new CashTransactionSplit($tx, $rest, $tx->getAmount(), CashTransactionSplitSource::AUTO)]);
        $this->em()->flush();
        $before = $this->row('09');

        $this->post($this->confirmed('rent', ['09']).'/undo');

        self::assertSame($before, $this->row('09'));
    }

    public function testForeignRowRejectsTheWholeRequestWithoutDetails(): void
    {
        $foreign = $this->statement(9702);
        $this->login($this->statement);
        $body = ['category_id' => $this->category('ads'), 'ids' => [$this->statement->id('03'), $foreign->id('03')]];

        $error = $this->post('', $body, 422)['error'];

        self::assertStringNotContainsString($foreign->id('03'), json_encode($error, \JSON_THROW_ON_ERROR));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_assignment_batch'));
        $this->post('', ['category_id' => (string) $foreign->categories['ads']->getId(), 'ids' => [$this->statement->id('03')]], 422);

        // План открыт в старой вкладке, компания уже другая.
        $plan = $this->plan('ads', ['03']);
        $this->login($foreign);
        $this->post($plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03'])], 404);
        self::assertNull($this->row('03')['category']);
    }

    public function testLimitAndCategoryRules(): void
    {
        $ids = array_map(static fn (): string => Uuid::uuid4()->toString(), range(1, 501));
        self::assertStringContainsString('не больше 500', json_encode($this->post('', ['category_id' => $this->category('ads'), 'ids' => $ids], 422), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));

        $plan = $this->plan('ads', ['03']);
        $parent = $this->em()->find(CashflowCategory::class, $this->category('ads'));
        self::assertNotNull($parent);
        $child = new CashflowCategory(Uuid::uuid4()->toString(), $parent->getCompany());
        $child->setName('Контекст')->setParent($parent);
        $this->em()->persist($child);
        $this->em()->flush();
        // Статья стала родительской после просмотра.
        $this->post($plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03'])], 422);
        $this->post('', ['category_id' => $this->category('ads'), 'ids' => $this->ids(['03'])], 422);
        self::assertNull($this->row('03')['category']);
    }

    public function testDocumentAndRefundLinkAfterAssignmentStopUndo(): void
    {
        $company = (string) $this->statement->company->getId();
        $batch = $this->confirmed('ads', ['03', '04']);
        $document = Uuid::uuid4()->toString();
        $tx = $this->em()->find(CashTransaction::class, $this->statement->id('03'));
        self::assertNotNull($tx);
        $entity = (new Document($document, $tx->getCompany()))->setDate($tx->getOccurredAt())->setCashTransaction($tx);
        $this->em()->persist($entity);
        $this->em()->flush();
        $fields = $this->post($batch.'/undo', [], 409)['error']['fields'];
        self::assertSame([$this->statement->id('03') => 'По операции есть документ ОПиУ. Сначала проверьте его.'], $fields);

        $this->sql('DELETE FROM documents WHERE id = ?', [$document]);
        $this->sql('INSERT INTO cash_refund (company_id, original_id, refund_id) VALUES (?, ?, ?)', [$company, $this->statement->id('04'), $this->statement->id('08')]);
        self::assertSame([$this->statement->id('04') => 'У операции появилась новая связь.'], $this->post($batch.'/undo', [], 409)['error']['fields']);

        $this->sql('DELETE FROM cash_refund WHERE company_id = ?', [$company]);
        self::assertTrue($this->post($batch.'/undo')['undone']);
    }

    public function testReaderSeesTheQueueButCannotAssign(): void
    {
        $company = $this->em()->find(Company::class, $this->statement->company->getId());
        self::assertNotNull($company);
        $writer = UserBuilder::aUser()->withIndex(9790)->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Финансист', ['finance' => 'write'], $company);
        foreach ([$writer, $role, CompanyMemberBuilder::aMember()->withCompany($company)->withUser($writer)->withAccessRole($role)->build()] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->client->loginUser($writer);
        $plan = $this->plan('ads', ['03']);

        // Право записи отозвано после предпросмотра.
        $this->sql("UPDATE company_role SET permissions = '{\"finance\": \"read\"}' WHERE id = ?", [$role->getId()]);

        $this->post($plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03'])], 403);
        self::assertNull($this->row('03')['category']);
        $this->client->request('GET', '/api/cash/assignment-queue');
        self::assertResponseIsSuccessful();
    }

    public function testSecondPartialRefundIsANewLink(): void
    {
        $company = (string) $this->statement->company->getId();
        $link = 'INSERT INTO cash_refund (company_id, original_id, refund_id) VALUES (?, ?, ?)';
        $this->sql($link, [$company, $this->statement->id('04'), $this->statement->id('08')]);
        $batch = $this->confirmed('ads', ['04']);
        $this->sql($link, [$company, $this->statement->id('04'), $this->statement->id('02')]);
        self::assertSame(['У операции появилась новая связь.'], array_values($this->post($batch.'/undo', [], 409)['error']['fields']));

        // Связь, которая была до назначения, отмене не мешает.
        $this->sql('DELETE FROM cash_refund WHERE refund_id = ?', [$this->statement->id('02')]);
        self::assertTrue($this->post($batch.'/undo')['undone']);
    }

    public function testRefundMovedToAnotherOriginalStopsUndo(): void
    {
        $company = (string) $this->statement->company->getId();
        $this->sql('INSERT INTO cash_refund (company_id, original_id, refund_id) VALUES (?, ?, ?)', [$company, $this->statement->id('04'), $this->statement->id('08')]);
        $batch = $this->confirmed('bank', ['08']);
        $this->sql('UPDATE cash_refund SET original_id = ? WHERE refund_id = ?', [$this->statement->id('02'), $this->statement->id('08')]);

        self::assertSame(['У операции появилась новая связь.'], array_values($this->post($batch.'/undo', [], 409)['error']['fields']));
    }

    public function testSecondDealPaymentStopsUndo(): void
    {
        $this->dealPayment('08');
        $batch = $this->confirmed('bank', ['08']);
        $second = $this->dealPayment('08');
        self::assertSame(['У операции появилась новая связь.'], array_values($this->post($batch.'/undo', [], 409)['error']['fields']));

        // Связь, которая была до назначения, отмене не мешает.
        $this->sql('DELETE FROM deal_payments WHERE id = ?', [$second]);
        self::assertTrue($this->post($batch.'/undo')['undone']);
    }

    public function testSameCategoryAssignedAgainByColleagueStopsUndo(): void
    {
        $batch = $this->confirmed('ads', ['03']);
        $tx = $this->em()->find(CashTransaction::class, $this->statement->id('03'));
        self::assertNotNull($tx);
        $category = $tx->getCashflowCategory();
        self::assertNotNull($category);
        $tx->setCashflowCategory(null)->clearSplits();
        $this->em()->flush();
        $tx->setCashflowCategory($category);
        $tx->replaceSplits([new CashTransactionSplit($tx, $category, $tx->getAmount(), CashTransactionSplitSource::MANUAL)]);
        $this->em()->flush();

        self::assertSame(['Операция изменилась.'], array_values($this->post($batch.'/undo', [], 409)['error']['fields']));
        self::assertSame($this->category('ads'), $this->row('03')['category'], 'Чужое решение не отменяется.');
    }

    public function testCategoryDirectionChangedAfterPreviewStopsConfirm(): void
    {
        $plan = $this->plan('ads', ['03']);
        $this->sql("UPDATE cashflow_categories SET operation_type = 'INFLOW' WHERE id = ?", [$this->category('ads')]);
        $this->post($plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03'])], 409);
        self::assertNull($this->row('03')['category']);
    }

    public function testUndoneRowIsNotReassignedByAi(): void
    {
        self::assertSame(3, $this->autoApplicable());
        $batch = $this->confirmed('ads', ['03', '04']);
        self::assertSame(1, $this->autoApplicable(), 'Назначенное человеком ИИ не трогает.');
        $this->post($batch.'/undo');
        self::assertSame(1, $this->autoApplicable(), 'Отменённое человеком тоже.');
    }

    public function testLastBatchSurvivesPageReload(): void
    {
        $last = function (): mixed {
            $this->client->request('GET', '/api/cash/assignment-batches/last');
            self::assertResponseIsSuccessful();

            return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['batch'];
        };
        self::assertNull($last());
        $batch = $this->confirmed('ads', ['03', '04']);
        self::assertSame([$batch, 2, false], [$last()['id'], $last()['count'], $last()['undone']]);
        // Экран сверяет компанию: её могли сменить в соседней вкладке.
        self::assertSame((string) $this->statement->company->getId(), $last()['company_id']);
    }

    public function testExpiredSessionNeedsNewTokenAndKeepsOneAssignment(): void
    {
        $plan = $this->plan('ads', ['03', '04']);
        $url = '/api/cash/assignment-batches/'.$plan['id'].'/confirm';
        $body = json_encode(['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03', '04'])], \JSON_THROW_ON_ERROR);
        $old = $this->csrfToken($this->client, 'cash_api');
        $send = function (string $token) use ($url, $body): int {
            $this->client->request('POST', $url, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], content: $body);

            return $this->client->getResponse()->getStatusCode();
        };

        $this->client->getCookieJar()->clear();
        self::assertSame(302, $send($old), 'Без входа — на страницу входа.');
        $this->login($this->statement);
        self::assertSame(403, $send($old), 'Токен прошлой сессии не подходит.');
        self::assertSame(403, $send(''));
        self::assertNull($this->row('03')['category']);

        $token = $this->csrfToken($this->client, 'cash_api');
        self::assertSame(200, $send($token));
        $audit = $this->auditCount();
        // Ответ потерян, сессия истекла, пользователь вошёл снова и повторил команду.
        $this->client->getCookieJar()->clear();
        $this->login($this->statement);
        self::assertSame(200, $send($this->csrfToken($this->client, 'cash_api')));
        self::assertSame($audit, $this->auditCount());
    }

    public function testCompanySwitchedAfterPreviewStopsConfirm(): void
    {
        $plan = $this->plan('ads', ['03']);
        $body = ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids(['03'])];
        $owner = $this->em()->getReference(User::class, $this->statement->owner->getId()) ?? throw new \LogicException('Нет пользователя.');
        $second = CompanyBuilder::aCompany()->withIndex(9702)->withOwner($owner)->build();
        $this->em()->persist($second);
        $this->em()->flush();

        $this->setClientSessionValue($this->client, 'active_company_id', $second->getId());
        $this->post($plan['id'].'/confirm', $body, 404);
        self::assertNull($this->row('03')['category']);

        $this->setClientSessionValue($this->client, 'active_company_id', $this->statement->company->getId());
        self::assertSame(1, $this->post($plan['id'].'/confirm', $body)['count']);
    }

    public function testKeyBelongsToOnePlan(): void
    {
        $key = Uuid::uuid7()->toString();
        $first = $this->plan('ads', ['03']);
        $second = $this->plan('ads', ['04']);
        $this->post($first['id'].'/confirm', ['key' => $key, 'ids' => $this->ids(['03'])]);
        $this->post($second['id'].'/confirm', ['key' => $key, 'ids' => $this->ids(['04'])], 409);
        self::assertNull($this->row('04')['category']);
    }

    private function dealPayment(string $line): string
    {
        [$deal, $payment, $company] = [Uuid::uuid4()->toString(), Uuid::uuid4()->toString(), (string) $this->statement->company->getId()];
        $this->sql("INSERT INTO deals (id, company_id, number, type, channel, recognized_at, created_at, updated_at) VALUES (?, ?, ?, 'sale', 'other', CURRENT_DATE, now(), now())", [$deal, $company, substr($deal, 0, 8)]);
        $this->sql('INSERT INTO deal_payments (id, company_id, deal_id, cash_id, actor_id, paid_at, gross, advance_vat, settlement_id, item_id) VALUES (?, ?, ?, ?, ?, CURRENT_DATE, 100, 0, ?, ?)', [
            $payment, $company, $deal, $this->statement->id($line), Uuid::uuid4()->toString(), Uuid::uuid4()->toString(), Uuid::uuid4()->toString(),
        ]);

        return $payment;
    }

    private function autoApplicable(): int
    {
        return \count(static::getContainer()->get(CashCategorizationQuery::class)->findAutoApplicable((string) $this->statement->company->getId(), 0.9, 100));
    }

    /** @param list<string> $lines */
    private function confirmed(string $category, array $lines): string
    {
        $plan = $this->plan($category, $lines);

        return $this->post($plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $this->ids($lines)])['id'];
    }

    /**
     * @param list<string> $lines
     *
     * @return array<string, mixed>
     */
    private function plan(string $category, array $lines): array
    {
        return $this->post('', ['category_id' => $this->category($category), 'ids' => $this->ids($lines)]);
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function ids(array $lines): array
    {
        return array_map($this->statement->id(...), $lines);
    }

    private function category(string $code): string
    {
        return (string) $this->statement->categories[$code]->getId();
    }

    /** @return array{category: string|null, source: string|null} */
    private function row(string $line): array
    {
        /** @var array{category: string|null, source: string|null} $row */
        $row = $this->em()->getConnection()->fetchAssociative(
            'SELECT t.cashflow_category_id AS category, s.source FROM cash_transaction t LEFT JOIN cash_transaction_split s ON s.cash_transaction_id = t.id AND s.cashflow_category_id = t.cashflow_category_id WHERE t.id = ?',
            [$this->statement->id($line)],
        );

        return $row;
    }

    private function money(): string
    {
        return (string) $this->em()->getConnection()->fetchOne(
            "SELECT md5(string_agg(concat_ws('|', id, occurred_at, money_account_id, currency, amount, direction, description, vat_amount), ',' ORDER BY id)) || (SELECT md5(string_agg(concat_ws('|', date, opening_balance, inflow, outflow, closing_balance), ',' ORDER BY date)) FROM money_account_daily_balance b WHERE b.company_id = t.company_id) FROM cash_transaction t WHERE company_id = ? GROUP BY company_id",
            [$this->statement->company->getId()],
        );
    }

    private function auditCount(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE company_id = ?', [$this->statement->company->getId()]);
    }

    private function lockBefore(string $date): void
    {
        $this->sql('UPDATE companies SET finance_lock_before = '.$date.' WHERE id = ?', [$this->statement->company->getId()]);
    }

    /** @param list<mixed> $params */
    private function sql(string $sql, array $params): void
    {
        $this->em()->getConnection()->executeStatement($sql, $params);
        $this->em()->clear();
    }

    private function statement(int $index): ControlStatement
    {
        $statement = ControlStatement::seed($this->em(), static::getContainer()->get(CashFacade::class), $index);
        $statement->import();
        $statement->classify();

        return $statement;
    }

    private function login(ControlStatement $statement): void
    {
        $this->client->loginUser($statement->owner);
        $this->setClientSessionValue($this->client, 'active_company_id', $statement->company->getId());
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(string $path, array $body = [], int $status = 200): array
    {
        $token = $this->csrfToken($this->client, 'cash_api');
        $this->client->request('POST', '/api/cash/assignment-batches'.('' === $path ? '' : '/'.$path), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], content: json_encode($body, \JSON_THROW_ON_ERROR));
        self::assertSame($status, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
