<?php

declare(strict_types=1);

namespace App\Tests\Integration\Balance;

use App\Balance\Application\BalanceLedgerService;
use App\Balance\Application\CashPostingSettings;
use App\Balance\Entity\BalanceAccessGrant;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Facade\BalanceFacade;
use App\Balance\Security\BalanceAccess;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Facade\CashFacade;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Company\Facade\CompanyFacade;
use App\Shared\Service\ActiveCompanyService;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class CashPostingSettingsTest extends IntegrationTestCase
{
    private BalanceAccess $rights;
    private Company $company;
    private string $id;
    private string $actor;
    private BalanceLedgerService $ledger;
    private CashPostingSettings $settings;
    private CashFacade $cash;
    /** @var array<string,string> */
    private array $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        $user = UserBuilder::aUser()->withIndex(61501)->build();
        $this->company = CompanyBuilder::aCompany()->withIndex(61501)->withOwner($user)->build();
        $this->em->persist($user);
        $this->em->persist($this->company);
        $this->em->flush();
        $this->id = (string) $this->company->getId();
        $this->actor = (string) $user->getId();
        $this->cash = self::getContainer()->get(CashFacade::class);
        $access = $this->rights = $this->access($user);
        $balance = self::getContainer()->get(BalanceFacade::class);
        $this->ledger = new BalanceLedgerService($this->connection, $access);
        $this->ledger->configureBook($this->id, 'RUB', '2024-01-01', $this->actor);
        $balance->ensureStandardChart($this->id);
        $this->accounts = $this->connection->fetchAllKeyValue('SELECT code,id FROM balance_accounts WHERE company_id=?', [$this->id]);
        $this->settings = new CashPostingSettings($this->connection, $access, $balance, $this->cash, self::getContainer()->get(\App\Balance\Application\BalanceStructureService::class), self::getContainer()->get(\App\Company\Facade\CounterpartyFacade::class), self::getContainer()->get(\App\Finance\Facade\PLCategoryFacade::class));
    }

    private function access(User $user): BalanceAccess
    {
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $active = $this->createMock(ActiveCompanyService::class);
        $active->method('getActiveCompany')->willReturn($this->company);

        return new BalanceAccess($security, self::getContainer()->get(CompanyFacade::class), $this->connection, $active);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testSyncHidesStoresWithoutMarketplaceReadAndRequiresWriteForRetry(bool $canRead): void
    {
        $this->openBook();
        $connection = \App\Tests\Builders\MoySklad\MoySkladConnectionBuilder::aConnection()->withCompanyId($this->id)->build();
        $this->em->persist($connection);
        $this->em->flush();
        $snapshot = \App\Tests\Builders\MoySklad\MoySkladStockSnapshotBuilder::aSnapshot()->withTenant($this->id, $connection->getId())->build();
        $this->em->persist($snapshot);
        $this->em->flush();
        $this->connection->insert('moysklad_store_balance_runs', [
            'company_id' => $this->id, 'connection_id' => $connection->getId(), 'snapshot_id' => $snapshot->getId(),
            'valuation_date' => '2026-09-21', 'status' => 'valued', 'attempts' => 1, 'created_at' => '2026-09-21 22:30:00.123',
        ]);
        $this->connection->insert('balance_audit_events', [
            'id' => \Ramsey\Uuid\Uuid::uuid7()->toString(), 'company_id' => $this->id, 'object_type' => 'cash_sync',
            'object_id' => \Ramsey\Uuid\Uuid::uuid7()->toString(), 'action' => 'processed', 'changes' => '{"result":"Проведено"}',
            'created_at' => '2026-09-22 00:30:00',
        ]);
        $container = self::getContainer();
        $active = $this->createStub(ActiveCompanyService::class);
        $active->method('getActiveCompany')->willReturn($this->company);
        $sync = $container->get(\App\Balance\Application\BalanceSync::class);
        $stores = $container->get(\App\MoySklad\Facade\MoySkladFacade::class);
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => match ($attribute) {
            \App\Company\Security\ModuleAccess::FINANCE_WRITE => true,
            \App\Company\Security\ModuleAccess::MARKETPLACE_READ => $canRead,
            default => false,
        });
        $read = new \App\Balance\Controller\Api\Sync\ReadSyncController($active, $this->rights, $sync, $security, $stores, $container->get(\App\Balance\Infrastructure\Query\LedgerQuery::class), $container->get(\App\Balance\Application\SyncOverview::class), $this->cash);
        $result = json_decode((string) $read(new \Symfony\Component\HttpFoundation\Request())->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($canRead, $result['readStores']);
        self::assertFalse($result['writeStores']);
        self::assertSame($canRead ? [$connection->getId()] : [], array_column($result['stores'], 'connection'));
        self::assertSame($canRead ? ['2026-09-22 01:30:00.123', '2026-09-22 00:30:00'] : ['2026-09-22 00:30:00'], array_column($result['history'], 'created_at'));
        $retry = new \App\Balance\Controller\Api\Sync\RetrySyncController($active, $this->rights, $sync, $security, $stores, $this->connection);
        $this->expectException(AccessDeniedException::class);
        $retry(new \Symfony\Component\HttpFoundation\Request([], ['kind' => 'store', 'id' => \Ramsey\Uuid\Uuid::uuid7()->toString()]));
    }

    public function testPresetUsesCodesBeforeNamesAndDoesNotTouchManualRules(): void
    {
        $typed = new \App\Cash\Entity\Transaction\CashflowCategory(\Ramsey\Uuid\Uuid::uuid7()->toString(), $this->company);
        $typed->setName('Вклад')->setOperationType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::INFLOW)->assignGroupCode('FIN_IN_OWNER_CONTRIBUTION');
        $custom = new \App\Cash\Entity\Transaction\CashflowCategory(\Ramsey\Uuid\Uuid::uuid7()->toString(), $this->company);
        $custom->setName('Взнос собственника')->setOperationType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::INFLOW);
        $money = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->build()->getMoneyAccount();
        foreach ([$typed, $custom, $money] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $catalog = new \App\Balance\Application\CashPresetCatalog(self::getContainer()->get(CompanyFacade::class), $this->cash, new \App\Balance\Application\CashPreset(dirname(__DIR__, 3).'/config'), $this->settings, new \App\Balance\Infrastructure\Query\LedgerQuery($this->connection), self::getContainer()->get(\App\Finance\Facade\PLCategoryFacade::class), self::getContainer()->get(\App\Company\Facade\CounterpartyFacade::class));
        $plan = $catalog->build($this->id);
        $key = 'category:in:'.$typed->getId();
        $other = 'category:in:'.$custom->getId();
        self::assertSame($this->accounts['ACC_CONTRIBUTED'], $plan['suggestions'][$key]);
        self::assertArrayNotHasKey($other, $plan['suggestions']);
        self::assertSame([$this->accounts['ACC_CONTRIBUTED']], $plan['rows'][$other]['options']);
        self::assertArrayHasKey('money:'.$money->getId(), $plan['suggestions']);
        self::assertSame(0, $this->settings->read($this->id)['revision']);
        $this->settings->save($this->id, $this->actor, 0, ['money:'.$money->getId() => $this->accounts['ACC_ACQUIRING']]);
        self::assertArrayNotHasKey('money:'.$money->getId(), $catalog->build($this->id)['suggestions']);
        self::assertNull($custom->getGroupCode());
    }

    public function testPreviewRejectsStalePaymentAndAppliesOnceWithoutPosting(): void
    {
        $typed = new \App\Cash\Entity\Transaction\CashflowCategory(\Ramsey\Uuid\Uuid::uuid7()->toString(), $this->company);
        $typed->setName('Вклад')->setOperationType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::INFLOW)->assignGroupCode('FIN_IN_OWNER_CONTRIBUTION');
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withAmount('123.45')->withDirection(CashDirection::INFLOW)->withCashflowCategory($typed)->build();
        $tx->getMoneyAccount()->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01', new \DateTimeZone('UTC')))->setOpeningBalance('17.00');
        foreach ([$typed, $tx->getMoneyAccount(), $tx] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $query = new \App\Balance\Infrastructure\Query\LedgerQuery($this->connection);
        $catalog = new \App\Balance\Application\CashPresetCatalog(self::getContainer()->get(CompanyFacade::class), $this->cash, new \App\Balance\Application\CashPreset(dirname(__DIR__, 3).'/config'), $this->settings, $query, self::getContainer()->get(\App\Finance\Facade\PLCategoryFacade::class), self::getContainer()->get(\App\Company\Facade\CounterpartyFacade::class));
        $action = new \App\Balance\Application\CashPresetAction($catalog, $this->settings, $this->cash, $query);
        $changes = $catalog->build($this->id)['suggestions'];
        $preview = $action->preview($this->id, $changes);
        self::assertCount(1, $preview['openings']);
        self::assertSame('123.45', $preview['inflow']);
        self::assertSame(1, $preview['ready']);
        self::assertSame(0, $this->settings->read($this->id)['revision']);
        $this->connection->update('cash_transaction', ['amount' => '90.00'], ['company_id' => $this->id, 'id' => $tx->getId()]);
        try {
            $action->apply($this->id, $this->actor, 0, $changes, $preview['digest']);
            self::fail('Изменились операции.');
        } catch (BalanceLedgerException $e) {
            self::assertSame(409, $e->statusCode);
        }
        $fresh = $action->preview($this->id, $changes);
        $action->apply($this->id, $this->actor, 0, $changes, $fresh['digest']);
        $saved = $this->settings->read($this->id);
        self::assertEquals($changes, $saved['rules']);
        self::assertNull($saved['owner']);
        self::assertSame([], $catalog->build($this->id)['suggestions']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM balance_cash_sources WHERE company_id=?', [$this->id]));
        $action->undo($this->id, $this->actor, 1);
        self::assertSame([], $this->settings->read($this->id)['rules']);
        self::assertSame(2, $this->settings->read($this->id)['revision']);
    }

    public function testManualCatalogRuleBeforeFirstPaymentAndUnknownParty(): void
    {
        $custom = new \App\Cash\Entity\Transaction\CashflowCategory(\Ramsey\Uuid\Uuid::uuid7()->toString(), $this->company);
        $custom->setName('Свой платёж')->setOperationType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::OUTFLOW);
        $this->em->persist($custom);
        $this->em->flush();
        $key = 'category:out:'.$custom->getId();
        $this->settings->save($this->id, $this->actor, 0, [$key => $this->accounts['ACC_AP_SUPPLIERS']]);
        self::assertSame($this->accounts['ACC_AP_SUPPLIERS'], $this->settings->read($this->id)['rules'][$key]);
        foreach (['category:in:'.$custom->getId(), 'party:'.\Ramsey\Uuid\Uuid::uuid7()->toString().':out:'.$custom->getId(), 'category:out:'.\Ramsey\Uuid\Uuid::uuid7()->toString()] as $invalid) {
            try {
                $this->settings->save($this->id, $this->actor, 1, [$invalid => $this->accounts['ACC_AR_OTHER']]);
                self::fail('Нет допустимого ключа в компании.');
            } catch (BalanceLedgerException) {
                self::assertSame(1, $this->settings->read($this->id)['revision']);
            }
        }
    }

    public function testMarketplaceRequiresAnExplicitPartyForItsPayoutAccount(): void
    {
        $party = \App\Tests\Builders\Company\CounterpartyBuilder::aCounterparty()->withCompany($this->company)->withIndex(61501)->build();
        $custom = new \App\Cash\Entity\Transaction\CashflowCategory(\Ramsey\Uuid\Uuid::uuid7()->toString(), $this->company);
        $custom->setName('Выплаты')->setOperationType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::INFLOW)->assignGroupCode('OP_IN_CUSTOMERS');
        $this->em->persist($custom);
        $this->em->persist($party);
        $this->em->flush();
        $key = 'party:'.$party->getId().':in:'.$custom->getId();
        $this->settings->save($this->id, $this->actor, 0, [$key => $this->accounts['ACC_AR_WB']]);
        self::assertSame($this->accounts['ACC_AR_WB'], $this->settings->read($this->id)['rules'][$key]);
        $this->expectException(BalanceLedgerException::class);
        $this->settings->save($this->id, $this->actor, 1, ['category:in:'.$custom->getId() => $this->accounts['ACC_AR_WB']]);
    }

    public function testPresetExcludesForeignPaymentsAndReusesExistingAccount(): void
    {
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withCurrency('USD')->build();
        $tx->getMoneyAccount()->setCurrency('USD')->setName('Валютный');
        $money = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->build()->getMoneyAccount();
        $custom = new \App\Cash\Entity\Transaction\CashflowCategory(\Ramsey\Uuid\Uuid::uuid7()->toString(), $this->company);
        $custom->setName('Взнос собственника')->setOperationType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::INFLOW)->assignGroupCode((string) $custom->getId());
        foreach ([$tx->getMoneyAccount(), $tx, $money, $custom] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $query = new \App\Balance\Infrastructure\Query\LedgerQuery($this->connection);
        $catalog = new \App\Balance\Application\CashPresetCatalog(self::getContainer()->get(CompanyFacade::class), $this->cash, new \App\Balance\Application\CashPreset(dirname(__DIR__, 3).'/config'), $this->settings, $query, self::getContainer()->get(\App\Finance\Facade\PLCategoryFacade::class), self::getContainer()->get(\App\Company\Facade\CounterpartyFacade::class));
        $action = new \App\Balance\Application\CashPresetAction($catalog, $this->settings, $this->cash, $query);
        $key = 'money:'.$money->getId();
        $changes = [$key => 'create'];
        $preview = $action->preview($this->id, $changes);
        self::assertSame(0, $preview['missing']);
        self::assertSame(1, $preview['outside']);
        $created = $this->accounts['ACC_MAIN_BANK'];
        $this->connection->update('balance_accounts', ['code' => 'DDS_'.$money->getId()], ['company_id' => $this->id, 'id' => $created]);
        $plan = $catalog->build($this->id);
        self::assertTrue($plan['rows']['category:in:'.$custom->getId()]['hint']);
        self::assertSame([$key => $created], $plan['suggestions']);
        self::assertFalse($plan['rows'][$key]['create']);
        $this->expectException(BalanceLedgerException::class);
        $action->preview($this->id, $changes);
    }

    public function testOwnerAndRevisionProtectSettingsAndAudit(): void
    {
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withDirection(CashDirection::INFLOW)->build();
        $this->em->persist($tx->getMoneyAccount());
        $this->em->persist($tx);
        $this->em->flush();
        $other = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->build()->getMoneyAccount();
        $other->setName('Резерв');
        $this->em->persist($other);
        $this->em->flush();
        $money = 'money:'.$tx->getMoneyAccount()->getId();
        $bank = $this->accounts['ACC_MAIN_BANK'];
        $this->settings->save($this->id, $this->actor, 0, [$money => $bank, 'unused' => '']);
        self::assertSame([$money => $bank], $this->settings->read($this->id)['rules']);
        foreach ([['money:'.$other->getId() => $bank], ['money:foreign' => $bank], [$money => $this->accounts['ACC_RETAINED']], ['tx:foreign' => $bank], ['category:in:foreign' => $this->accounts['ACC_SHORT_LOANS']], [$money => 'foreign'], []] as $change) {
            try {
                $this->settings->save($this->id, $this->actor, 1, $change, [] === $change ? true : null);
                self::fail('Недопустимое назначение или включение без открытия.');
            } catch (BalanceLedgerException $e) {
                self::assertSame(422, $e->statusCode);
            }
        }
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM balance_audit_events WHERE company_id=? AND action='cash_settings'", [$this->id]));
        try {
            $this->settings->save($this->id, $this->actor, 0, []);
            self::fail('Устаревшая ревизия.');
        } catch (BalanceLedgerException $e) {
            self::assertSame(409, $e->statusCode);
        }
    }

    public function testGrantsDoNotMakeMemberAnOwner(): void
    {
        $user = UserBuilder::aUser()->withIndex(61502)->build();
        $this->em->persist($user);
        $this->em->persist(CompanyMemberBuilder::aMember()->withCompany($this->company)->withUser($user)->build());
        $this->em->persist(new BalanceAccessGrant($this->id, (string) $user->getId(), true, true));
        $this->em->flush();
        $settings = new CashPostingSettings($this->connection, $this->access($user), self::getContainer()->get(BalanceFacade::class), $this->cash, self::getContainer()->get(\App\Balance\Application\BalanceStructureService::class), self::getContainer()->get(\App\Company\Facade\CounterpartyFacade::class), self::getContainer()->get(\App\Finance\Facade\PLCategoryFacade::class));
        $this->expectException(AccessDeniedException::class);
        $settings->save($this->id, (string) $user->getId(), 0, []);
    }

    private function openBook(): void
    {
        $id = $this->ledger->saveDraft($this->id, $this->actor, 'initial', 'opening', '2024-01-01', 'Открытие', []);
        $this->ledger->post($this->id, $this->actor, $id, 1, true);
    }

    public function testEnableDisableAndPreview(): void
    {
        $this->openBook();
        $this->settings->save($this->id, $this->actor, 0, [], true);
        self::assertSame($this->actor, $this->settings->read($this->id)['owner']);
        $this->settings->save($this->id, $this->actor, 1, [], false);
        self::assertNull($this->settings->read($this->id)['owner']);
        $choices = $this->settings->choices($this->id);
        $source = ['id' => 'tx', 'transactionId' => 'tx', 'targetTransactionId' => null, 'issue' => null, 'date' => '2024-01-01', 'inflow' => false, 'currency' => 'RUB', 'amount' => '10.00', 'accountId' => 'a', 'targetId' => 'b', 'counterpartyId' => null, 'parts' => []];
        $rules = ['money:a' => $this->accounts['ACC_MAIN_BANK'], 'money:b' => $this->accounts['ACC_MAIN_REGISTER']];
        self::assertSame(['decrease', 'increase'], array_column(CashPostingSettings::preview($source, 'RUB', $rules, $choices), 'direction'));
        $source['targetId'] = null;
        $source['parts'] = [['categoryId' => 'p', 'amount' => '6.00'], ['categoryId' => 'q', 'amount' => '4.00']];
        $rules['category:out:p'] = $this->accounts['ACC_AP_SUPPLIERS'];
        $rules['category:out:q'] = $this->accounts['ACC_SHORT_LOANS'];
        self::assertCount(3, CashPostingSettings::preview($source, 'RUB', $rules, $choices));
        foreach ([['issue' => 'Неоднозначно'], ['currency' => 'EUR'], ['accountId' => 'unknown']] as $invalid) {
            try {
                CashPostingSettings::preview($invalid + $source, 'RUB', $rules, $choices);
                self::fail('Ожидался отказ.');
            } catch (BalanceLedgerException $e) {
                self::assertSame(422, $e->statusCode);
            }
        }
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM balance_operations WHERE company_id=?', [$this->id]));
    }

    public function testOutboxFollowsCommitAndProcessingIsIdempotent(): void
    {
        $this->openBook();
        $this->settings->save($this->id, $this->actor, 0, [], true);
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withDirection(CashDirection::INFLOW)->build();
        $this->em->persist($tx->getMoneyAccount());
        $this->em->persist($tx);
        $this->em->flush();
        $id = (string) $tx->getId();
        $row = fn () => $this->connection->fetchAssociative('SELECT * FROM balance_cash_sources WHERE company_id=? AND source_id=?', [$this->id, $id]) ?: throw new \LogicException('Отсутствует задание ДДС.');
        self::assertNotNull($row()['due']);
        $sync = new \App\Balance\Application\BalanceSync($this->connection, new \App\Balance\Infrastructure\Query\LedgerQuery($this->connection), $this->cash, $this->rights);
        self::assertSame(1, $sync->cash($this->id, '2024-12-31')['counts']['queued']);
        self::assertSame([], $sync->cash($this->id, '2024-01-01')['items']);
        $processor = self::getContainer()->get(\App\Balance\Application\ProcessCashPostingAction::class);
        $processor($this->id, $id);
        self::assertNotNull($row()['failure']);
        self::assertSame('setup', $sync->cash($this->id, '2024-12-31')['items'][0]->status);
        self::assertCount(1, $sync->history($this->id));
        $eventId = (string) $this->connection->fetchOne("SELECT id FROM balance_audit_events WHERE company_id=? AND object_type='cash_sync'", [$this->id]);
        self::assertSame('7', $eventId[14]);
        self::assertSame([], $sync->history($this->actor));
        self::assertSame(0, $sync->retry($this->id, $this->actor, $this->actor));
        self::assertSame(1, $sync->retry($this->id, $this->actor, $id));
        self::assertSame(0, $sync->retry($this->id, $this->actor, null));
        $processor($this->id, $id);
        self::assertNotNull($row()['failure']);
        $source = $this->cash->balanceSources($this->id, '2024-01-01', '2024-12-31', $id)[0];
        $this->settings->save($this->id, $this->actor, 1, [
            'money:'.$source['accountId'] => $this->accounts['ACC_MAIN_BANK'],
            CashPostingSettings::keys($source)[0][0] => $this->accounts['ACC_SHORT_LOANS'],
        ], null, $id);
        $processor($this->id, $id);
        $first = $row()['document_id'];
        self::assertNotNull($first);
        self::assertSame(1, $sync->cash($this->id, '2024-12-31')['counts']['posted']);
        self::assertSame(0, $sync->cash($this->id, '2024-01-01')['counts']['posted']);
        $processor($this->id, $id);
        self::assertSame($first, $row()['document_id']);
        $this->connection->beginTransaction();
        $this->connection->update('cash_transaction', ['amount' => '101.00'], ['company_id' => $this->id, 'id' => $id]);
        self::assertNotNull($row()['due']);
        $this->connection->rollBack();
        self::assertNull($row()['due']);
        $this->connection->update('cash_transaction', ['amount' => '201.00'], ['company_id' => $this->id, 'id' => $id]);
        $processor($this->id, $id);
        self::assertNotSame($first, $row()['document_id']);
        $this->connection->update('cash_transaction', ['occurred_at' => '2099-01-01'], ['company_id' => $this->id, 'id' => $id]);
        $processor($this->id, $id);
        self::assertNull($row()['document_id']);
        self::assertNull($row()['fingerprint']);
        self::assertStringStartsWith('2099-01-01', (string) $row()['due']);
        $this->connection->update('cash_transaction', ['occurred_at' => '2024-01-15'], ['company_id' => $this->id, 'id' => $id]);
        $processor($this->id, $id);
        self::assertNotNull($row()['document_id']);
        self::assertNotNull($row()['fingerprint']);
        $account = ['company_id' => $this->id, 'id' => $source['accountId']];
        $this->connection->update('money_account', ['opening_balance_date' => '2024-01-10'], $account);
        $this->connection->update('cash_transaction', ['occurred_at' => '2024-01-05'], ['company_id' => $this->id, 'id' => $id]);
        $processor($this->id, $id);
        self::assertNull($row()['document_id']);
        $this->connection->update('money_account', ['opening_balance_date' => '2024-01-01'], $account);
        $processor($this->id, $id);
        self::assertNotNull($row()['document_id']);
        $this->connection->update('cash_transaction', ['deleted_at' => '2024-01-20'], ['company_id' => $this->id, 'id' => $id]);
        $processor($this->id, $id);
        self::assertNull($row()['document_id']);
        self::assertSame(9, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM balance_operations WHERE company_id=?', [$this->id]));
    }

    public function testLossOfOwnershipStopsAutomation(): void
    {
        $this->openBook();
        $this->settings->save($this->id, $this->actor, 0, [], true);
        $newOwner = UserBuilder::aUser()->withIndex(61503)->build();
        $this->em->persist($newOwner);
        $this->company->setUser($newOwner);
        $this->em->flush();
        $processor = self::getContainer()->get(\App\Balance\Application\ProcessCashPostingAction::class);
        $processor($this->id, $this->actor);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM balance_audit_events WHERE company_id=? AND changes->>'reason'='access_revoked'", [$this->id]));
        self::assertNull($this->settings->read($this->id)['owner']);
    }

    public function testHistoryPreviewStalenessRepeatAndClose(): void
    {
        $this->openBook();
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withDirection(CashDirection::INFLOW)->withOccurredAt(new \DateTimeImmutable('2024-01-01'))->build();
        $this->em->persist($tx->getMoneyAccount());
        $this->em->persist($tx);
        $this->em->flush();
        $id = (string) $tx->getId();
        $source = $this->cash->balanceSources($this->id, '2024-01-01', '2024-01-01', $id)[0];
        $this->settings->save($this->id, $this->actor, 0, [
            'money:'.$source['accountId'] => $this->accounts['ACC_MAIN_BANK'],
            CashPostingSettings::keys($source)[0][0] => $this->accounts['ACC_SHORT_LOANS'],
        ], true, $id);
        $query = self::getContainer()->get(\App\Balance\Infrastructure\Query\LedgerQuery::class);
        $history = new \App\Balance\Application\CashReconciliation($this->connection, $this->access($this->company->getUser() ?? throw new \LogicException()), $this->settings, $query, $this->cash);
        $before = $history->report($this->id, '2024-01-31');
        self::assertSame(1, $before['missing']);
        self::assertFalse($before['matched']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM balance_cash_sources WHERE company_id=?', [$this->id]));
        $this->connection->update('cash_transaction', ['amount' => '15.12'], ['company_id' => $this->id, 'id' => $id]);
        try {
            $history->apply($this->id, $this->actor, '2024-01-31', $before['digest']);
            self::fail('Сумма изменилась.');
        } catch (BalanceLedgerException $e) {
            self::assertSame(409, $e->statusCode);
        }
        $access = $this->access($this->company->getUser() ?? throw new \LogicException());
        $checks = new \App\Balance\Application\PeriodChecks($this->connection, $query, $history, self::getContainer()->get(\App\Balance\Application\AccrualReconciliation::class));
        $preview = $checks->inspect($this->id, '2024-01-01', '2024-01-01');
        self::assertFalse($preview['checks']['cash']);
        self::assertNull($preview['cash']);
        $cash = $checks->inspect($this->id, '2024-01-01', '2024-01-01', true)['cash'];
        self::assertNotNull($cash);
        self::assertSame(1, $cash['missing']);
        $period = new \App\Balance\Application\BalancePeriodAction($this->connection, $access, $checks);
        try {
            $period($this->id, $this->actor, '2024-01-01', true, 'Проверка');
            self::fail('Не все платежи проведены.');
        } catch (BalanceLedgerException $e) {
            self::assertStringContainsString('ДДС', $e->getMessage());
        }
        $preview = $history->report($this->id, '2024-01-31');
        self::assertSame(1, $history->apply($this->id, $this->actor, '2024-01-31', $preview['digest']));
        $processor = self::getContainer()->get(\App\Balance\Application\ProcessCashPostingAction::class);
        $processor($this->id, $id);
        $after = $history->report($this->id, '2024-01-31');
        self::assertTrue($after['matched']);
        self::assertSame(0, $after['missing']);
        self::assertSame(0, $history->apply($this->id, $this->actor, '2024-01-31', $after['digest']));
        $period($this->id, $this->actor, '2024-01-01', true, 'Проверка');
        $this->connection->update('cash_transaction', ['deleted_at' => '2024-02-01'], ['company_id' => $this->id, 'id' => $id]);
        $processor($this->id, $id);
        $failed = $history->report($this->id, '2024-01-31');
        self::assertSame(1, $failed['missing']);
        self::assertStringContainsString('Период закрыт', $failed['issues'][$id]);
        self::assertSame([], $failed['ready']);
        $period($this->id, $this->actor, '2024-01-01', false, 'Разрешено исправление');
        $retry = $history->report($this->id, '2024-01-31');
        self::assertSame(1, $history->apply($this->id, $this->actor, '2024-01-31', $retry['digest']));
        $processor($this->id, $id);
        self::assertTrue($history->report($this->id, '2024-01-31')['matched']);
    }

    public function testPilotTransferProducesOneDocumentAndReconcilesBothAccounts(): void
    {
        $bank = $this->accounts['ACC_MAIN_BANK'];
        $cash = $this->accounts['ACC_MAIN_REGISTER'];
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withAmount('25.12')->asTransfer();
        $out = $builder->build();
        $in = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withAmount('25.12')->asTransfer()->withDirection(CashDirection::INFLOW)->build();
        $out->getMoneyAccount()->setOpeningBalance('100.00');
        $in->getMoneyAccount()->setName('Вторая касса');
        $this->em->persist($out->getMoneyAccount());
        $this->em->persist($in->getMoneyAccount());
        $this->em->flush();
        $initial = $this->ledger->saveDraft($this->id, $this->actor, 'initial', 'opening', '2024-01-01', 'Открытие', [
            ['accountId' => $bank, 'direction' => 'increase', 'amount' => '100'],
            ['accountId' => $this->accounts['ACC_CONTRIBUTED'], 'direction' => 'increase', 'amount' => '100'],
        ]);
        $this->ledger->post($this->id, $this->actor, $initial, 1);
        $this->settings->save($this->id, $this->actor, 0, [
            'money:'.$out->getMoneyAccount()->getId() => $bank,
            'money:'.$in->getMoneyAccount()->getId() => $cash,
        ], true);
        $transfer = new \App\Cash\Entity\Transfer\CashTransfer(\Ramsey\Uuid\Uuid::uuid7()->toString(), $this->company, $out, $in, 'pilot');
        foreach ([$out, $in, $transfer] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->connection->executeStatement("UPDATE balance_cash_sources SET due=CURRENT_TIMESTAMP - interval '1 second' WHERE company_id=?", [$this->id]);
        $bus = $this->createMock(\Symfony\Component\Messenger\MessageBusInterface::class);
        $jobs = [];
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$jobs): \Symfony\Component\Messenger\Envelope {
            $jobs[] = $message;

            return new \Symfony\Component\Messenger\Envelope($message);
        });
        $worker = new \Symfony\Component\Messenger\Worker(['async_pipeline' => $this->createMock(\Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface::class)], $bus);
        self::assertFalse($this->connection->isTransactionActive());
        $dispatch = new \App\Balance\EventListener\DispatchCashPostings($this->connection, $bus, new \Psr\Log\NullLogger());
        $dispatch(new \Symfony\Component\Messenger\Event\WorkerRunningEvent($worker, true));
        self::assertNotEmpty($jobs);
        $handler = self::getContainer()->get(\App\Balance\MessageHandler\PostCashMessageHandler::class);
        foreach ($jobs as $job) {
            self::assertInstanceOf(\App\Balance\Message\PostCashMessage::class, $job);
            $handler($job);
            $handler($job);
        }
        $report = self::getContainer()->get(\App\Balance\Application\CashReconciliation::class)->report($this->id, '2024-01-31');
        self::assertTrue($report['matched']);
        self::assertSame(1, $report['total']);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM balance_operations WHERE company_id=?', [$this->id]));
        self::assertEqualsCanonicalizing(['74.88', '25.12'], array_column($report['accounts'], 'actual'));
        $this->connection->update('money_account', ['opening_balance_date' => '2024-02-01'], ['company_id' => $this->id, 'id' => $in->getMoneyAccount()->getId()]);
        $where = ['company_id' => $this->id, 'source_id' => $transfer->getId()];
        self::assertNotNull($this->connection->fetchOne('SELECT due FROM balance_cash_sources WHERE company_id=? AND source_id=?', array_values($where)));
        $this->connection->update('balance_cash_sources', ['failure' => 'Период закрыт', 'due' => null], $where);
        $retry = self::getContainer()->get(\App\Balance\Application\CashReconciliation::class)->report($this->id, '2024-01-31');
        self::assertSame([$transfer->getId()], $retry['ready']);
        $this->connection->update('balance_cash_sources', ['due' => '2024-01-31'], $where);
        $handler(new \App\Balance\Message\PostCashMessage($this->id, (string) $transfer->getId()));
        $report = self::getContainer()->get(\App\Balance\Application\CashReconciliation::class)->report($this->id, '2024-01-31');
        self::assertSame('100.00', $report['accounts'][0]['actual']);
        self::assertFalse($report['matched']);
        self::assertStringContainsString('Перевод ДДС', $report['issues'][$transfer->getId()]);
    }

    public function testUnmappedBalanceMoneyCannotPassReconciliation(): void
    {
        $id = $this->ledger->saveDraft($this->id, $this->actor, 'opening', 'opening', '2024-01-01', 'Остатки', [
            ['accountId' => $this->accounts['ACC_MAIN_REGISTER'], 'direction' => 'increase', 'amount' => '10'],
            ['accountId' => $this->accounts['ACC_CONTRIBUTED'], 'direction' => 'increase', 'amount' => '10'],
        ]);
        $this->ledger->post($this->id, $this->actor, $id, 1);
        $report = self::getContainer()->get(\App\Balance\Application\CashReconciliation::class)->report($this->id, '2024-01-31');
        self::assertFalse($report['matched']);
        self::assertFalse($report['openingOk']);
        self::assertSame('10.00', $report['accounts'][0]['initial']);
    }

    public function testLaterOpeningAndForeignAccountDoNotPreventReconciliation(): void
    {
        $this->openBook();
        $account = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->build()->getMoneyAccount();
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2024-06-01'))->setOpeningBalance('100.00');
        $fx = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withCurrency('USD')->build();
        $fx->getMoneyAccount()->setName('Валютный')->setCurrency('USD');
        foreach ([$account, $fx->getMoneyAccount(), $fx] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->settings->save($this->id, $this->actor, 0, ['money:'.$account->getId() => $this->accounts['ACC_MAIN_BANK']], true);
        $history = self::getContainer()->get(\App\Balance\Application\CashReconciliation::class);
        $first = $history->report($this->id, '2024-01-31');
        self::assertTrue($first['matched']);
        self::assertSame(1, $first['outside']);
        $beforeOpeningEntry = $history->report($this->id, '2024-06-01');
        self::assertFalse($beforeOpeningEntry['matched']);
        $doc = $this->ledger->saveDraft($this->id, $this->actor, 'later', 'operation', '2024-06-01', 'Ввод ДДС '.$account->getId(), [
            ['accountId' => $this->accounts['ACC_MAIN_BANK'], 'direction' => 'increase', 'amount' => '100'],
            ['accountId' => $this->accounts['ACC_CONTRIBUTED'], 'direction' => 'increase', 'amount' => '100'],
        ]);
        $this->ledger->post($this->id, $this->actor, $doc, 1);
        $later = $history->report($this->id, '2024-06-01');
        self::assertTrue($later['matched']);
        self::assertFalse($later['manual']);
    }

    public function testFundingReceiptRetriesEarlierFailedOutflow(): void
    {
        $this->openBook();
        $this->settings->save($this->id, $this->actor, 0, [], true);
        $in = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withDirection(CashDirection::INFLOW)->build();
        $out = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($in->getMoneyAccount())->withOccurredAt(new \DateTimeImmutable('2024-01-16'))->build();
        foreach ([$in->getMoneyAccount(), $in, $out] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->settings->save($this->id, $this->actor, 1, ['money:'.$in->getMoneyAccount()->getId() => $this->accounts['ACC_MAIN_BANK']]);
        foreach ($this->cash->balanceSources($this->id, '2024-01-01', '2024-01-31') as $i => $source) {
            $this->settings->save($this->id, $this->actor, $i + 2, [CashPostingSettings::keys($source)[0][0] => $this->accounts['ACC_SHORT_LOANS']], null, $source['id']);
        }
        $process = self::getContainer()->get(\App\Balance\Application\ProcessCashPostingAction::class);
        $process($this->id, (string) $out->getId());
        $process($this->id, (string) $in->getId());
        $process($this->id, (string) $out->getId());
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(document_id) FROM balance_cash_sources WHERE company_id=?', [$this->id]));
    }

    public function testExchangeNeedsExplicitMatchingPostedBookSide(): void
    {
        $this->openBook();
        $out = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withCurrency('USD')->withAmount('10')->asTransfer()->build();
        $out->getMoneyAccount()->setCurrency('USD')->setName('Валютный');
        $in = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withAmount('900')->asTransfer()->withDirection(CashDirection::INFLOW)->build();
        $transfer = new \App\Cash\Entity\Transfer\CashTransfer(\Ramsey\Uuid\Uuid::uuid7()->toString(), $this->company, $out, $in, 'fx', '90', 'USD', 'RUB', $out->getOccurredAt(), \App\Cash\Entity\Transfer\CashTransfer::RATE_SOURCE_MANUAL_EFFECTIVE);
        foreach ([$out->getMoneyAccount(), $in->getMoneyAccount(), $out, $in, $transfer] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->settings->save($this->id, $this->actor, 0, ['money:'.$in->getMoneyAccount()->getId() => $this->accounts['ACC_MAIN_BANK']], true);
        $history = self::getContainer()->get(\App\Balance\Application\CashReconciliation::class);
        $before = $history->report($this->id, '2024-01-31');
        self::assertSame(1, $before['missing']);
        self::assertSame([], $before['ready']);
        self::assertStringContainsString('Обмен ДДС '.$transfer->getId(), $before['issues'][$transfer->getId()]);
        $doc = $this->ledger->saveDraft($this->id, $this->actor, 'exchange', 'operation', '2024-01-15', 'Обмен ДДС '.$transfer->getId(), [
            ['accountId' => $this->accounts['ACC_MAIN_BANK'], 'direction' => 'increase', 'amount' => '900'],
            ['accountId' => $this->accounts['ACC_AP_OTHER'], 'direction' => 'increase', 'amount' => '900'],
        ]);
        $this->ledger->post($this->id, $this->actor, $doc, 1);
        $after = $history->report($this->id, '2024-01-31');
        self::assertSame(0, $after['missing']);
        self::assertTrue($after['matched']);
        self::assertFalse($after['manual']);
    }
}
