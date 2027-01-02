<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Balance\Application\SeedBalanceStructureAction;
use App\Balance\Entity\BalanceOperation;
use App\Balance\Entity\BalanceOperationLine;
use App\Balance\Enum\BalanceCategoryType;
use App\Balance\Enum\BalanceDirection;
use App\Balance\Enum\BalanceOperationKind;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Tests\Builders\Balance\BalanceAccessGrantBuilder;
use App\Tests\Builders\Balance\BalanceAccountBuilder;
use App\Tests\Builders\Balance\BalanceAuditEventBuilder;
use App\Tests\Builders\Balance\BalanceCategoryBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class BalanceLedgerUiTest extends WebTestCaseBase
{
    public function testJourneyFromSetupToReopenedPeriodHistory(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset,$passive] = $this->accounts($companyId);
        $lines = [[$asset, 'increase', '10.00'], [$passive, 'increase', '10.00']];
        $this->postDocument($client, 'opening', '2026-08-01', $lines);
        $this->postDocument($client, 'operation', '2026-08-02', $lines);
        $url = '/api/balance/accounts/'.$asset.'/target';
        $snapshot = $this->api($client, $url.'?date=2026-08-03');
        self::assertSame('2000', $snapshot['balance']);
        $headers = $this->screenHeaders($client, 'periods');
        $client->jsonRequest('POST', $url, ['date' => '2026-08-03', 'target' => '3000', 'post' => true, 'reason' => 'Пересчёт', 'requestKey' => Uuid::uuid7()->toString(), 'journalVersion' => $snapshot['journalVersion'], 'lines' => [['accountId' => $passive, 'direction' => 'increase', 'amount' => '1000']]], $headers);
        self::assertResponseIsSuccessful();
        $document = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('3000', $this->api($client, $url.'?date=2026-08-03')['balance']);
        foreach (['close' => [], 'reopen' => ['reason' => 'Дополнение']] as $action => $params) {
            $client->jsonRequest('POST', '/api/balance/periods/2026-08-01/'.$action, $params, $headers);
            self::assertResponseIsSuccessful();
        }
        $db = $this->em()->getConnection();
        $period = $db->fetchOne('SELECT id FROM balance_periods WHERE company_id=?', [$companyId]);
        $events = $this->api($client, '/api/balance/history/period/'.$period)['items'];
        self::assertSame(['Открытие периода', 'Закрытие периода'], array_column($events, 'action'));
        self::assertContains('Баланс сходится', array_column($events[1]['changes'], 'label'));
        $history = $this->api($client, '/api/balance/history/operation/'.$document['id']);
        self::assertSame(['Проведение', 'Расчёт корректировки', 'Создание черновика'], array_column($history['items'], 'action'));
        self::assertStringNotContainsString($asset, serialize($history));
        foreach ($db->fetchAllAssociative("SELECT DISTINCT object_type,object_id FROM balance_audit_events WHERE company_id=? AND object_type IN ('article','account','book','operation')", [$companyId]) as $subject) {
            $page = $this->api($client, '/api/balance/history/'.$subject['object_type'].'/'.$subject['object_id']);
            self::assertNotEmpty($page['items']);
            self::assertNotNull($page['object']['href']);
        }
    }

    public function testTargetSplitAcrossSidesWithoutFractionAndDateGuards(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        $db = $this->em()->getConnection();
        $db->update('balance_books', ['currency' => 'JPY'], ['company_id' => $companyId]);
        [$asset,$passive] = $this->accounts($companyId);
        $article = $db->fetchOne('SELECT article_id FROM balance_accounts WHERE company_id=? AND id=?', [$companyId, $asset]);
        $other = BalanceAccountBuilder::aBalanceAccount()->withCompanyId($companyId)->withArticleId($article)->withCode('OTHER')->withName('Касса')->build();
        $this->em()->persist($other);
        $this->em()->flush();
        $cash = $other->getId();
        $this->postDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '10'], [$cash, 'increase', '20'], [$passive, 'increase', '30']]);
        $url = '/api/balance/accounts/'.strtoupper($asset).'/target';
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->documentProps($client)['csrfToken']];
        $version = $this->api($client, $url.'?date=2026-08-02')['journalVersion'];
        $body = ['requestKey' => Uuid::uuid7()->toString(), 'date' => '2026-08-02', 'target' => '17', 'reason' => 'Исправление', 'journalVersion' => $version, 'post' => true, 'lines' => [['accountId' => $cash, 'direction' => 'decrease', 'amount' => '3'], ['accountId' => $passive, 'direction' => 'increase', 'amount' => '4']]];
        $client->jsonRequest('POST', $url, $body, $headers);
        self::assertResponseIsSuccessful();
        foreach ([$asset => '17', $cash => '17', $passive => '34'] as $id => $expected) {
            self::assertSame($expected, $this->api($client, '/api/balance/accounts/'.$id.'/target?date=2026-08-02')['balance']);
        }
        $client->jsonRequest('POST', '/api/balance/periods/2026-08-01/close', [], $headers);
        self::assertResponseIsSuccessful();
        $body['journalVersion'] = $this->api($client, $url.'?date=2026-09-01')['journalVersion'];
        $body['requestKey'] = Uuid::uuid7()->toString();
        foreach (['2026-07-31', '2026-08-12', '2099-01-01'] as $date) {
            foreach (['GET', 'POST'] as $method) {
                $body['date'] = $date;
                $client->jsonRequest($method, $url.'?date='.$date, $body, $headers);
                self::assertResponseStatusCodeSame(422);
                self::assertArrayHasKey('date', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['error']['fields']);
            }
        }
    }

    public function testTargetRequiresBothPermissionsAndRejectsForeignAccount(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset,$passive] = $this->accounts($companyId);
        $this->postDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '10.00'], [$passive, 'increase', '10.00']]);
        $url = '/api/balance/accounts/'.$asset.'/target';
        $snapshot = $this->api($client, $url.'?date=2026-08-02');
        $otherCompany = Uuid::uuid7()->toString();
        $article = BalanceCategoryBuilder::aBalanceCategory()->withIndex(9)->withCompanyId($otherCompany)->build();
        $other = BalanceAccountBuilder::aBalanceAccount()->withCompanyId($otherCompany)->withArticleId($article->getId())->build();
        $this->em()->persist($article);
        $this->em()->persist($other);
        $this->em()->flush();
        $foreign = $other->getId();
        $client->request('GET', '/api/balance/accounts/'.$foreign.'/target');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/balance/accounts/'.$foreign.'/target');
        self::assertResponseStatusCodeSame(404);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->documentProps($client)['csrfToken']];
        $body = ['requestKey' => Uuid::uuid7()->toString(), 'date' => '2026-08-02', 'target' => '500', 'reason' => 'Исправление', 'journalVersion' => $snapshot['journalVersion'], 'post' => true, 'lines' => [['accountId' => $foreign, 'direction' => 'decrease', 'amount' => '500']]];
        $client->jsonRequest('POST', $url, $body, $headers);
        self::assertResponseStatusCodeSame(404);
        $body['lines'][0]['accountId'] = $passive;
        $client->jsonRequest('POST', $url, $body, $headers);
        self::assertResponseIsSuccessful();
        self::assertSame('500', $this->api($client, $url.'?date=2026-08-02')['balance']);
        $body['requestKey'] = Uuid::uuid7()->toString();
        $client->jsonRequest('POST', $url, $body, $headers);
        self::assertResponseStatusCodeSame(409);
        $company = $this->em()->find(Company::class, $companyId);
        $user = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('prepare-target@example.test')->build();
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Финансы', ['finance' => 'write'], $company);
        self::assertInstanceOf(Company::class, $company);
        $member = CompanyMemberBuilder::aMember()->withCompany($company)->withUser($user)->withAccessRole($role)->build();
        foreach ([$user, $role, $member] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->em()->getConnection()->insert('balance_access_grants', ['id' => Uuid::uuid7()->toString(), 'company_id' => $companyId, 'user_id' => $user->getId(), 'can_prepare' => true]);
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $companyId);
        $client->request('GET', '/balance/accounts/'.$asset.'/target');
        self::assertResponseIsSuccessful();
        $props = json_decode((string) $client->getCrawler()->filter('[data-island="balance-target"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertFalse($props['canPost']);
        foreach ($props['accounts'] as $choice) {
            self::assertNotEmpty($choice['articlePath']);
            self::assertSame($choice['article'], $choice['articlePath'][array_key_last($choice['articlePath'])]['name']);
        }
        $client->jsonRequest('POST', $url, $body, ['HTTP_X_CSRF_TOKEN' => $props['csrfToken']]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testPeriodCheckAndClosingWithDraft(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $lines = [[$asset, 'increase', '100.00'], [$passive, 'increase', '100.00']];
        $this->postDocument($client, 'opening', '2026-08-01', $lines);
        $this->saveDocument($client, 'operation', '2026-08-02', $lines);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->documentProps($client)['csrfToken']];
        $url = '/api/balance/periods';
        self::assertSame('2026-08-01', $this->api($client, $url)['next']);
        $result = $this->api($client, $url.'/check');
        self::assertSame(1, $result['drafts']);
        self::assertSame('10000', $result['asset']);
        self::assertSame(['completed' => true, 'equal' => true, 'states' => true], $result['checks']);
        $client->jsonRequest('POST', $url.'/2026-08-01/close', [], $headers);
        self::assertResponseIsSuccessful();
        $event = $this->em()->getConnection()->fetchOne("SELECT changes FROM balance_audit_events WHERE company_id=? AND action='closed'", [$companyId]);
        $changes = json_decode((string) $event, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('', $changes['reason']);
        self::assertEquals($result['checks'], $changes['checks']);
        self::assertSame(1, $changes['drafts']);
        self::assertSame('2026-08-01', $this->api($client, $url)['last']);
        $client->jsonRequest('POST', $url.'/2026-08-01/close', [], $headers);
        self::assertResponseStatusCodeSame(422);
        $client->jsonRequest('POST', $url.'/2026-08-01/reopen', ['reason' => ' '], $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('reason', (string) $client->getResponse()->getContent());
        $client->jsonRequest('POST', $url.'/2026-08-01/reopen', ['reason' => 'Ошибка'], $headers);
        self::assertResponseIsSuccessful();
    }

    public function testSyncPageShowsProblemsOnTheRightDateAndRetries(): void
    {
        $client = static::createClient();
        $id = $this->loginOwner($client);
        $client->request('GET', '/balance/sync');
        self::assertResponseIsSuccessful();
        self::assertFalse($this->api($client, '/api/balance/sync')['initialized']);
        $client->request('GET', '/balance/sync');
        self::assertSelectorTextSame('#navbar-balance .active', 'Настройки');
        $this->configure($client);
        [$asset, $passive] = $this->accounts($id);
        $this->postDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '100.00'], [$passive, 'increase', '100.00']]);
        $client->jsonRequest('POST', '/api/balance/cash/automation', ['revision' => 0, 'enabled' => true], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, \App\Balance\Infrastructure\Http\BalanceApiSubscriber::TOKEN_ID)]);
        self::assertResponseIsSuccessful();
        $company = $this->em()->getRepository(Company::class)->findOneBy(['id' => $id]);
        self::assertNotNull($company);
        $tx = \App\Tests\Builders\Cash\CashTransactionBuilder::aCashTransaction()->forCompany($company)->withOccurredAt(new \DateTimeImmutable('2026-08-03'))->build();
        $this->em()->persist($tx->getMoneyAccount());
        $this->em()->persist($tx);
        $this->em()->flush();
        $process = self::getContainer()->get(\App\Balance\Application\ProcessCashPostingAction::class);
        $process($id, (string) $tx->getId());
        $problems = fn (string $date): int => array_sum(array_intersect_key($this->api($client, '/api/balance/report?date='.$date)['sync'], ['pending' => 0, 'issues' => 0, 'oldSnapshots' => 0]));
        self::assertSame(0, $problems('2026-08-02'));
        self::assertSame(1, $problems('2026-08-03'));
        $client->request('GET', '/balance/sync?status=setup');
        self::assertResponseIsSuccessful();
        $headers = $this->screenHeaders($client, 'sync');
        self::assertSame(0, $this->api($client, '/api/balance/sync?date=2026-08-02')['issues']);
        $data = $this->api($client, '/api/balance/sync?date=2026-08-03');
        self::assertSame(1, $data['issues']);
        self::assertSame(1, $data['cash']['counts']['setup']);
        self::assertStringContainsString('Нет связи', $data['cash']['items'][0]['detail']);
        self::assertSame('/balance/cash?source='.$tx->getId(), $data['cash']['items'][0]['url']);
        self::assertSame('/finance/cash-transactions/'.$tx->getId(), $data['cash']['items'][0]['paymentUrl']);
        $client->jsonRequest('POST', '/api/balance/sync/retry?date=2026-08-03', ['kind' => 'all'], $headers);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('POST', '/api/balance/sync/retry', ['kind' => 'cash', 'id' => Uuid::uuid7()->toString()], $headers);
        self::assertResponseStatusCodeSame(404);
        $client->jsonRequest('POST', '/api/balance/sync/retry', ['kind' => 'all'], $headers);
        self::assertResponseIsSuccessful();
        $panel = $this->api($client, '/api/balance/sync');
        self::assertSame('В очереди', $panel['cash']['items'][0]['label']);
        self::assertArrayNotHasKey('html', $panel);
        self::assertNotEmpty($panel['history']);
    }

    public function testSyncStatusesAreScopedAndRetryIsProtected(): void
    {
        $client = static::createClient();
        $id = $this->loginOwner($client);
        $this->configure($client);
        $source = Uuid::uuid7()->toString();
        $url = '/balance/sync/status?ids='.$source.','.$source;
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('off', $data['items'][$source]['status']);
        $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE balance_books SET cash_settings=jsonb_build_object('owner', ?::text) WHERE company_id=?", [$source, $id]);
        $db->insert('balance_cash_sources', ['company_id' => $id, 'source_id' => $source, 'failure' => 'Нет связи с денежным счетом.']);
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(1, $data['items']);
        self::assertSame('setup', $data['items'][$source]['status']);
        self::assertSame('/balance/cash?source='.$source, $data['items'][$source]['url']);
        $client->request('GET', '/balance/sync/status?ids=bad');
        self::assertResponseStatusCodeSame(400);
        $client->jsonRequest('POST', '/api/balance/sync/retry', ['kind' => 'cash', 'id' => $source]);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT due FROM balance_cash_sources WHERE company_id=?', [$id]));
    }

    public function testNegativeOpeningRollsBackPostingButKeepsDraft(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $saved = $this->saveDocument($client, 'opening', '2026-08-01', [[$asset, 'decrease', '10'], [$passive, 'decrease', '10']], ['post' => true]);
        self::assertSame('draft', $saved['status']);
        self::assertStringContainsString('отрицательный остаток', (string) $saved['error']);
        $db = $this->em()->getConnection();
        self::assertSame('draft', $db->fetchOne('SELECT status FROM balance_operations WHERE company_id=?', [$companyId]));
        self::assertFalse($db->fetchOne('SELECT initialized FROM balance_books WHERE company_id=?', [$companyId]));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM balance_account_states WHERE company_id=? AND balance<>0', [$companyId]));
    }

    public function testDifferenceCanExceedOneLineLimit(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $saved = $this->saveDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '50000000000000000'], [$passive, 'decrease', '50000000000000000']], ['post' => true]);
        self::assertSame('draft', $saved['status']);
        self::assertStringContainsString('100000000000000000', (string) $saved['error']);
    }

    public function testPostUsesEditedOpeningAndKeepsDraftOnMismatch(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $draft = $this->saveDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '63000'], [$passive, 'increase', '150000']], ['reason' => '']);
        self::assertSame('draft', $draft['status']);
        $reason = 'Ввод начальных остатков на 01.08.2026';
        $invalid = ['reason' => $reason, 'post' => true, 'version' => 1];
        $refused = $this->saveDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '63000'], [$passive, 'increase', '150000']], $invalid, $draft['id']);
        self::assertSame(['draft', 2], [$refused['status'], $refused['version']]);
        foreach (['87000', '63000', '150000'] as $amount) {
            self::assertStringContainsString($amount, (string) $refused['error']);
        }
        self::assertSame($refused, $this->saveDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '63000'], [$passive, 'increase', '150000']], $invalid, $draft['id']));
        $kept = $this->documentProps($client, '/balance/documents/'.$draft['id'])['document'];
        self::assertSame([$reason, 2, 'draft'], [$kept['reason'], $kept['version'], $kept['status']]);
        self::assertSame(['6300000', '15000000'], array_column($kept['lines'], 'amount'));

        $equal = [[$asset, 'increase', '153000'], [$passive, 'increase', '153000']];
        $submit = ['requestKey' => $kept['requestKey'], 'reason' => $reason, 'post' => true, 'version' => 2];
        $posted = $this->saveDocument($client, 'opening', '2026-08-01', $equal, $submit, $draft['id']);
        self::assertSame(['posted', null], [$posted['status'], $posted['error']]);
        self::assertSame($posted, $this->saveDocument($client, 'opening', '2026-08-01', $equal, $submit, $draft['id']));
        $view = $this->documentProps($client, '/balance/documents/'.$draft['id'])['document'];
        self::assertSame(['posted', $reason], [$view['status'], $view['reason']]);
        self::assertMatchesRegularExpression('/^\d{2}\.\d{2}\.\d{4}, \d{2}:\d{2}$/', $view['postedAt']);
        $this->saveDocument($client, 'opening', '2026-08-01', $equal, ['reason' => 'Другая правка'] + $submit, $draft['id'], 403);
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM balance_operations WHERE company_id=? AND status='posted'", [$companyId]));
    }

    public function testNewOpeningRequiresExplicitZeroConfirmation(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        $refused = $this->saveDocument($client, 'opening', '2026-08-01', [], ['post' => true]);
        self::assertSame('draft', $refused['status']);
        self::assertStringContainsString('Подтвердите начало учета', (string) $refused['error']);
        self::assertSame('draft', $this->em()->getConnection()->fetchOne('SELECT status FROM balance_operations WHERE company_id=?', [$companyId]));
        $posted = $this->saveDocument($client, 'opening', '2026-08-01', [], ['post' => true, 'confirmZero' => true, 'version' => $refused['version']], $refused['id']);
        self::assertSame('posted', $posted['status']);
        self::assertSame([], $this->documentProps($client, '/balance/documents/'.$refused['id'])['document']['lines']);
    }

    public function testPrepareOnlyCannotSubmitCombinedAction(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        $company = $this->em()->find(Company::class, $companyId);
        self::assertInstanceOf(Company::class, $company);
        $user = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('prepare-only@example.test')->build();
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Финансы', ['finance' => 'write'], $company);
        $member = CompanyMemberBuilder::aMember()->withCompany($company)->withUser($user)->withAccessRole($role)->build();
        $grant = new \App\Balance\Entity\BalanceAccessGrant($companyId, (string) $user->getId(), canPrepare: true);
        foreach ([$user, $role, $member, $grant] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $companyId);
        $props = $this->documentProps($client);
        self::assertSame(['manage' => false, 'prepare' => true, 'post' => false], $props['permissions']);
        $this->saveDocument($client, 'opening', '2026-08-01', [], ['post' => true, 'confirmZero' => true], expected: 403);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_operations WHERE company_id=?', [$companyId]));
    }

    public function testHistoryAcrossPagesForDeletedObjectAndFormerAuthor(): void
    {
        $client = static::createClient();
        $company = $this->loginOwner($client);
        $this->configure($client);
        $author = UserBuilder::aUser()->withIndex(51)->build();
        $this->em()->persist($author);
        $this->em()->flush();
        $id = Uuid::uuid7()->toString();
        $url = '/balance/history/operation/'.$id;
        foreach ([$url, '/api'.$url] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(404);
        }
        $db = $this->em()->getConnection();
        for ($i = 0; $i <= 50; ++$i) {
            $db->insert('balance_audit_events', ['id' => Uuid::uuid7()->toString(), 'company_id' => $company, 'object_type' => 'operation', 'object_id' => $id, 'action' => match ($i) {
                0 => 'create_draft',1 => 'update_draft',50 => 'delete_draft',default => 'future_action',
            }, 'author_id' => $author->getId(), 'changes' => json_encode(['reason' => 'Версия '.$i, 'number' => 18, 'request_hash' => 'hidden'], \JSON_THROW_ON_ERROR), 'created_at' => '2026-08-03 12:00:'.sprintf('%02d', $i)]);
        }
        $page = $this->api($client, '/api'.$url);
        self::assertNull($page['object']['href']);
        self::assertStringContainsString('18', $page['object']['title']);
        self::assertCount(50, $page['items']);
        self::assertSame('Изменение', $page['items'][1]['action']);
        self::assertSame([], $page['items'][1]['changes']);
        self::assertStringContainsString('бывший участник', $page['items'][49]['author']);
        self::assertSame(['label' => 'Основание', 'before' => 'Версия 0', 'after' => 'Версия 1'], $page['items'][49]['changes'][0]);
        self::assertStringNotContainsString('hidden', serialize($page));
        $db->executeStatement('UPDATE balance_audit_events SET company_id=? WHERE company_id=? AND object_id=?', [Uuid::uuid7()->toString(), $company, $id]);
        $client->request('GET', '/api'.$url);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAllScreensUseLegacyShellAndHighlightTheirSection(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $this->postDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '100.00'], [$passive, 'increase', '100.00']]);
        $this->postDocument($client, 'operation', '2026-08-02', [[$asset, 'increase', '10.00'], [$passive, 'increase', '10.00']]);
        $documentId = (string) $this->em()->getConnection()->fetchOne('SELECT id FROM balance_operations WHERE company_id=? AND kind=?', [$companyId, 'operation']);
        $articleId = (string) $this->em()->getConnection()->fetchOne('SELECT article_id FROM balance_accounts WHERE company_id=? AND id=?', [$companyId, $asset]);
        $db = $this->em()->getConnection();
        $bookId = $db->fetchOne('SELECT id FROM balance_books WHERE company_id=?', [$companyId]);
        $accessId = $db->fetchOne("SELECT author_id FROM balance_audit_events WHERE company_id=? AND action='configure'", [$companyId]);
        $client->jsonRequest('POST', '/api/balance/periods/2026-08-01/close', [], $this->screenHeaders($client, 'periods'));
        self::assertResponseIsSuccessful();
        $periodId = $db->fetchOne('SELECT id FROM balance_periods WHERE company_id=?', [$companyId]);
        // Выбранный пользователем новый интерфейс не меняет оболочку Баланса.
        $client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('ui_mode', 'app'));
        foreach ([
            '/balance/' => 'Баланс',
            '/balance/sync' => 'Синхронизация',
            '/balance/accounts' => 'Счета учёта',
            '/balance/accounts/'.$asset.'/card' => 'Счета учёта',
            '/balance/accounts/'.$asset.'/target' => 'Счета учёта',
            '/balance/journal' => 'Документы',
            '/balance/statement' => 'Движения',
            '/balance/periods' => 'Периоды',
            '/balance/setup' => 'Основные',
            '/balance/cash?through=2026-08-03' => 'Проводки ДДС',
            '/balance/access' => 'Права доступа',
            '/balance/structure/' => 'Статьи баланса',
            '/balance/structure/new' => 'Статьи баланса',
            '/balance/structure/'.$articleId.'/edit' => 'Статьи баланса',
            '/balance/articles/'.$articleId.'/card' => 'Статьи баланса',
            '/balance/history/account/'.$asset => 'Счета учёта',
            '/balance/history/article/'.$articleId => 'Статьи баланса',
            '/balance/history/operation/'.$documentId => 'Документы',
            '/balance/history/period/'.$periodId => 'Периоды',
            '/balance/history/book/'.$bookId => 'Основные',
            '/balance/history/access/'.$accessId => 'Права доступа',
        ] as $path => $section) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            self::assertSelectorExists('html[data-ui-mode="legacy"]', $path);
            self::assertSelectorExists('main[data-balance-root]', $path);
            self::assertSelectorExists('#sidebar-menu.d-lg-flex:not(.d-flex)', $path);
            $group = match ($section) {
                'Баланс', 'Движения' => 'Отчёты',
                'Статьи баланса', 'Счета учёта' => 'Структура баланса',
                'Документы', 'Периоды' => $section,
                default => 'Настройки',
            };
            self::assertSelectorTextSame('#navbar-balance .active', $group, $path);
            if ($group === $section) {
                self::assertSelectorNotExists('[data-balance-nav]', $path);
            } else {
                self::assertSelectorTextSame('[data-balance-nav] [aria-current="page"]', $section, $path);
            }
            $this->assertSectionHead($client, $section, $path);
        }
        // Документ открывается без вкладок раздела: путь ведёт в «Документы», пункт меню активен.
        foreach (['/balance/documents/new' => 'Новый документ', '/balance/documents/'.$documentId => 'Документ № 2'] as $path => $title) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            self::assertSelectorExists('html[data-ui-mode="legacy"] main[data-balance-root] [data-island="balance-document"]', $path);
            self::assertSelectorNotExists('[data-balance-nav]', $path);
            self::assertSelectorTextSame('[data-balance-root] h1', $title);
            self::assertSelectorTextSame('nav[aria-label="Путь"] [aria-current="page"]', $title);
            self::assertSame(['/balance/', '/balance/journal'], $client->getCrawler()->filter('nav[aria-label="Путь"] a')->each(static fn ($a): ?string => $a->attr('href')), $path);
            self::assertSelectorTextSame('#navbar-balance .active', 'Документы', $path);
        }
        $client->request('GET', '/balance/documents/'.$documentId.'/reverse');
        self::assertResponseRedirects('/balance/documents/'.$documentId.'?reverse=1');
        $client->request('GET', '/balance/?date=2026-02-30');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('html[data-ui-mode="legacy"]');
        self::assertSelectorExists('main[data-balance-root] [role="alert"]');
    }

    public function testDateFiltersKeepTheirPurpose(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $client->request('GET', '/balance/?date=2026-08-15');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-period-presets]');
        self::assertSame('2026-08-15', $this->api($client, '/api/balance/report?date=2026-08-15')['date']);
        $client->request('GET', '/balance/?date=2026-02-30');
        self::assertResponseStatusCodeSame(422);
        // Прежние ссылки с периодом открываются; период применяет остров.
        $client->request('GET', '/balance/statement?from=2026-08-01&to=2026-08-31&page=2&limit=10');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-island="balance-movements"]');
        $movements = $this->api($client, '/api/balance/movements?from=2026-08-01&to=2026-08-31');
        self::assertSame(['2026-08-01', '2026-08-31'], [$movements['from'], $movements['to']]);
        foreach (['?from=2026-08-15&to=2026-08-01', '?from=2026-02-30&to=2026-08-01'] as $query) {
            $client->request('GET', '/balance/statement'.$query);
            self::assertResponseStatusCodeSame(422, $query);
            self::assertSelectorExists('main[data-balance-root] [role="alert"]');
        }
        // Прежняя ссылка на журнал с периодом открывается; период применяет остров.
        $client->request('GET', '/balance/journal?from=2026-08-01&to=2026-08-31');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-island="balance-journal"]');
        foreach (['2026-07-31', '2026-08-01', '2026-08-31', '2026-09-01'] as $i => $day) {
            $this->em()->persist(new BalanceOperation($companyId, (string) ($i + 1), BalanceOperationKind::OPERATION, new \DateTimeImmutable($day), Uuid::uuid7()->toString(), 'period-'.$i, hash('sha256', (string) $i), 'Период'));
        }
        $this->em()->flush();
        self::assertSame(['2026-08-31', '2026-08-01'], array_column($this->api($client, '/api/balance/documents?from=2026-08-01&to=2026-08-31')['items'], 'date'));
    }

    public function testCardAndHistoryPaginationKeepsRouteIdsAndFilters(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $this->postDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '100.00'], [$passive, 'increase', '100.00']]);
        $this->postDocument($client, 'operation', '2026-08-02', [[$asset, 'increase', '10.00'], [$passive, 'increase', '10.00']]);
        $this->postDocument($client, 'operation', '2026-08-03', [[$asset, 'increase', '20.00'], [$passive, 'increase', '20.00']]);
        $articleId = (string) $this->em()->getConnection()->fetchOne('SELECT article_id FROM balance_accounts WHERE company_id=? AND id=?', [$companyId, $asset]);
        foreach (['accounts' => $asset, 'articles' => $articleId] as $kind => $id) {
            // Прежняя ссылка со своим `limit` открывается; страницы — по 50.
            $client->request('GET', '/balance/'.$kind.'/'.$id.'/card?from=2026-08-01&to=2026-08-31&limit=1&page=2');
            self::assertResponseIsSuccessful();
            $props = json_decode((string) $client->getCrawler()->filter('[data-island="balance-card"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(['kind' => $kind, 'id' => $id], $props);
            $card = $this->api($client, '/api/balance/'.$kind.'/'.$id.'/card?from=2026-08-01&to=2026-08-31&limit=1&page=2');
            self::assertSame([1, 50, 2, 'Документ operation'], [$card['page'], $card['perPage'], $card['total'], $card['rows'][1]['reason']]);
        }
        for ($i = 0; $i < 51; ++$i) {
            $this->em()->persist(BalanceAuditEventBuilder::aBalanceAuditEvent()->withCompanyId($companyId)->withObjectId($asset)->build());
        }
        $this->em()->flush();
        $path = '/balance/history/account/'.$asset;
        $client->request('GET', $path.'?from=2026-08-01&to=2026-08-31');
        self::assertResponseIsSuccessful();
        $props = json_decode((string) $client->getCrawler()->filter('[data-island="balance-history"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($path, parse_url($props['next'], \PHP_URL_PATH));
        parse_str((string) parse_url($props['next'], \PHP_URL_QUERY), $query);
        self::assertSame(['from' => '2026-08-01', 'to' => '2026-08-31', 'page' => '2'], $query);
        $client->request('GET', $props['next']);
        self::assertResponseIsSuccessful();
        $data = $this->api($client, '/api'.$props['next']);
        self::assertSame(51, $data['first']);
        self::assertNotEmpty($data['items']);
    }

    public function testDeletedDraftRetainsOriginalCurrencyWhenBookIsReconfigured(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $draft = $this->saveDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '1.00'], [$passive, 'increase', '1.00']]);
        $headers = $this->screenHeaders($client, 'setup');
        $client->jsonRequest('DELETE', '/api/balance/documents/'.$draft['id'].'?version=1', [], $headers);
        self::assertResponseStatusCodeSame(204);
        $client->jsonRequest('POST', '/api/balance/setup', ['currency' => 'JPY', 'startDate' => '2026-08-01'], $headers);
        self::assertResponseIsSuccessful();
        $history = $this->api($client, '/api/balance/history/operation/'.$draft['id']);
        self::assertNull($history['object']['href']);
        self::assertContains('+1,00 ₽', array_column($history['items'][1]['changes'], 'after'));
        self::assertNotContains('Статья', array_column($history['items'][0]['changes'], 'after'));
    }

    public function testDraftDeletionKeepsCsrfAndVersion(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        $draft = $this->saveDocument($client, 'opening', '2026-08-01', [], ['reason' => 'Удаляемый черновик']);
        $props = $this->documentProps($client, '/balance/documents/'.$draft['id']);
        self::assertSame(1, $props['document']['version']);
        $url = '/api/balance/documents/'.$draft['id'];
        $client->jsonRequest('DELETE', $url.'?version=1', [], ['HTTP_X_CSRF_TOKEN' => 'wrong']);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('DELETE', $url.'?version=2', [], ['HTTP_X_CSRF_TOKEN' => $props['csrfToken']]);
        self::assertResponseStatusCodeSame(409);
        $client->jsonRequest('DELETE', $url.'?version=1', [], ['HTTP_X_CSRF_TOKEN' => $props['csrfToken']]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_operations WHERE company_id=?', [$companyId]));
    }

    public function testOwnerCanReversePostedDocument(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $this->postDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '100.00'], [$passive, 'increase', '100.00']]);
        $this->postDocument($client, 'operation', '2026-08-02', [[$asset, 'increase', '10.00'], [$passive, 'increase', '10.00']]);
        $documentId = (string) $this->em()->getConnection()->fetchOne('SELECT id FROM balance_operations WHERE company_id=? AND kind=?', [$companyId, 'operation']);
        $token = $this->documentProps($client, '/balance/documents/'.$documentId)['csrfToken'];
        $client->jsonRequest('POST', '/api/balance/documents/'.$documentId.'/reverse', ['date' => '2026-08-03', 'reason' => 'Исправление документа', 'requestKey' => Uuid::uuid7()->toString()], ['HTTP_X_CSRF_TOKEN' => $token]);
        self::assertResponseStatusCodeSame(201);
        $reversalId = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['id'];
        $reversal = $this->documentProps($client, '/balance/documents/'.$reversalId)['document'];
        self::assertSame(['reversal', ['id' => $documentId, 'number' => '2'], null], [$reversal['kind'], $reversal['original'], $reversal['reversal']]);
        $document = $this->documentProps($client, '/balance/documents/'.$documentId)['document'];
        self::assertSame(['id' => $reversalId, 'number' => '3'], $document['reversal']);
        self::assertSame('10000', (string) $this->em()->getConnection()->fetchOne('SELECT balance FROM balance_account_states WHERE company_id=? AND account_id=?', [$companyId, $asset]));
    }

    public function testOwnerCanEditAccountAndSaveMemberPermissions(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        self::assertFalse($this->api($client, '/api/balance/access')['configured']);
        [$asset] = $this->accounts($companyId);
        $client->request('GET', '/balance/accounts/'.$asset.'/edit');
        self::assertResponseRedirects('/balance/accounts?edit='.$asset);
        $client->followRedirect();
        $props = json_decode((string) $client->getCrawler()->filter('[data-island="balance-accounts"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($props);
        $articleId = $this->em()->getConnection()->fetchOne('SELECT article_id FROM balance_accounts WHERE company_id=? AND id=?', [$companyId, $asset]);
        $client->jsonRequest('PUT', '/api/balance/accounts/'.$asset, ['articleId' => $articleId, 'name' => 'Измененный счет', 'code' => 'MAIN', 'allowNegative' => false], ['HTTP_X_CSRF_TOKEN' => $props['csrfToken']]);
        self::assertResponseIsSuccessful();
        self::assertSame('Измененный счет', $this->em()->getConnection()->fetchOne('SELECT name FROM balance_accounts WHERE company_id=? AND id=?', [$companyId, $asset]));
        $company = $this->em()->find(Company::class, $companyId);
        self::assertInstanceOf(Company::class, $company);
        $user = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('balance-writer@example.test')->build();
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Финансы', ['finance' => 'write'], $company);
        $member = CompanyMemberBuilder::aMember()->withCompany($company)->withUser($user)->withAccessRole($role)->build();
        foreach ([$user, $role, $member] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $members = $this->api($client, '/api/balance/access')['members'];
        self::assertTrue($members[0]['owner']);
        $row = array_column($members, null, 'id')[$user->getId()];
        self::assertFalse($row['rights']['prepare']);
        $after = ['prepare' => true, 'post' => true] + $row['rights'];
        $client->jsonRequest('POST', '/api/balance/access', ['changes' => [['id' => $row['id'], 'before' => $row['rights'], 'after' => $after]]], $this->screenHeaders($client, 'access'));
        self::assertResponseIsSuccessful();
        self::assertSame($after, array_column($this->api($client, '/api/balance/access')['members'], 'rights', 'id')[$row['id']]);
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $companyId);
        $client->request('GET', '/balance/documents/new');
        self::assertResponseRedirects('/balance/setup');
        $client->request('GET', '/balance/access');
        self::assertResponseStatusCodeSame(403);
    }

    public function testJournalPaginationPreservesEveryFilter(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        [$asset] = $this->accounts($companyId);
        $authorId = (string) $this->em()->getConnection()->fetchOne('SELECT user_id FROM companies WHERE id=?', [$companyId]);
        for ($i = 1; $i <= 51; ++$i) {
            $document = new BalanceOperation($companyId, (string) $i, BalanceOperationKind::OPERATION, new \DateTimeImmutable('2026-08-10'), $authorId, 'pagination-'.$i, hash('sha256', (string) $i), 'Фильтруемый документ');
            $this->em()->persist($document);
            $this->em()->persist(new BalanceOperationLine($companyId, $document->getId(), $asset, BalanceDirection::INCREASE, '100'));
        }
        $this->em()->flush();
        $filters = ['from' => '2026-08-01', 'to' => '2026-08-31', 'search' => 'Фильтруемый', 'status' => 'draft', 'kind' => 'operation', 'author_id' => $authorId, 'account_id' => $asset];
        $client->request('GET', '/balance/journal?'.http_build_query($filters + ['page' => 2]));
        self::assertResponseIsSuccessful();
        $first = $this->api($client, '/api/balance/documents?'.http_build_query($filters));
        self::assertSame([51, 1, 50], [$first['total'], $first['page'], count($first['items'])]);
        $second = $this->api($client, '/api/balance/documents?'.http_build_query($filters + ['page' => 2]));
        self::assertSame([51, 2, ['Фильтруемый документ']], [$second['total'], $second['page'], array_column($second['items'], 'reason')]);
    }

    public function testGrantTableDisplaysReopeningPermission(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $grant = BalanceAccessGrantBuilder::aBalanceAccessGrant()->withCompanyId($companyId)->withReopenPeriods()->build();
        $this->em()->persist($grant);
        $this->em()->flush();
        $this->configure($client);
        $row = array_column($this->api($client, '/api/balance/access')['members'], null, 'id')[$grant->getUserId()];
        self::assertCount(4, $row['rights']);
        self::assertTrue($row['rights']['reopen_periods']);
        self::assertTrue($row['former']);
    }

    public function testOwnerCanConfigureBookThroughSetupForm(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $headers = $this->screenHeaders($client, 'setup');
        $client->jsonRequest('POST', '/api/balance/setup', ['currency' => 'RUB', 'startDate' => '2099-01-01'], $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('startDate', (string) $client->getResponse()->getContent());
        $this->configure($client);
        $state = $this->api($client, '/api/balance/setup');
        self::assertSame(['RUB', 'USD', 'EUR'], array_slice(array_keys($state['currencies']), 0, 3));
        self::assertSame([true, 0, false, false], [$state['configured'], $state['articles'], $state['initialized'], $state['cashEnabled']]);
        $draft = $this->saveDocument($client, 'opening', '2026-08-01', []);
        self::assertSame($draft['id'], $this->api($client, '/api/balance/setup')['opening']['id']);
        $client->jsonRequest('POST', '/api/balance/setup', ['currency' => 'JPY', 'startDate' => '2026-08-01'], $headers);
        self::assertResponseStatusCodeSame(409);
        $book = $this->em()->getConnection()->fetchAssociative('SELECT currency,start_date,initialized FROM balance_books WHERE company_id=?', [$companyId]);
        self::assertIsArray($book);
        self::assertSame('RUB', $book['currency']);
        self::assertSame('2026-08-01', $book['start_date']);
        self::assertFalse($book['initialized']);
    }

    public function testExistingCompanyCanCreateDefaultStructureExplicitly(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $client->jsonRequest('POST', '/api/balance/setup/seed', [], $this->screenHeaders($client, 'setup'));
        self::assertResponseIsSuccessful();
        self::assertSame(34, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_articles WHERE company_id=?', [$companyId]));
    }

    public function testUninitializedBalanceDoesNotShowConfirmedZeroReport(): void
    {
        $client = static::createClient();
        $this->loginOwner($client);
        $client->request('GET', '/balance/');
        self::assertResponseIsSuccessful();
        $report = $this->api($client, '/api/balance/report');
        self::assertSame([false, false, [], ['manage' => true, 'prepare' => true]], [$report['initialized'], $report['started'], $report['rows'], $report['permissions']]);
    }

    public function testAccountsPageAddsStandardChartForExistingStructure(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        self::assertTrue(self::getContainer()->get(SeedBalanceStructureAction::class)($companyId));

        $client->request('GET', '/balance/accounts');
        self::assertResponseIsSuccessful();
        self::assertSame(32, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_accounts WHERE company_id=?', [$companyId]));
    }

    public function testReadScreensRenderWithoutAnyAccounts(): void
    {
        $client = static::createClient();
        $this->loginOwner($client);
        foreach (['/balance/accounts', '/balance/journal', '/balance/statement', '/balance/periods', '/balance/access', '/balance/structure/'] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
        }
        self::assertFalse($this->api($client, '/api/balance/movements')['initialized']);
    }

    public function testLegacyIntegrationRouteIsGone(): void
    {
        $client = static::createClient();
        $this->loginOwner($client);
        $client->request('POST', '/balance/structure/33333333-3333-4333-8333-333333333333/link-money-accounts-total');
        self::assertResponseStatusCodeSame(410);
    }

    public function testOwnerCanSaveAndPostBalancedOpeningDocument(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $props = $this->documentProps($client);
        self::assertSame(['currency' => 'RUB', 'digits' => 2, 'startDate' => '2026-08-01', 'initialized' => false], $props['book']);
        self::assertSelectorTextSame('[data-balance-root] h1', 'Начальные остатки');
        self::assertEqualsCanonicalizing(['asset', 'passive'], array_column($props['accounts'], 'side'));
        $saved = $this->saveDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '100000.00'], [$passive, 'increase', '100000.00']], ['post' => true]);
        self::assertSame('posted', $saved['status']);
        $client->request('GET', '/balance/?date=2026-08-01');
        self::assertResponseIsSuccessful();
        $report = $this->api($client, '/api/balance/report?date=2026-08-01');
        self::assertSame([true, '10000000', '10000000'], [$report['started'], $report['asset'], $report['passive']]);
        foreach (['/balance/accounts/'.$asset.'/card', '/balance/statement?from=2026-08-01&to=2026-08-31'] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
        }
        foreach (['/balance/accounts/'.$asset.'/card', '/balance/movements'] as $path) {
            $view = $this->api($client, '/api'.$path.'?from=2026-07-01&to=2026-08-31');
            self::assertSame([true, '2026-08-01'], [$view['started'], $view['effectiveFrom']]);
            $view = $this->api($client, '/api'.$path.'?from=2026-07-01&to=2026-07-31');
            self::assertSame([false, '2026-08-01'], [$view['started'], $view['startDate']]);
        }
        self::assertSame('10000000', (string) $this->em()->getConnection()->fetchOne('SELECT balance FROM balance_account_states WHERE company_id=? AND account_id=?', [$companyId, $asset]));
        $articleId = (string) $this->em()->getConnection()->fetchOne('SELECT article_id FROM balance_accounts WHERE company_id=? AND id=?', [$companyId, $asset]);
        $this->em()->getConnection()->update('balance_articles', ['is_visible' => false], ['company_id' => $companyId, 'id' => $articleId], ['is_visible' => \Doctrine\DBAL\ParameterType::BOOLEAN]);
        $report = $this->api($client, '/api/balance/report?date=2026-08-01');
        self::assertNotContains($articleId, array_column($report['rows'], 'id'));
        self::assertSame('10000000', $report['asset']);
    }

    public function testCategoryFormRejectsInvalidCsrf(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $client->request('GET', '/balance/structure/new');
        $client->jsonRequest('POST', '/api/balance/articles', ['name' => 'Не сохранять', 'type' => 'asset', 'kind' => 'article'], ['HTTP_X_CSRF_TOKEN' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('access_denied', (string) $client->getResponse()->getContent());
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_articles WHERE company_id=?', [$companyId]));
    }

    public function testAccountFormAddressOpensWindowOnAccountsPage(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $client->request('GET', '/balance/accounts/new');
        self::assertResponseRedirects('/balance/accounts?create=1');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-accounts-actions]');
        $props = json_decode((string) $client->getCrawler()->filter('[data-island="balance-accounts"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($props);
        self::assertSame($companyId, $props['companyId']);
        self::assertTrue($props['canManage']);
        self::assertNotEmpty($props['csrfToken']);
    }

    public function testTargetCorrectionCanRefreshTheSameDraft(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        self::assertSame('posted', $this->saveDocument($client, 'opening', '2026-08-01', [], ['post' => true, 'confirmZero' => true])['status']);
        $client->request('GET', '/balance/accounts/'.$asset.'/target');
        $props = json_decode((string) $client->getCrawler()->filter('[data-island="balance-target"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertNull($props['target']);
        self::assertSame([], $props['lines']);
        $url = '/api/balance/accounts/'.$asset.'/target';
        $snapshot = $this->api($client, $url.'?date=2026-08-03');
        $headers = ['HTTP_X_CSRF_TOKEN' => $props['csrfToken']];
        $values = ['date' => '2026-08-03', 'target' => '10000', 'reason' => 'Корректировка остатка', 'requestKey' => $props['requestKey'], 'post' => false, 'journalVersion' => $snapshot['journalVersion'], 'lines' => [['accountId' => $passive, 'direction' => 'increase', 'amount' => '10000']]];
        $client->jsonRequest('POST', $url, $values, $headers);
        self::assertResponseIsSuccessful();
        $saved = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $location = '/balance/documents/'.$saved['id'];
        $document = $this->documentProps($client, $location)['document'];
        self::assertSame(['accountId' => $asset, 'balance' => '10000'], $document['target']);
        self::assertSame(['correction', 'draft'], [$document['kind'], $document['status']]);
        // «Обновите расчёт» ведёт на прежнюю страницу с введёнными значениями.
        $client->request('GET', '/balance/accounts/'.$asset.'/target?document='.$document['id']);
        self::assertResponseIsSuccessful();
        $props = json_decode((string) $client->getCrawler()->filter('[data-island="balance-target"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('10000', $props['target']);
        self::assertSame('10000', $props['lines'][0]['amount']);
        $values['requestKey'] = $props['requestKey'];
        $values['documentId'] = $props['documentId'];
        $values['documentVersion'] = $props['documentVersion'];
        $client->jsonRequest('POST', $url, $values, $headers);
        self::assertResponseIsSuccessful();
        self::assertSame($document['id'], json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['id']);
        self::assertSame(2, $this->documentProps($client, $location)['document']['version']);
        self::assertSame(2, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_operations WHERE company_id=?', [$companyId]));
    }

    public function testInvalidLineIsReportedByItsRow(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $error = $this->saveDocument($client, 'opening', '2026-08-01', [[$passive, 'increase', '100.00'], [$asset, 'increase', '']], expected: 422);
        self::assertSame(['lines[1].amount'], array_keys($error['error']['fields']));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_operations WHERE company_id=?', [$companyId]));
    }

    public function testInvalidCurrencyPrecisionIsCorrectedWithTheSameKey(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset] = $this->accounts($companyId);
        $key = Uuid::uuid7()->toString();
        $error = $this->saveDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '1.001']], ['requestKey' => $key], expected: 422);
        self::assertSame('Сумма должна быть положительной и иметь точность валюты учета.', $error['error']['message']);
        $this->saveDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '1.00']], ['requestKey' => $key]);
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_operations WHERE company_id=? AND request_key=?', [$companyId, $key]));
    }

    public function testAccountsIgnoreOldPaginationParameters(): void
    {
        $client = static::createClient();
        $this->loginOwner($client);
        foreach (['?limit=201', '?page=999'] as $query) {
            $client->request('GET', '/balance/accounts'.$query);
            self::assertResponseIsSuccessful($query);
        }
    }

    public function testInvalidDateReturnsValidationError(): void
    {
        $client = static::createClient();
        $this->loginOwner($client);
        $client->request('GET', '/balance/?date=2026-02-30');
        self::assertResponseStatusCodeSame(422);
    }

    public function testReadOnlyMemberCanViewDraftButCannotPrepareOrPost(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        $draft = $this->saveDocument($client, 'opening', '2026-08-01', [], ['reason' => 'Черновик для проверки доступа']);
        $location = '/balance/documents/'.$draft['id'];
        $company = $this->em()->find(Company::class, $companyId);
        self::assertInstanceOf(Company::class, $company);
        $memberUser = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('balance-reader@example.test')->build();
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Только просмотр', ['finance' => 'read'], $company);
        $member = CompanyMemberBuilder::aMember()->withCompany($company)->withUser($memberUser)->withAccessRole($role)->build();
        foreach ([$memberUser, $role, $member] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($memberUser);
        $this->setClientSessionValue($client, 'active_company_id', $companyId);
        $client->request('GET', '/balance/accounts');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-accounts-actions]');
        [$asset] = $this->accounts($companyId);
        $client->request('GET', '/balance/accounts/'.$asset.'/card');
        self::assertSame(['История изменений'], $client->getCrawler()->filter('.vf-cd-head .btn-list a')->each(static fn ($a): string => trim($a->text())));
        $client->request('GET', '/balance/compare?from=2026-08-01&to=2026-08-31');
        self::assertResponseRedirects('/balance/statement?from=2026-08-02&to=2026-08-31');
        $client->request('GET', '/balance/accounts/new');
        self::assertResponseStatusCodeSame(403);
        $props = $this->documentProps($client, $location);
        self::assertSame('Черновик для проверки доступа', $props['document']['reason']);
        self::assertSame(['manage' => false, 'prepare' => false, 'post' => false], $props['permissions']);
        $client->request('GET', '/balance/journal');
        self::assertSelectorNotExists('#navbar-balance a[href="/balance/setup"]');
        self::assertSelectorNotExists('a[href="/balance/access"]');
        $client->request('GET', '/balance/sync/status?ids='.$companyId);
        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['items']);
        foreach (['/balance/sync', '/balance/documents/new', $location.'/reverse'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(403, $path);
        }
        $client->request('GET', '/balance/periods');
        self::assertResponseIsSuccessful();
        foreach (['close', 'reopen'] as $verb) {
            $client->jsonRequest('POST', '/api/balance/periods/2026-08-01/'.$verb, ['reason' => 'Тест'], ['HTTP_X_CSRF_TOKEN' => $props['csrfToken']]);
            self::assertResponseStatusCodeSame(403);
        }
        $client->request('POST', '/balance/periods');
        self::assertResponseStatusCodeSame(405);
        $client->request('POST', '/api/balance/periods/2026-08-01/close');
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('POST', '/api/balance/documents/'.$draft['id'].'/post', ['version' => 1, 'confirmZero' => true], ['HTTP_X_CSRF_TOKEN' => $props['csrfToken']]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTargetCorrectionDisplaysTheRequestedAccount(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$accountId, $otherAccountId] = $this->accounts($companyId);
        $this->postDocument($client, 'opening', '2026-08-01', [[$accountId, 'increase', '123.45'], [$otherAccountId, 'increase', '123.45']]);
        $client->request('GET', '/balance/accounts/'.$accountId.'/target');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-balance-root] h1', 'Основной счет');
        self::assertSame('12345', $this->api($client, '/api/balance/accounts/'.$accountId.'/target?date=2026-08-01')['balance']);
    }

    public function testForeignCompanyAccountIsNotExposed(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        [$account] = $this->accounts(Uuid::uuid7()->toString());
        $client->request('GET', '/balance/accounts/'.$account.'/edit');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_accounts WHERE company_id=?', [$companyId]));
    }

    public function testScreensFollowDesignSystem(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $this->postDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '100000.00'], [$passive, 'increase', '100000.00']]);
        $this->postDocument($client, 'operation', '2026-08-10', [[$asset, 'decrease', '1500.00'], [$passive, 'decrease', '1500.00']]);

        $client->request('GET', '/balance/journal');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-balance-nav]');
        self::assertSelectorTextSame('[data-balance-root] h1.page-title', 'Документы баланса');
        $first = $this->api($client, '/api/balance/documents')['items'][0];
        self::assertSame(['2026-08-10', 'posted', '150000'], [$first['date'], $first['status'], $first['amount']]);

        $crawler = $client->request('GET', '/balance/accounts');
        self::assertSelectorTextSame('[data-balance-nav] [aria-current="page"]', 'Счета учёта');
        self::assertSame(['Отчёты', 'Документы', 'Структура баланса', 'Периоды', 'Настройки'], $crawler->filter('#navbar-balance a')->each(static fn ($a): string => trim($a->text())));
        self::assertCount(1, $crawler->filter('aside a[href="/balance/structure/"]'));

        $client->request('GET', '/balance/accounts/'.$asset.'/card?from=2026-08-01&to=2026-08-31');
        self::assertSelectorTextSame('[data-balance-nav] [aria-current="page"]', 'Счета учёта');
        // Знак и «−1 500,00» рисует остров: card.test.ts.
        self::assertSame('-150000', $this->api($client, '/api/balance/accounts/'.$asset.'/card?from=2026-08-01&to=2026-08-31')['rows'][0]['change']);

        $client->request('GET', '/balance/periods');
        self::assertSelectorTextSame('#navbar-balance .active', 'Периоды');

        // Баланс — до копейки, без сокращения.
        $report = $this->api($client, '/api/balance/report?date=2026-08-31');
        self::assertSame(['9850000', '9850000', '0'], [$report['asset'], $report['passive'], $report['difference']]);
    }

    public function testReportTabsPreservePeriodBoundaries(): void
    {
        $client = static::createClient();
        $this->loginOwner($client);
        $this->configure($client);
        $client->request('GET', '/balance/statement?from=2026-09-01&to=2026-09-30');
        self::assertSelectorExists('[data-balance-nav] a[href="/balance/?date=2026-09-30&compare=2026-08-31"]');
        self::assertSelectorExists('[data-balance-nav] a[href="/balance/statement?from=2026-09-01&to=2026-09-30"][aria-current="page"]');
        self::assertSelectorNotExists('[data-balance-nav] a[href*="compare?"]');
    }

    /** «Сравнение» брало остаток на конец первой даты, «Движения» — на начало периода. */
    public function testCompareLinksLeadToMovementsWithTheSameBalances(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $this->postDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '100.00'], [$passive, 'increase', '100.00']]);
        $this->postDocument($client, 'operation', '2026-08-31', [[$asset, 'increase', '10.00'], [$passive, 'increase', '10.00']]);
        $this->postDocument($client, 'operation', '2026-09-10', [[$asset, 'increase', '5.00'], [$passive, 'increase', '5.00']]);
        $month = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')))->format('Y-m-01');
        foreach ([
            '?from=2026-08-31&to=2026-09-30' => '?from=2026-09-01&to=2026-09-30',
            '?from=2026-09-30&to=2026-08-31' => '?from=2026-09-01&to=2026-09-30',
            '?from=2026-09-30&to=2026-09-30' => '?from=2026-09-30&to=2026-09-30',
            '?from=2025-12-31&to=2026-01-01' => '?from=2026-01-01&to=2026-01-01',
            '?to=2099-01-31' => '?from='.substr($month, 0, 8).'02&to=2099-01-31',
            '' => '',
        ] as $old => $new) {
            $client->request('GET', '/balance/compare'.$old);
            self::assertResponseRedirects('/balance/statement'.$new, 302, $old);
        }
        $accounts = array_column($this->api($client, '/api/balance/movements?from=2026-09-01&to=2026-09-30')['rows'], 'amounts', 'id');
        self::assertSame(['11000', '11500'], [$accounts[$asset]['opening'], $accounts[$asset]['closing']]);
        foreach (['?from=2026-02-30&to=2026-03-01', '?from=2026-03-01&to=2026-02-30', '?from=вчера'] as $bad) {
            $client->request('GET', '/balance/compare'.$bad);
            self::assertResponseStatusCodeSame(422, $bad);
        }
    }

    public function testCardHeadOffersOnlyAllowedActions(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset] = $this->accounts($companyId);
        $db = $this->em()->getConnection();
        $articleId = (string) $db->fetchOne('SELECT article_id FROM balance_accounts WHERE id=?', [$asset]);
        $links = static fn (): array => $client->getCrawler()->filter('.vf-cd-head .btn-list a')->each(static fn ($a): string => trim($a->text()));
        $lead = static fn (): string => $client->getCrawler()->filter('.vf-cd-lead')->text();

        $client->request('GET', '/balance/accounts/'.$asset.'/card?from=2026-08-01&to=2026-08-31');
        self::assertSame(['Установить остаток', 'Изменить счёт', 'История изменений'], $links());
        self::assertSame('Счёт статьи Деньги · Актив', $lead());
        self::assertSelectorExists('.vf-cd-lead a[href="/balance/articles/'.$articleId.'/card?from=2026-08-01&to=2026-08-31"]');

        $client->request('GET', '/balance/articles/'.$articleId.'/card');
        self::assertSame(['Изменить статью', 'История изменений'], $links());
        self::assertSame('Статья · Актив', $lead());

        $group = BalanceCategoryBuilder::aBalanceCategory()->withIndex(3)->withCompanyId($companyId)->withName('Оборотные активы')->build();
        $this->em()->persist($group);
        $this->em()->flush();
        $db->executeStatement("UPDATE balance_articles SET kind='group' WHERE id=?", [$group->getId()]);
        $db->executeStatement('UPDATE balance_articles SET parent_id=?,level=2 WHERE id=?', [$group->getId(), $articleId]);
        $client->request('GET', '/balance/articles/'.$articleId.'/card');
        self::assertSame('Статья в группе Оборотные активы · Актив', $lead());
        $client->request('GET', '/balance/articles/'.$group->getId().'/card');
        self::assertSame('Группа · Актив', $lead());

        $db->executeStatement('UPDATE balance_accounts SET is_archived=true WHERE id=?', [$asset]);
        $client->request('GET', '/balance/accounts/'.$asset.'/card');
        self::assertSame(['История изменений'], $links());
        self::assertSame('Счёт статьи Деньги · Актив В архиве', $lead());

        foreach (['/balance/accounts/'.Uuid::uuid7().'/card', '/balance/articles/'.$asset.'/card', '/balance/accounts/нет/card'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
        }
    }

    public function testLocalTabsKeepActivePageVisibleOnPhone(): void
    {
        $client = static::createClient();
        $this->loginOwner($client);
        $this->configure($client);
        $settings = $client->request('GET', '/balance/setup');
        self::assertCount(1, $settings->filter('[data-balance-root] a[href="/balance/cash"]'));
        foreach ([
            '/balance/' => [['Баланс', 'Движения'], []],
            '/balance/accounts' => [['Статьи баланса', 'Счета учёта'], []],
            '/balance/access' => [['Основные', 'Права доступа'], ['Проводки ДДС', 'Синхронизация']],
        ] as $path => [$visible, $moved]) {
            $crawler = $client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            $texts = static fn (string $selector): array => $crawler->filter('[data-balance-nav] '.$selector)->each(static fn ($node): string => trim($node->text()));
            self::assertSame($visible, $texts('.nav-item:not(.d-none):not(.dropdown) .nav-link'), $path);
            self::assertSame($moved, $texts('.nav-item.d-none.d-md-block .nav-link'), $path);
            self::assertSame($moved, $texts('.dropdown-menu a.d-md-none'), $path);
            self::assertCount(1, $crawler->filter('[data-balance-nav] [aria-current="page"]'), $path);
        }
    }

    public function testMismatchIsRedToTheKopeckWithExplanation(): void
    {
        $client = static::createClient();
        $companyId = $this->loginOwner($client);
        $this->configure($client);
        [$asset, $passive] = $this->accounts($companyId);
        $this->postDocument($client, 'opening', '2026-08-01', [[$asset, 'increase', '100000.00'], [$passive, 'increase', '100000.00']]);
        // Проведённые строки неизменяемы через UI: расхождение в 40 копеек создаём в БД.
        $this->em()->getConnection()->executeStatement(
            'UPDATE balance_operation_lines SET amount = amount + 40 WHERE company_id = ? AND account_id = ?',
            [$companyId, $asset],
        );

        // Красную полосу «Актив больше пассива» по этой разнице рисуют острова: ReportSummary.test.ts, movements.test.ts.
        self::assertSame('40', $this->api($client, '/api/balance/report?date=2026-08-31')['difference']);
        self::assertSame('40', $this->api($client, '/api/balance/movements?from=2026-08-01&to=2026-08-31')['difference']);
    }

    /** Путь → заголовок → карточка с вкладками в шапке; вложенная страница ссылается на свой раздел. */
    private function assertSectionHead(KernelBrowser $client, string $section, string $path): void
    {
        $root = $client->getCrawler()->filter('[data-balance-root]');
        $count = in_array($section, ['Документы', 'Периоды'], true) ? 0 : 1;
        self::assertCount($count, $root->filter('[data-balance-nav]'), $path);
        self::assertCount($count, $root->filter('.vf-card > .card-header > [data-balance-nav] > .card-header-tabs'), $path);
        self::assertCount(1, $root->filter('h1'), $path);
        self::assertCount($count, $root->filterXPath('//h1[contains(@class, "page-title")]/following::nav[@data-balance-nav]'), $path);
        self::assertCount(1, $root->filterXPath('//nav[@aria-label="Путь"]/following::h1'), $path);
        self::assertCount(0, $root->filter('.card .card'), $path);
        // Отрицательный отступ .row сразу под шапкой накрывает низ вкладок и съедает клики.
        self::assertCount(0, $root->filter('.card-header + .row'), $path);

        $sections = [
            'Баланс' => '/balance/', 'Статьи баланса' => '/balance/structure/', 'Счета учёта' => '/balance/accounts', 'Документы' => '/balance/journal',
            'Движения' => '/balance/statement', 'Периоды' => '/balance/periods',
            'Синхронизация' => '/balance/sync', 'Основные' => '/balance/setup', 'Проводки ДДС' => '/balance/cash', 'Права доступа' => '/balance/access',
        ];
        $expected = [];
        if ('/balance/' !== $path) {
            $expected[] = '/balance/';
        }
        if (parse_url($path, \PHP_URL_PATH) !== $sections[$section]) {
            $expected[] = $sections[$section];
        }
        self::assertSame($expected, $root->filter('nav[aria-label="Путь"] a')->each(static fn ($a): ?string => $a->attr('href')), $path);
        $current = $root->filter('nav[aria-label="Путь"] [aria-current="page"]');
        self::assertCount(1, $current, $path);
        self::assertSame($root->filter('h1')->text(), $current->text(), $path);
    }

    /**
     * @param list<array{string, string, string}> $lines [счёт, направление, сумма]
     */
    private function postDocument(KernelBrowser $client, string $kind, string $date, array $lines): void
    {
        self::assertSame('posted', $this->saveDocument($client, $kind, $date, $lines, ['post' => true])['status']);
    }

    /**
     * Данные острова «Документ баланса».
     *
     * @return array<string, mixed>
     */
    private function documentProps(KernelBrowser $client, string $path = '/balance/documents/new'): array
    {
        $client->request('GET', $path);
        self::assertResponseIsSuccessful($path);

        return json_decode((string) $client->getCrawler()->filter('[data-island="balance-document"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * Сохранение документа тем же запросом, что шлёт экран.
     *
     * @param list<array{string, string, string}> $lines [счёт, направление, сумма]
     * @param array<string, mixed> $over
     *
     * @return array<string, mixed>
     */
    private function saveDocument(KernelBrowser $client, string $kind, string $date, array $lines, array $over = [], ?string $id = null, ?int $expected = null): array
    {
        $props = $this->documentProps($client, '/balance/documents/'.($id ?? 'new'));
        $body = $over + [
            'requestKey' => $props['document']['requestKey'] ?? Uuid::uuid7()->toString(), 'kind' => $kind, 'date' => $date, 'reason' => 'Документ '.$kind, 'version' => null, 'post' => false, 'confirmZero' => false,
            'lines' => array_map(static fn (array $line): array => ['accountId' => $line[0], 'direction' => $line[1], 'amount' => $line[2]], $lines),
        ];
        $client->jsonRequest(null === $id ? 'POST' : 'PUT', '/api/balance/documents'.(null === $id ? '' : '/'.$id), $body, ['HTTP_X_CSRF_TOKEN' => $props['csrfToken']]);
        self::assertResponseStatusCodeSame($expected ?? (null === $id ? 201 : 200));

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return array{string,string} */
    private function accounts(string $companyId): array
    {
        $assetArticle = BalanceCategoryBuilder::aBalanceCategory()->withCompanyId($companyId)->withName('Деньги')->build();
        $assetArticle->setKind('article');
        $passiveArticle = BalanceCategoryBuilder::aBalanceCategory()->withIndex(2)->withCompanyId($companyId)->withName('Капитал')->withType(BalanceCategoryType::PASSIVE)->build();
        $passiveArticle->setKind('article');
        $asset = BalanceAccountBuilder::aBalanceAccount()->withCompanyId($companyId)->withArticleId($assetArticle->getId())->build();
        $passive = BalanceAccountBuilder::aBalanceAccount()->withCompanyId($companyId)->withArticleId($passiveArticle->getId())->withCode('EQUITY')->withName('Внесенный капитал')->build();
        foreach ([$assetArticle, $passiveArticle, $asset, $passive] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        return [$asset->getId(), $passive->getId()];
    }

    /** @return array<string, mixed> */
    private function api(KernelBrowser $client, string $url): array
    {
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /** @return array{HTTP_X_CSRF_TOKEN:string} */
    private function screenHeaders(KernelBrowser $client, string $screen): array
    {
        $crawler = $client->request('GET', '/balance/'.$screen);
        self::assertResponseIsSuccessful();
        $props = json_decode((string) $crawler->filter('[data-island="balance-'.$screen.'"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);

        return ['HTTP_X_CSRF_TOKEN' => $props['csrfToken']];
    }

    private function configure(KernelBrowser $client): void
    {
        $client->jsonRequest('POST', '/api/balance/setup', ['currency' => 'RUB', 'startDate' => '2026-08-01'], $this->screenHeaders($client, 'setup'));
        self::assertResponseIsSuccessful();
    }

    private function loginOwner(KernelBrowser $client): string
    {
        $user = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $id = $company->getId();
        self::assertNotNull($id);

        return $id;
    }
}
