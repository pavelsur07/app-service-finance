<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashCategorySuggestion;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * GET /api/cash/transactions: страница операций ДДС для React-острова.
 */
final class CashTransactionListApiTest extends WebTestCaseBase
{
    private const URL = '/api/cash/transactions';

    public function testRefundSummaryIncludesReturnsOutsideDateFilter(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9197);
        $payment = $this->tx($company, $account, 1, '100.00', '2026-11-01', null);
        $first = $this->tx($company, $account, 2, '40.00', '2026-11-02', null, CashDirection::INFLOW);
        $last = $this->tx($company, $account, 3, '60.00', '2026-11-03', null, CashDirection::INFLOW);
        $this->attachDocument($payment, '100.00', 1);
        $this->attachDocument($first, '40.00', 2);
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $base = ['company_id' => $company->getId(), 'original_id' => $payment->getId()];
        $this->em()->getConnection()->insert('cash_refund', $base + ['refund_id' => $first->getId()]);
        $rows = array_column($this->getJson($client, self::URL)['items'], 'refund', 'id');
        self::assertSame(['status' => 'partial', 'decision' => 'pending'], $rows[$payment->getId()] ?? null);
        self::assertSame(['status' => 'refund', 'decision' => 'pending'], $rows[$first->getId()]);
        $db = $this->em()->getConnection();
        $db->insert('cash_refund', $base + ['refund_id' => $last->getId()]);
        $audit = ['company_id' => $company->getId(), 'actor_id' => $owner->getId(), 'decided_at' => '2026-11-04'];
        $db->insert('cash_refund_pl', $audit + [
            'refund_id' => $first->getId(), 'decision' => 'reverse',
            'original_document_id' => $payment->getDocuments()->get(0)?->getId(),
            'refund_document_id' => $first->getDocuments()->get(0)?->getId(),
        ]);
        $rows = array_column($this->getJson($client, self::URL)['items'], 'refund', 'id');
        self::assertSame(['status' => 'full', 'decision' => 'pending'], $rows[$payment->getId()]);
        self::assertSame('reverse', $rows[$first->getId()]['decision']);
        $this->em()->getConnection()->insert('cash_refund_pl', $audit + ['refund_id' => $last->getId(), 'decision' => 'exclude']);
        $items = $this->getJson($client, self::URL.'?dateTo=2026-11-01')['items'];
        self::assertCount(1, $items);
        self::assertSame(['status' => 'full', 'decision' => 'mixed'], $items[0]['refund']);
    }

    public function testRowCarriesReadyValuesForTheIsland(): void
    {
        $client = static::createClient();
        $em = $this->em();
        [$owner, $company, $account] = $this->seedCompany(9101);

        $allowed = $this->category($company, 9101, 'Аренда', allowPl: true);
        $counterparty = CounterpartyBuilder::aCounterparty()->withId('29101000-0000-4000-8000-000000000001')->withCompany($company)->withName('ООО Ромашка')->build();
        $project = new ProjectDirection('19101000-0000-4000-8000-000000000001', $company, 'Магазин');
        $em->persist($counterparty);
        $em->persist($project);

        $available = $this->tx($company, $account, 1, '85000.00', '2026-11-05', $allowed);
        $available->setCounterparty($counterparty);
        $available->setProjectDirection($project);
        $available->setDescription('Оплата аренды');

        $violated = $this->tx($company, $account, 2, '100.00', '2026-11-04', $allowed);
        $violated->markAsHavingViolatedDocument();

        $done = $this->tx($company, $account, 3, '300.00', '2026-11-03', $allowed);
        $this->attachDocument($done, '300.00', 1);

        $uncategorized = $this->tx($company, $account, 4, '50.00', '2026-11-02', null, CashDirection::INFLOW);
        $suggestion = new CashCategorySuggestion((string) $company->getId(), (string) $uncategorized->getId(), '79101000-0000-4000-8000-000000000001', new \DateTimeImmutable('-1 hour'));
        $suggestion->suggest((string) $allowed->getId(), 0.91, 'accepted', 'stub/categorize', 'categorize_transactions/v1', new \DateTimeImmutable());
        $em->persist($suggestion);

        $source = $this->tx($company, $account, 5, '10.00', '2026-11-01', null, CashDirection::OUTFLOW, transfer: true);
        $cash = MoneyAccountBuilder::aMoneyAccount()->withId('39101000-0000-4000-8000-000000000002')->forCompany($company)->withName('Касса')->build();
        $em->persist($cash);
        $target = $this->tx($company, $cash, 6, '10.00', '2026-11-01', null, CashDirection::INFLOW, transfer: true);
        $transfer = new CashTransfer('69101000-0000-4000-8000-000000000001', $company, $source, $target, 'transfer-9101');
        $em->persist($transfer);
        $em->flush();
        $em->clear();

        $this->login($client, $owner, $company);
        $body = $this->getJson($client, self::URL);

        $report = static::getContainer()->get(\App\Report\Cashflow\CashflowReportBuilder::class)->build(
            new \App\Report\Cashflow\CashflowReportParams($company, 'month', new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-11-30'))
        );
        $reported = $report['categoryTotals'][$allowed->getId()]['totals']['RUB'][0];
        self::assertEquals(-85400, $reported);
        // В списке дополнительно есть приток без разбивки, обе ноги перевода исключены.
        self::assertSame($body['totals'][0]['net'], bcadd((string) $reported, $uncategorized->getAmount(), 2));
        self::assertSame(1, $body['unallocated_total']);
        self::assertSame([['currency' => 'RUB', 'inflow' => '50.00', 'outflow' => '85400.00', 'net' => '-85350.00']], $body['totals']);
        self::assertSame(6, $body['total']);
        self::assertSame(1, $body['page']);
        self::assertSame(20, $body['limit']);
        $rows = array_column($body['items'], null, 'id');

        self::assertSame([
            'id' => (string) $available->getId(),
            'pnl_reason' => null,
            'center_id' => null,
            'category_id' => $allowed->getId(),
            'unallocated' => false,
            'matched_amount' => null,
            'occurred_at' => '2026-11-05',
            'amount' => '85000.00',
            'currency' => 'RUB',
            'direction' => 'OUTFLOW',
            'account' => ['id' => (string) $account->getId(), 'name' => $account->getName()],
            'categories' => ['Аренда'],
            'splits_count' => 1,
            'project' => ['id' => '19101000-0000-4000-8000-000000000001', 'name' => 'Магазин'],
            'counterparty' => ['id' => (string) $counterparty->getId(), 'name' => 'ООО Ромашка'],
            'description' => 'Оплата аренды',
            'transfer_id' => null,
            'refund' => null,
            'pnl_status' => 'available',
            'create_from' => ['allowed' => true, 'reason' => null],
            'ai_suggestion' => null,
            'ai_auto_applied_confidence' => null,
        ], $rows[(string) $available->getId()]);

        self::assertSame('violated', $rows[(string) $violated->getId()]['pnl_status']);
        self::assertSame(['allowed' => false, 'reason' => 'Сначала исправьте маппинг категорий ОПиУ'], $rows[(string) $violated->getId()]['create_from']);

        self::assertSame('done', $rows[(string) $done->getId()]['pnl_status']);
        self::assertSame(['allowed' => false, 'reason' => 'Транзакция уже полностью разнесена'], $rows[(string) $done->getId()]['create_from']);

        $uncategorizedRow = $rows[(string) $uncategorized->getId()];
        self::assertSame('unavailable', $uncategorizedRow['pnl_status']);
        self::assertSame([], $uncategorizedRow['categories']);
        self::assertSame('INFLOW', $uncategorizedRow['direction']);
        self::assertSame([
            'id' => $suggestion->getId(),
            'category_name' => 'Аренда',
            'confidence_percent' => 91,
            'needs_review' => false,
        ], $uncategorizedRow['ai_suggestion']);

        foreach ([$source, $target] as $leg) {
            self::assertSame('69101000-0000-4000-8000-000000000001', $rows[(string) $leg->getId()]['transfer_id']);
            self::assertNull($rows[(string) $leg->getId()]['create_from']);
            self::assertSame('unavailable', $rows[(string) $leg->getId()]['pnl_status']);
        }

        // Новые сверху — тот же порядок, что на HTML-странице.
        self::assertSame((string) $available->getId(), $body['items'][0]['id']);
    }

    public function testEveryFilterNarrowsTheListAndNeverLeaksAnotherCompany(): void
    {
        $client = static::createClient();
        $em = $this->em();
        [$owner, $company, $rub] = $this->seedCompany(9102);
        $usd = MoneyAccountBuilder::aMoneyAccount()->withId('39102000-0000-4000-8000-000000000002')->forCompany($company)->withName('USD')->withCurrency('USD')->build();
        $em->persist($usd);
        $parent = $this->category($company, 9102, 'Расходы');
        $child = $this->category($company, 9103, 'Аренда');
        $child->setParent($parent);
        $counterparty = CounterpartyBuilder::aCounterparty()->withId('29102000-0000-4000-8000-000000000001')->withCompany($company)->build();
        $project = new ProjectDirection('19102000-0000-4000-8000-000000000001', $company, 'Опт');
        $em->persist($counterparty);
        $em->persist($project);

        $a = $this->tx($company, $rub, 1, '100.00', '2026-10-01', $child);
        $a->setDescription('аренда офиса');
        $a->setCounterparty($counterparty);
        $a->setProjectDirection($project);
        $a->setImportSource('onec')->setExternalId('onec-external-1');
        $b = $this->tx($company, $usd, 2, '500.00', '2026-10-15', null, CashDirection::INFLOW);
        $c = $this->tx($company, $rub, 3, '1000.00', '2026-11-20', $parent);

        [, $foreignCompany, $foreignAccount] = $this->seedCompany(9104);
        $foreign = $this->tx($foreignCompany, $foreignAccount, 1, '100.00', '2026-10-01', null);
        $foreign->setDescription('аренда офиса');
        $em->flush();
        $em->clear();
        $this->login($client, $owner, $company);

        $ids = fn (string $query): array => array_column($this->getJson($client, self::URL.'?'.$query)['items'], 'id');
        $id = static fn (CashTransaction $tx): string => (string) $tx->getId();

        self::assertSame(['RUB', 'USD'], array_column($this->getJson($client, self::URL)['totals'], 'currency'));
        self::assertSame([$id($a)], $ids('importSource=onec'));
        self::assertEqualsCanonicalizing([$id($a), $id($b), $id($c)], $ids(''));
        self::assertSame([$id($b), $id($a)], $ids('dateFrom=2026-10-01&dateTo=2026-10-31'));
        self::assertSame([$id($b)], $ids('accountId=39102000-0000-4000-8000-000000000002'));
        self::assertSame([$id($c)], $ids('categoryId='.$parent->getId()));
        self::assertSame([$id($c), $id($a)], $ids('categoryId='.$parent->getId().'&includeChildren=1'));
        // Контракт страницы и экспорта — только `1`: иначе список и XLS по одной ссылке разошлись бы.
        self::assertSame([$id($c)], $ids('categoryId='.$parent->getId().'&includeChildren=true'));
        self::assertSame([$id($a)], $ids('counterpartyId='.$counterparty->getId()));
        self::assertSame([$id($b)], $ids('direction=INFLOW'));
        self::assertSame([$id($b)], $ids('currency=USD'));
        self::assertSame([$id($b)], $ids('amountMin=200&amountMax=600'));
        self::assertSame([$id($a)], $ids('q=аренда'));
        self::assertSame([$id($a)], $ids('projectIds=19102000-0000-4000-8000-000000000001'));
        // Разбор как у страницы и экспорта: пробелы вокруг и пустые элементы списка допустимы.
        self::assertSame([$id($a)], $ids('projectIds='.rawurlencode(' 19102000-0000-4000-8000-000000000001, ,')));
        self::assertSame([], $ids('centerIds=19102000-0000-4000-8000-0000000000ff'));
        // Пустые параметры — «без фильтра», как в адресе HTML-страницы после «Сбросить».
        self::assertCount(3, $ids('accountId=&q=&currency='));
        self::assertNotContains($id($foreign), $ids('q=аренда'));
        self::assertSame([], $ids('accountId='.$foreignAccount->getId()));
    }

    public function testSearchQueueAndExport(): void
    {
        $client = static::createClient();
        [$owner,$company,$account] = $this->seedCompany(9130);
        $company->setFinanceLockBefore(new \DateTimeImmutable('2026-03-01'));
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->withName('ДПД')->build();
        $party->assignTaxIds('1234567890', null);
        $party->setManualDisplayName('Курьер');
        $this->em()->persist($party);
        $tx = $this->tx($company, $account, 1, '148500.00', '2026-01-02', null);
        $tx->setCounterparty($party);
        $tx->setDescription('Доставка 5%_\\');
        foreach ([CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED] as $i => $code) {
            $cat = $this->category($company, 9131 + $i, $code);
            CashflowCategory::isSystemCode($code) ? $cat->markAsSystem($code) : $cat->setSystemCode($code);
            $this->tx($company, $account, 2 + $i, '148500.50', '2026-02-01', $cat);
        }
        $this->tx($company, $account, 4, '12.00', '2026-02-01', $this->category($company, 9133, 'Прочие'))->setDescription('Другое');
        $this->em()->flush();
        $this->login($client, $owner, $company);
        foreach (['дпд', 'курьер', '1234567890', 'доста', '%', '_', '\\', '148500,00'] as $term) {
            self::assertSame([$tx->getId()], array_column($this->getJson($client, self::URL.'?q='.urlencode($term))['items'], 'id'), $term);
        }
        $filters = ['onlyUnallocated' => '1', 'q' => '148 500', 'sort' => 'amount', 'dir' => 'asc'];
        $page = $this->getJson($client, self::URL.'?'.http_build_query($filters));
        self::assertSame(3, $page['unallocated_total']);
        self::assertSame([true, true, true], array_column($page['items'], 'unallocated'));
        $export = $this->em()->getRepository(CashTransaction::class)->iterateByCompanyWithFilters($company, $filters);
        self::assertSame(['148500.00', '148500.50', '148500.50'], array_column($page['items'], 'amount'));
        self::assertSame(array_column($page['items'], 'amount'), array_column([...$export], 'amount'));
        self::assertSame([], $this->getJson($client, self::URL.'?q=absent')['totals']);
    }

    public function testMatchedPartsAndGroupTotals(): void
    {
        $client = static::createClient();
        [$owner,$company,$account] = $this->seedCompany(9140);
        $parent = $this->category($company, 9140, 'Группа');
        $a = $this->category($company, 9141, 'А');
        $b = $this->category($company, 9142, 'Б');
        $a->setParent($parent);
        $b->setParent($parent);
        $tx = $this->tx($company, $account, 1, '100.00', '2026-02-01', null);
        $tx->replaceSplits([
            new \App\Cash\Entity\Transaction\CashTransactionSplit($tx, $a, '10.00', \App\Cash\Enum\Transaction\CashTransactionSplitSource::MANUAL),
            new \App\Cash\Entity\Transaction\CashTransactionSplit($tx, $b, '90.00', \App\Cash\Enum\Transaction\CashTransactionSplitSource::MANUAL),
        ]);
        $this->tx($company, $account, 2, '30.00', '2026-02-02', $a);
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $read = fn (string $q): array => $this->getJson($client, self::URL.'?sort=amount&dir=asc&'.$q);
        $leaf = $read('categoryId='.strtoupper((string) $a->getId()));
        self::assertSame(['10.00', '30.00'], array_column($leaf['items'], 'matched_amount'));
        self::assertSame('40.00', $leaf['totals'][0]['outflow']);
        $group = $read('categoryId='.strtoupper((string) $parent->getId()).'&includeChildren=1&limit=1');
        self::assertSame('130.00', $group['totals'][0]['outflow']);
        self::assertSame($read('')['totals'], $group['totals']);
        self::assertSame('130.00', bcadd($leaf['totals'][0]['outflow'], $read('categoryId='.$b->getId())['totals'][0]['outflow'], 2));
    }

    public function testPagination(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9105);
        for ($day = 1; $day <= 21; ++$day) {
            $this->tx($company, $account, $day, '1.00', sprintf('2026-01-%02d', $day), null);
        }
        $this->em()->flush();
        $this->em()->clear();
        $this->login($client, $owner, $company);

        $first = $this->getJson($client, self::URL);
        self::assertCount(20, $first['items']);
        self::assertSame(21, $first['total']);

        $second = $this->getJson($client, self::URL.'?page=2');
        self::assertCount(1, $second['items']);
        self::assertSame('2026-01-01', $second['items'][0]['occurred_at']);
        self::assertSame(2, $second['page']);

        $wide = $this->getJson($client, self::URL.'?limit=200');
        self::assertCount(21, $wide['items']);
    }

    public function testSameDayRowsHaveStableOrderAcrossPages(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9106);
        foreach ([7, 3, 21, 1, 14, 9, 2, 18, 5, 11, 20, 4, 16, 8, 13, 6, 19, 10, 15, 12, 17] as $n) {
            $this->tx($company, $account, $n, '1.00', '2026-01-10', null);
        }
        $this->em()->flush();
        $this->em()->clear();
        $this->login($client, $owner, $company);

        $ids = array_merge(
            array_column($this->getJson($client, self::URL)['items'], 'id'),
            array_column($this->getJson($client, self::URL.'?page=2')['items'], 'id'),
        );

        $expected = $ids;
        rsort($expected);
        self::assertCount(21, array_unique($ids));
        self::assertSame($expected, $ids, 'одна дата — порядок по id, страницы не пересекаются');
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidInputIs422WithFields(string $query, string $field): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9106);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->request('GET', self::URL.'?'.$query);

        self::assertResponseStatusCodeSame(422);
        $body = $this->decode($client);
        self::assertSame('validation_failed', $body['error']['code']);
        self::assertIsString($body['error']['message']);
        self::assertArrayHasKey($field, $body['error']['fields'] ?? [], json_encode($body, \JSON_UNESCAPED_UNICODE) ?: '');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'неизвестное поле сортировки' => ['sort=hack', 'sort'];
        yield 'неизвестный порядок сортировки' => ['dir=random', 'dir'];
        yield 'limit больше 200' => ['limit=201', 'limit'];
        yield 'page ноль' => ['page=0', 'page'];
        yield 'неизвестная валюта' => ['currency=BTC', 'currency'];
        yield 'дата не ISO' => ['dateFrom=01.11.2026', 'dateFrom'];
        yield 'счёт не UUID' => ['accountId=abc', 'accountId'];
        yield 'направление' => ['direction=SIDEWAYS', 'direction'];
        yield 'сумма с запятой' => ['amountMin=1,5', 'amountMin'];
        yield 'проекты не UUID' => ['projectIds=abc,def', 'projectIds'];
    }

    public function testQueryCountDoesNotGrowWithRows(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9107);
        $category = $this->category($company, 9107, 'Аренда', allowPl: true);
        $ids = [(string) $company->getId(), (string) $account->getId(), (string) $category->getId()];
        $seed = function (int $from, int $to) use ($ids): void {
            // После clear() прежние объекты отсоединены — берём свежие.
            $company = $this->em()->find(Company::class, $ids[0]);
            $account = $this->em()->find(MoneyAccount::class, $ids[1]);
            $category = $this->em()->find(CashflowCategory::class, $ids[2]);
            self::assertNotNull($company);
            self::assertNotNull($account);
            self::assertNotNull($category);
            for ($i = $from; $i <= $to; ++$i) {
                $counterparty = CounterpartyBuilder::aCounterparty()->withId(sprintf('29107000-0000-4000-8000-%012d', $i))->withIndex($i)->withCompany($company)->build();
                $project = new ProjectDirection(sprintf('19107000-0000-4000-8000-%012d', $i), $company, 'Проект '.$i);
                $this->em()->persist($counterparty);
                $this->em()->persist($project);
                $tx = $this->tx($company, $account, $i, '300.00', '2026-11-01', $category);
                $tx->setCounterparty($counterparty);
                $tx->setProjectDirection($project);
                $this->attachDocument($tx, '100.00', $i);
            }
            $this->em()->flush();
            $this->em()->clear();
        };

        $seed(1, 2);
        $this->login($client, $owner, $company);
        $this->countQueries($client);
        $forTwo = $this->countQueries($client);

        $seed(3, 12);
        $forTwelve = $this->countQueries($client);

        self::assertSame($forTwo, $forTwelve, sprintf('2 строки — %d запросов, 12 строк — %d: N+1.', $forTwo, $forTwelve));
    }

    public function testMemberWithoutFinanceAccessGets403InApiFormat(): void
    {
        $client = static::createClient();
        [, $company] = $this->seedCompany(9108);
        $member = UserBuilder::aUser()->withIndex(9109)->withRoles(['ROLE_COMPANY_USER'])->build();
        $this->em()->persist($member);
        $this->em()->persist(CompanyMemberBuilder::aMember()->withCompany($company)->withUser($member)->withRole(CompanyMember::ROLE_OPERATOR)->withAccessRole(null)->build());
        $this->em()->flush();
        $this->login($client, $member, $company);

        $client->request('GET', self::URL);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('access_denied', $this->decode($client)['error']['code']);
    }

    public function testUnknownCashApiPathIs404InApiFormat(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9110);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->request('GET', '/api/cash/transactions/not-a-route/really');

        self::assertResponseStatusCodeSame(404);
        self::assertSame('not_found', $this->decode($client)['error']['code']);
    }

    /**
     * @return array{0: User, 1: Company, 2: MoneyAccount}
     */
    private function seedCompany(int $index): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId(sprintf('3%04d000-0000-4000-8000-000000000001', $index))
            ->forCompany($company)
            ->withName('Расчётный '.$index)
            ->build();
        foreach ([$owner, $company, $account] as $entity) {
            $this->em()->persist($entity);
        }

        return [$owner, $company, $account];
    }

    private function category(Company $company, int $index, string $name, bool $allowPl = false): CashflowCategory
    {
        $category = new CashflowCategory(sprintf('5%04d000-0000-4000-8000-0000000000ab', $index), $company);
        $category->setName($name);
        $category->setOperationType(PaymentPlanType::OUTFLOW);
        $category->setAllowPlDocument($allowPl);
        $this->em()->persist($category);

        return $category;
    }

    private function tx(
        Company $company,
        MoneyAccount $account,
        int $n,
        string $amount,
        string $date,
        ?CashflowCategory $category,
        CashDirection $direction = CashDirection::OUTFLOW,
        bool $transfer = false,
    ): CashTransaction {
        $builder = CashTransactionBuilder::aCashTransaction()
            ->withId(sprintf('6%s-0000-4000-8000-%012d', substr((string) $company->getId(), -7), $n))
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->withAmount($amount)
            ->withCurrency($account->getCurrency())
            ->withDirection($direction)
            ->withOccurredAt(new \DateTimeImmutable($date))
            ->withCashflowCategory($category);
        $tx = ($transfer ? $builder->asTransfer() : $builder)->build();
        $this->em()->persist($tx);

        return $tx;
    }

    private function attachDocument(CashTransaction $tx, string $amount, int $n): void
    {
        $company = $tx->getCompany();
        $plCategory = PLCategoryBuilder::aPLCategory()->forCompany($company)->withName('ОПиУ '.$tx->getId())->withFlow(PLFlow::EXPENSE)->build();
        $document = new Document(sprintf('7%s-0000-4000-8000-%012d', substr((string) $company->getId(), -7), $n), $company);
        $document->setDate(new \DateTimeImmutable('2026-11-01'));
        $operation = new DocumentOperation();
        $operation->setCategory($plCategory);
        $operation->setAmount($amount);
        $document->addOperation($operation);
        $tx->addDocument($document);
        foreach ([$plCategory, $operation, $document] as $entity) {
            $this->em()->persist($entity);
        }
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }

    /**
     * @return array<string, mixed>
     */
    private function getJson(KernelBrowser $client, string $url): array
    {
        $client->request('GET', $url);
        self::assertResponseIsSuccessful((string) $client->getResponse()->getContent());

        return $this->decode($client);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(KernelBrowser $client): array
    {
        self::assertStringStartsWith('application/json', (string) $client->getResponse()->headers->get('Content-Type'));
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    private function countQueries(KernelBrowser $client): int
    {
        $client->enableProfiler();
        $client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $profile = $client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }
}
