<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Company\Entity\User;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Enum\PLFlow;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * Карточка операции ДДС для React-острова: варианты формы, чтение, создание и правка.
 */
final class CashTransactionCardApiTest extends WebTestCaseBase
{
    private const string URL = '/api/cash/transactions';

    private ProjectDirection $project;
    private FinancialResponsibilityCenter $center;

    public function testFormReturnsOnlyOwnOptions(): void
    {
        $client = static::createClient();
        [, $foreign] = $this->seedCompany(9501);
        $this->category($foreign, 9501, 'Чужая');
        [$owner, $company, $account] = $this->seedCompany(9502);
        $group = $this->category($company, 9502, 'Офис');
        $leaf = $this->category($company, 9502, 'Аренда', 2)->setParent($group);
        $this->em()->flush();
        $this->em()->clear();
        $this->login($client, $owner, $company);

        $form = $this->getJson($client, self::URL.'/form');

        self::assertSame((new \DateTimeImmutable('today'))->format('Y-m-d'), $form['default_date']);
        self::assertSame([['id' => $account->getId(), 'name' => $account->getName(), 'currency' => 'RUB', 'is_default' => $account->isDefault()]], $form['accounts']);
        self::assertSame([
            ['id' => $group->getId(), 'name' => 'Офис', 'level' => 1, 'parent_id' => null, 'flow' => 'out', 'disabled' => true],
            ['id' => $leaf->getId(), 'name' => 'Аренда', 'level' => 2, 'parent_id' => $group->getId(), 'flow' => 'out', 'disabled' => false],
        ], $form['categories']);
        self::assertSame([['id' => $this->project->getId(), 'name' => 'Общий', 'level' => 1, 'parent_id' => null, 'disabled' => false]], $form['projects']);
        self::assertSame([['id' => $this->center->getId(), 'label' => sprintf('%s [%s]', FinancialResponsibilityCenter::NAME_GENERAL, FinancialResponsibilityCenter::CODE_GENERAL)]], $form['responsibility_centers']);
    }

    public function testCardShowsDetailsDocumentsAndActions(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9503);
        $group = $this->category($company, 9503, 'Офис');
        $leaf = $this->category($company, 9503, 'Аренда', 2)->setParent($group);
        $counterparty = CounterpartyBuilder::aCounterparty()->withIndex(9503)->withCompany($company)->withName('Арендодатель')->asArchived()->build();
        $this->em()->persist($counterparty);
        $tx = $this->tx($company, $account, 1, $leaf)
            ->setCounterparty($counterparty)
            ->setProjectDirection($this->project)
            ->setResponsibilityCenterId($this->center->getId())
            ->setDescription('Аренда за июль')
            ->setImportSource('alfa')
            ->setExternalId('ext-1');
        $this->attachDocument($tx, '600.10', 1);
        $this->attachDocument($tx, '100.20', 2);
        $this->em()->flush();
        $this->em()->clear();
        $this->login($client, $owner, $company);

        $card = $this->getJson($client, self::URL.'/'.$tx->getId());

        self::assertSame($tx->getId(), $card['id']);
        self::assertSame('2026-07-18', $card['occurred_at']);
        self::assertSame('OUTFLOW', $card['direction']);
        self::assertSame('1000.00', $card['amount']);
        self::assertSame('RUB', $card['currency']);
        self::assertSame(['id' => $account->getId(), 'name' => $account->getName()], $card['account']);
        self::assertSame('Аренда за июль', $card['description']);
        self::assertSame(['id' => $counterparty->getId(), 'name' => 'Арендодатель', 'is_archived' => true], $card['counterparty']);
        self::assertSame(['id' => $this->project->getId(), 'name' => 'Общий'], $card['project']);
        self::assertSame($this->center->getId(), $card['responsibility_center']['id']);
        self::assertFalse($card['responsibility_center']['is_archived']);
        self::assertSame(['id' => $leaf->getId(), 'name' => 'Аренда'], $card['category']);
        self::assertSame([['category_id' => $leaf->getId(), 'path' => ['Офис', 'Аренда'], 'amount' => '1000.00']], $card['splits']);
        self::assertSame(['label' => 'Банковская выписка (Альфа-Банк)', 'from_bank' => true], $card['source']);
        self::assertSame(['600.10', '100.20'], array_column($card['documents'], 'amount'));
        self::assertSame(['allocated' => '700.30', 'unallocated' => '299.70', 'state' => 'partial'], $card['pnl']);
        self::assertNull($card['transfer_id']);
        self::assertNull($card['deleted_at']);
        self::assertSame(['edit' => true, 'delete' => true, 'restore' => false, 'create_document' => ['allowed' => true, 'reason' => null]], $card['actions']);
    }

    /** @param list<string> $amounts */
    #[DataProvider('pnlStates')]
    public function testPnlStateFollowsTheRest(int $index, array $amounts, string $state, string $rest): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany($index);
        $tx = $this->tx($company, $account, 1);
        foreach ($amounts as $i => $amount) {
            $this->attachDocument($tx, $amount, $i + 1);
        }
        $this->em()->flush();
        $this->em()->clear();
        $this->login($client, $owner, $company);

        $pnl = $this->getJson($client, self::URL.'/'.$tx->getId())['pnl'];

        self::assertSame([$state, $rest], [$pnl['state'], $pnl['unallocated']]);
    }

    /** @return iterable<string, array{int, list<string>, string, string}> */
    public static function pnlStates(): iterable
    {
        yield 'нет документов' => [9511, [], 'none', '1000.00'];
        yield 'полностью' => [9512, ['1000.00'], 'full', '0.00'];
        yield 'превышение' => [9513, ['1000.00', '49.50'], 'over', '-49.50'];
    }

    public function testDeletedAndTransferAreReadOnly(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9504);
        $deleted = $this->tx($company, $account, 1);
        $deleted->markDeleted(null);
        [$source, $transfer] = $this->transfer($company, $account, 9504);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $card = $this->getJson($client, self::URL.'/'.$deleted->getId());
        self::assertNotNull($card['deleted_at']);
        self::assertSame(['edit' => false, 'delete' => false, 'restore' => true, 'create_document' => null], $card['actions']);

        $card = $this->getJson($client, self::URL.'/'.$source->getId());
        self::assertSame($transfer->getId(), $card['transfer_id']);
        self::assertSame(['edit' => false, 'delete' => false, 'restore' => false, 'create_document' => null], $card['actions']);

        foreach ([$deleted, $source] as $tx) {
            $this->call($client, 'PUT', self::URL.'/'.$tx->getId(), $this->values($account));
            self::assertResponseStatusCodeSame(422);
            self::assertSame('domain_rule_violated', $this->decode($client)['error']['code']);
        }
        $this->em()->clear();
        self::assertSame(['1000.00', '1000.00'], array_map(fn (CashTransaction $tx): string => $this->reload($tx)->getAmount(), [$deleted, $source]));
    }

    public function testForeignOperationIs404ForReadAndUpdate(): void
    {
        $client = static::createClient();
        [, $foreignCompany, $foreignAccount] = $this->seedCompany(9505);
        $foreign = $this->tx($foreignCompany, $foreignAccount, 1);
        [$owner, $company, $account] = $this->seedCompany(9506);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        foreach ([(string) $foreign->getId(), Uuid::uuid7()->toString()] as $id) {
            foreach (['GET' => null, 'PUT' => $this->values($account)] as $method => $json) {
                $this->call($client, $method, self::URL.'/'.$id, $json);
                self::assertResponseStatusCodeSame(404, $method);
                self::assertSame('cash_transaction_not_found', $this->decode($client)['error']['code']);
            }
        }
        $this->em()->clear();
        self::assertSame('1000.00', $this->reload($foreign)->getAmount());
    }

    /** Ссылка на чужой справочник (данные испорчены в обход приложения) не раскрывает его названий. */
    public function testForeignReferencesAreNotDisclosed(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9530);
        [, $foreign, $foreignAccount] = $this->seedCompany(9531);
        $own = $this->category($company, 9530, 'Аренда');
        $alien = $this->category($foreign, 9531, 'Чужая статья');
        $party = CounterpartyBuilder::aCounterparty()->withIndex(9531)->withCompany($foreign)->withName('Чужой контрагент')->build();
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $foreign, 'Чужой проект');
        $this->em()->persist($party);
        $this->em()->persist($project);
        $tx = $this->tx($company, $account, 1, $own);
        $this->em()->flush();
        $db = $this->em()->getConnection();
        $db->update('cash_transaction', ['counterparty_id' => $party->getId(), 'project_direction_id' => $project->getId(), 'cashflow_category_id' => $alien->getId()], ['id' => $tx->getId()]);
        $db->update('cash_transaction_split', ['cashflow_category_id' => $alien->getId()], ['cash_transaction_id' => $tx->getId()]);
        $this->em()->clear();
        $this->login($client, $owner, $company);

        $card = $this->getJson($client, self::URL.'/'.$tx->getId());

        self::assertSame([null, null, null], [$card['counterparty'], $card['project'], $card['category']]);
        self::assertSame([['Статья недоступна']], array_column($card['splits'], 'path'));
        self::assertStringNotContainsString('Чуж', json_encode($card, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));

        // Чужой счёт и чужой родитель своей статьи.
        $db->update('cash_transaction', ['money_account_id' => $foreignAccount->getId()], ['id' => $tx->getId()]);
        $db->update('cash_transaction_split', ['cashflow_category_id' => $own->getId()], ['cash_transaction_id' => $tx->getId()]);
        $db->update('cashflow_categories', ['parent_id' => $alien->getId()], ['id' => $own->getId()]);
        $card = $this->getJson($client, self::URL.'/'.$tx->getId());
        self::assertSame('Счёт недоступен', $card['account']['name']);
        self::assertSame([['Аренда']], array_column($card['splits'], 'path'));
    }

    public function testAccessFollowsFinanceModule(): void
    {
        $client = static::createClient();
        [, $company, $account] = $this->seedCompany(9507);
        $tx = $this->tx($company, $account, 1);
        $member = UserBuilder::aUser()->withIndex(9508)->withRoles(['ROLE_COMPANY_USER'])->build();
        $this->em()->persist($member);
        $this->em()->persist(CompanyMemberBuilder::aMember()->withCompany($company)->withUser($member)->withRole(CompanyMember::ROLE_OPERATOR)->withAccessRole(null)->build());
        $this->em()->flush();
        $this->login($client, $member, $company);
        $accountUrl = '/api/cash/accounts/'.$account->getId();
        foreach (['export', $account->getId().'/daily'] as $path) {
            $client->request('GET', '/api/cash/account-balances/'.$path.'?from=2025-01-01&to=2025-01-02');
            self::assertResponseStatusCodeSame(403);
        }
        foreach ([['GET', '/api/cash/accounts'], ['POST', '/api/cash/accounts'], ['PUT', $accountUrl], ['POST', $accountUrl.'/close'], ['POST', $accountUrl.'/reopen']] as [$method,$path]) {
            $this->call($client, $method, $path, 'GET' === $method ? null : ['name' => 'Test', 'type' => 'cash', 'currency' => 'RUB', 'opening_balance' => '0', 'is_default' => false, 'opening_balance_date' => '2025-01-01']);
            self::assertResponseStatusCodeSame(403, $path);
        }

        $url = self::URL.'/'.$tx->getId();
        foreach ([['GET', self::URL.'/form'], ['GET', $url], ['POST', self::URL], ['PUT', $url]] as [$method, $path]) {
            $this->call($client, $method, $path, 'GET' === $method ? null : $this->values($account));
            self::assertResponseStatusCodeSame(403, $method.' '.$path);
            self::assertSame('access_denied', $this->decode($client)['error']['code']);
        }
    }

    public function testCreateSavesNormalizedAmountAndRepeatsByKey(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9521);
        $category = $this->category($company, 9521, 'Аренда');
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $key = Uuid::uuid7()->toString();
        $values = ['idempotency_key' => $key, 'amount' => "1\u{a0}500,5", 'description' => 'Счёт 7', 'cashflow_category_id' => $category->getId()] + $this->values($account);

        for ($i = 0; $i < 2; ++$i) {
            $this->call($client, 'POST', self::URL, $values);
            self::assertResponseStatusCodeSame(201, (string) $client->getResponse()->getContent());
            self::assertSame(['id' => $key], $this->decode($client));
        }
        // Та же сумма, записанная иначе, — тот же повтор.
        $this->call($client, 'POST', self::URL, ['amount' => '1500.50'] + $values);
        self::assertResponseStatusCodeSame(201);

        foreach ([['amount' => '1700'], ['occurred_at' => '2026-07-19'], ['direction' => 'INFLOW'], ['description' => 'Другое'], ['cashflow_category_id' => null]] as $changed) {
            $this->call($client, 'POST', self::URL, $changed + $values);
            self::assertResponseStatusCodeSame(409, (string) json_encode($changed));
            $error = $this->decode($client)['error'];
            self::assertSame('cash_transaction_already_saved', $error['code']);
            self::assertStringContainsString('18.07.2026, расход 1500.50 RUB', $error['message']);
        }

        // Автоправило сменило статью после записи: честный повтор остаётся повтором.
        $this->em()->getConnection()->executeStatement('UPDATE cash_transaction SET cashflow_category_id = NULL WHERE id = ?', [$key]);
        $this->call($client, 'POST', self::URL, $values);
        self::assertResponseStatusCodeSame(201);

        self::assertSame([['id' => $key, 'amount' => '1500.50', 'direction' => 'OUTFLOW']], $this->em()->getConnection()->fetchAllAssociative(
            'SELECT id, amount, direction FROM cash_transaction WHERE company_id = ?',
            [$company->getId()],
        ));
    }

    /** @param array<string, mixed> $changed */
    #[DataProvider('invalidValues')]
    public function testInvalidFieldsAre422WithFieldAndNothingIsSaved(int $index, array $changed, string $field): void
    {
        $client = static::createClient();
        [, $foreignCompany, $foreignAccount] = $this->seedCompany($index + 100);
        $foreignCategory = $this->category($foreignCompany, $index + 100, 'Чужая');
        $foreignCounterparty = CounterpartyBuilder::aCounterparty()->withIndex($index)->withCompany($foreignCompany)->build();
        $this->em()->persist($foreignCounterparty);
        $foreign = [
            'money_account_id' => $foreignAccount->getId(),
            'cashflow_category_id' => $foreignCategory->getId(),
            'counterparty_id' => $foreignCounterparty->getId(),
            'project_direction_id' => $this->project->getId(),
            'responsibility_center_id' => $this->center->getId(),
        ];
        [$owner, $company, $account] = $this->seedCompany($index);
        $tx = $this->tx($company, $account, 1);
        $this->em()->flush();
        $this->login($client, $owner, $company);
        foreach ($changed as $key => $value) {
            $changed[$key] = 'чужой' === $value ? $foreign[$key] : $value;
        }
        $values = $changed + $this->values($account);

        foreach (['POST' => self::URL, 'PUT' => self::URL.'/'.$tx->getId()] as $method => $url) {
            $this->call($client, $method, $url, 'POST' === $method ? $values + ['idempotency_key' => Uuid::uuid7()->toString()] : $values);
            self::assertResponseStatusCodeSame(422, $method.' '.$client->getResponse()->getContent());
            $error = $this->decode($client)['error'];
            self::assertSame('validation_failed', $error['code']);
            self::assertArrayHasKey($field, $error['fields'] ?? [], (string) json_encode($error, \JSON_UNESCAPED_UNICODE));
        }
        self::assertSame(['1000.00'], $this->em()->getConnection()->fetchFirstColumn('SELECT amount FROM cash_transaction WHERE company_id = ?', [$company->getId()]));
    }

    /** @return iterable<string, array{int, array<string, mixed>, string}> */
    public static function invalidValues(): iterable
    {
        yield 'пустая сумма' => [9531, ['amount' => ''], 'amount'];
        yield 'ноль' => [9532, ['amount' => '0'], 'amount'];
        yield 'три знака' => [9533, ['amount' => '10.555'], 'amount'];
        yield 'нет даты' => [9534, ['occurred_at' => null], 'occurredAt'];
        yield 'дата не ISO' => [9535, ['occurred_at' => '18.07.2026'], 'occurredAt'];
        yield 'направление' => [9536, ['direction' => 'SIDEWAYS'], 'direction'];
        yield 'нет счёта' => [9537, ['money_account_id' => null], 'moneyAccount'];
        yield 'чужой счёт' => [9538, ['money_account_id' => 'чужой'], 'moneyAccount'];
        yield 'чужая статья' => [9539, ['cashflow_category_id' => 'чужой'], 'cashflowCategory'];
        yield 'чужой контрагент' => [9540, ['counterparty_id' => 'чужой'], 'counterpartyId'];
        yield 'чужой проект' => [9541, ['project_direction_id' => 'чужой'], 'projectDirection'];
        yield 'чужой ЦФО' => [9542, ['responsibility_center_id' => 'чужой'], 'responsibilityCenterId'];
    }

    public function testCreateRequiresKey(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9522);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        foreach ([null, 'не-uuid'] as $key) {
            $this->call($client, 'POST', self::URL, ['idempotency_key' => $key] + $this->values($account));
            self::assertResponseStatusCodeSame(422);
            self::assertArrayHasKey('idempotencyKey', $this->decode($client)['error']['fields']);
        }
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_transaction WHERE company_id = ?', [$company->getId()]));
    }

    public function testClosedPeriodIsRefusedForCreateAndUpdate(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9523);
        $company->setFinanceLockBefore(new \DateTimeImmutable('2026-08-01'));
        $tx = $this->tx($company, $account, 1);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        foreach (['POST' => self::URL, 'PUT' => self::URL.'/'.$tx->getId()] as $method => $url) {
            $this->call($client, $method, $url, ['idempotency_key' => Uuid::uuid7()->toString(), 'amount' => '5'] + $this->values($account));
            self::assertResponseStatusCodeSame(422, $method);
            $error = $this->decode($client)['error'];
            self::assertSame('domain_rule_violated', $error['code']);
            self::assertStringContainsString('Период закрыт', $error['message']);
        }
        self::assertSame(['1000.00'], $this->em()->getConnection()->fetchFirstColumn('SELECT amount FROM cash_transaction WHERE company_id = ?', [$company->getId()]));
    }

    public function testUpdateChangesFieldsAndKeepsArchivedCounterparty(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9524);
        $category = $this->category($company, 9524, 'Аренда');
        $counterparty = CounterpartyBuilder::aCounterparty()->withIndex(9524)->withCompany($company)->asArchived()->build();
        $this->em()->persist($counterparty);
        $tx = $this->tx($company, $account, 1)->setCounterparty($counterparty);
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $values = [
            'amount' => '5 300,50', 'direction' => 'INFLOW', 'occurred_at' => '2026-07-20', 'description' => 'Правка',
            'counterparty_id' => $counterparty->getId(), 'cashflow_category_id' => $category->getId(),
            'project_direction_id' => $this->project->getId(), 'responsibility_center_id' => $this->center->getId(),
        ] + $this->values($account);

        $this->call($client, 'PUT', self::URL.'/'.$tx->getId(), $values);

        self::assertResponseStatusCodeSame(204, (string) $client->getResponse()->getContent());
        $this->em()->clear();
        $saved = $this->reload($tx);
        self::assertSame(['5300.50', CashDirection::INFLOW, '2026-07-20', 'Правка'], [$saved->getAmount(), $saved->getDirection(), $saved->getOccurredAt()->format('Y-m-d'), $saved->getDescription()]);
        self::assertSame([$counterparty->getId(), $category->getId(), $this->project->getId(), $this->center->getId()], [$saved->getCounterparty()?->getId(), $saved->getSingleSplitCategory()?->getId(), $saved->getProjectDirection()?->getId(), $saved->getResponsibilityCenterId()]);
    }

    public function testSplitsAreReplacedAsWhole(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9528);
        $group = $this->category($company, 9528, 'Офис');
        $rent = $this->category($company, 9528, 'Аренда', 2)->setParent($group);
        $ads = $this->category($company, 9528, 'Реклама', 3);
        $tx = $this->tx($company, $account, 1, $ads);
        [$leg] = $this->transfer($company, $account, 9528);
        [, $foreign] = $this->seedCompany(9529);
        $alien = $this->category($foreign, 9529, 'Чужая');
        $this->em()->flush();
        $ids = array_map(static fn (CashflowCategory $category): string => (string) $category->getId(), ['group' => $group, 'rent' => $rent, 'ads' => $ads, 'alien' => $alien]);
        $url = self::URL.'/'.$tx->getId().'/splits';
        $rows = static fn (array ...$rows): array => ['rows' => array_map(static fn (array $row): array => ['cashflow_category_id' => $row[0], 'amount' => $row[1]], $rows)];
        $this->em()->clear();
        $this->login($client, $owner, $company);

        $this->call($client, 'PUT', $url, $rows([$ids['rent'], '600,00'], [$ids['ads'], '400.00']));
        self::assertResponseStatusCodeSame(204);
        $saved = array_column($this->getJson($client, self::URL.'/'.$tx->getId())['splits'], 'amount', 'category_id');
        self::assertEquals([$ids['rent'] => '600.00', $ids['ads'] => '400.00'], $saved);

        $this->call($client, 'PUT', $url, $rows([null, '600.00'], [$ids['ads'], '0']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['rows[0].cashflowCategoryId', 'rows[1].amount'], array_keys($this->decode($client)['error']['fields']));
        $this->call($client, 'PUT', $url, $rows(['abc', '1000.00']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['rows[0].cashflowCategoryId'], array_keys($this->decode($client)['error']['fields']));
        $this->call($client, 'PUT', $url, []);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['rows'], array_keys($this->decode($client)['error']['fields']));

        foreach ([
            'сумма' => $rows([$ids['rent'], '600.00'], [$ids['ads'], '399.99']),
            'группа' => $rows([$ids['group'], '1000.00']),
            'чужая статья' => $rows([$ids['alien'], '1000.00']),
            'повтор статьи' => $rows([$ids['ads'], '600.00'], [$ids['ads'], '400.00']),
        ] as $case => $body) {
            $this->call($client, 'PUT', $url, $body);
            self::assertResponseStatusCodeSame(422, $case);
            self::assertSame('domain_rule_violated', $this->decode($client)['error']['code'], $case);
        }
        $this->call($client, 'PUT', self::URL.'/'.$leg->getId().'/splits', $rows([$ids['ads'], '1000.00']));
        self::assertResponseStatusCodeSame(422);
        self::assertEquals($saved, array_column($this->getJson($client, self::URL.'/'.$tx->getId())['splits'], 'amount', 'category_id'));
    }

    /** Пропущенное поле — не то же, что null: неполная правка не должна молча снять статью, контрагента или описание. */
    public function testMissingFieldIsRefusedAndNothingIsCleared(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9527);
        $category = $this->category($company, 9527, 'Аренда');
        $counterparty = CounterpartyBuilder::aCounterparty()->withIndex(9527)->withCompany($company)->build();
        $this->em()->persist($counterparty);
        $tx = $this->tx($company, $account, 1, $category)->setCounterparty($counterparty)->setDescription('Прежнее');
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $values = ['cashflow_category_id' => $category->getId(), 'counterparty_id' => $counterparty->getId(), 'description' => 'Новое'] + $this->values($account);

        foreach (array_keys($values) as $missing) {
            foreach (['PUT' => self::URL.'/'.$tx->getId(), 'POST' => self::URL] as $method => $url) {
                $this->call($client, $method, $url, array_diff_key($values, [$missing => true]) + ('POST' === $method ? ['idempotency_key' => Uuid::uuid7()->toString()] : []));
                self::assertResponseStatusCodeSame(422, $method.' без '.$missing);
                self::assertSame('validation_failed', $this->decode($client)['error']['code']);
            }
        }
        $this->em()->clear();
        $saved = $this->reload($tx);
        self::assertSame([$category->getId(), $counterparty->getId(), 'Прежнее'], [$saved->getSingleSplitCategory()?->getId(), $saved->getCounterparty()?->getId(), $saved->getDescription()]);
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_transaction WHERE company_id = ?', [$company->getId()]));
    }

    public function testMultiSplitKeepsAmountButAllowsDescription(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9525);
        $a = $this->category($company, 9525, 'Аренда');
        $b = $this->category($company, 9525, 'Связь', 2);
        $tx = $this->tx($company, $account, 1);
        $tx->composeSplitsManually([
            new CashTransactionSplit($tx, $a, '600.00', CashTransactionSplitSource::MANUAL),
            new CashTransactionSplit($tx, $b, '400.00', CashTransactionSplitSource::MANUAL),
        ]);
        $this->em()->flush();
        $this->em()->clear();
        $this->login($client, $owner, $company);
        $url = self::URL.'/'.$tx->getId();
        $card = $this->getJson($client, $url);
        $amounts = array_column($card['splits'], 'amount');
        sort($amounts);
        self::assertSame(['400.00', '600.00'], $amounts);
        $values = ['cashflow_category_id' => $card['category']['id'] ?? null] + $this->values($account);

        $this->call($client, 'PUT', $url, ['amount' => '900.00'] + $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('cash_transaction_multi_split', $this->decode($client)['error']['code']);

        $this->call($client, 'PUT', $url, ['description' => 'Уточнение'] + $values);
        self::assertResponseStatusCodeSame(204, (string) $client->getResponse()->getContent());
        $this->em()->clear();
        self::assertSame(['1000.00', 'Уточнение', 2], [$this->reload($tx)->getAmount(), $this->reload($tx)->getDescription(), $this->reload($tx)->getSplits()->count()]);
    }

    public function testCardQueryCountDoesNotGrowWithDocuments(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9526);
        $one = $this->tx($company, $account, 1);
        $many = $this->tx($company, $account, 2);
        foreach ([[$one, 1], [$many, 6]] as [$tx, $documents]) {
            for ($i = 1; $i <= $documents; ++$i) {
                $n = 10 * $documents + $i;
                $counterparty = CounterpartyBuilder::aCounterparty()->withId(sprintf('29526000-0000-4000-8000-%012d', $n))->withIndex($n)->withCompany($company)->build();
                $this->em()->persist($counterparty);
                $this->attachDocument($tx, '10.00', $n)->setCounterparty($counterparty);
            }
        }
        $this->em()->flush();
        $this->em()->clear();
        $this->login($client, $owner, $company);
        $this->countQueries($client, $one); // первый запрос прогревает кэши

        self::assertSame($this->countQueries($client, $one), $this->countQueries($client, $many));
    }

    /** @return array{0: User, 1: Company, 2: MoneyAccount} */
    private function seedCompany(int $index): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(sprintf('3%04d000-0000-4000-8000-000000000001', $index))->forCompany($company)->build();
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01'));
        $this->project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Общий', ProjectDirection::CODE_GENERAL);
        $this->center = new FinancialResponsibilityCenter((string) $company->getId(), FinancialResponsibilityCenter::CODE_GENERAL, FinancialResponsibilityCenter::NAME_GENERAL);
        foreach ([$owner, $company, $account, $this->project, $this->center, new FinancialResponsibilityCenterProject((string) $company->getId(), $this->project, $this->center)] as $entity) {
            $this->em()->persist($entity);
        }

        return [$owner, $company, $account];
    }

    private function category(Company $company, int $index, string $name, int $n = 1): CashflowCategory
    {
        $category = new CashflowCategory(sprintf('5%04d000-0000-4000-8000-%012d', $index, $n), $company);
        $category->setName($name);
        $category->setOperationType(PaymentPlanType::OUTFLOW);
        $this->em()->persist($category);

        return $category;
    }

    private function tx(Company $company, MoneyAccount $account, int $n, ?CashflowCategory $category = null, bool $transfer = false, CashDirection $direction = CashDirection::OUTFLOW): CashTransaction
    {
        $builder = CashTransactionBuilder::aCashTransaction()
            ->withId(sprintf('6%s-0000-4000-8000-%012d', substr((string) $company->getId(), -7), $n))
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->withAmount('1000.00')
            ->withDirection($direction)
            ->withOccurredAt(new \DateTimeImmutable('2026-07-18'))
            ->withCashflowCategory($category);
        $tx = ($transfer ? $builder->asTransfer() : $builder)->build();
        $this->em()->persist($tx);

        return $tx;
    }

    /** @return array{CashTransaction, CashTransfer} */
    private function transfer(Company $company, MoneyAccount $account, int $index): array
    {
        $target = MoneyAccountBuilder::aMoneyAccount()->withId(sprintf('3%04d000-0000-4000-8000-000000000002', $index))->forCompany($company)->withName('Второй')->build();
        $this->em()->persist($target);
        $out = $this->tx($company, $account, 11, transfer: true);
        $in = $this->tx($company, $target, 12, transfer: true, direction: CashDirection::INFLOW);
        $transfer = new CashTransfer(Uuid::uuid7()->toString(), $company, $out, $in, 'transfer-'.$index);
        $this->em()->persist($transfer);

        return [$out, $transfer];
    }

    private function attachDocument(CashTransaction $tx, string $amount, int $n): Document
    {
        $company = $tx->getCompany();
        $category = PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid7()->toString())->forCompany($company)->withName('ОПиУ '.$n)->withFlow(PLFlow::EXPENSE)->build();
        $document = new Document(sprintf('7%s-0000-4000-8000-%012d', substr((string) $company->getId(), -7), $n), $company);
        // Карточка показывает новые документы первыми.
        $document->setDate((new \DateTimeImmutable('2026-07-18'))->modify('-'.$n.' days'));
        $operation = new DocumentOperation();
        $operation->setCategory($category);
        $operation->setAmount($amount);
        $document->addOperation($operation);
        $tx->addDocument($document);
        foreach ([$category, $operation, $document] as $entity) {
            $this->em()->persist($entity);
        }

        return $document;
    }

    /** @return array<string, mixed> */
    private function values(MoneyAccount $account): array
    {
        return ['occurred_at' => '2026-07-18', 'money_account_id' => $account->getId(), 'direction' => 'OUTFLOW', 'amount' => '1000.00', 'cashflow_category_id' => null, 'project_direction_id' => null, 'responsibility_center_id' => null, 'counterparty_id' => null, 'description' => null];
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }

    /** @param array<string, mixed>|null $json */
    private function call(KernelBrowser $client, string $method, string $url, ?array $json = null): void
    {
        $server = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')];
        if (null !== $json) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $client->request($method, $url, server: $server, content: null === $json ? null : json_encode($json, \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function getJson(KernelBrowser $client, string $url): array
    {
        $client->request('GET', $url);
        self::assertResponseIsSuccessful((string) $client->getResponse()->getContent());

        return $this->decode($client);
    }

    private function countQueries(KernelBrowser $client, CashTransaction $tx): int
    {
        $client->enableProfiler();
        $this->getJson($client, self::URL.'/'.$tx->getId());
        $profile = $client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    private function reload(CashTransaction $tx): CashTransaction
    {
        $fresh = $this->em()->find(CashTransaction::class, $tx->getId());
        self::assertInstanceOf(CashTransaction::class, $fresh);

        return $fresh;
    }

    /** @return array<string, mixed> */
    private function decode(KernelBrowser $client): array
    {
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
