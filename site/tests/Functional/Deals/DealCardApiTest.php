<?php

declare(strict_types=1);

namespace App\Tests\Functional\Deals;

use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\CompanyTaxProfile;
use App\Company\Entity\Counterparty;
use App\Company\Entity\ProjectDirection;
use App\Company\Entity\User;
use App\Company\Enum\TaxRegime;
use App\Company\Enum\VatMode;
use App\Company\Facade\CompanyModules;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Deals\Entity\ChargeType;
use App\Deals\Entity\Deal;
use App\Deals\Entity\DealCharge;
use App\Deals\Entity\DealItem;
use App\Deals\Enum\DealItemKind;
use App\Deals\Enum\DealStatus;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLFlow;
use App\Settlement\Application\ConfigureSettlementBookAction;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Deals\ChargeTypeBuilder;
use App\Tests\Builders\Deals\DealBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Карточка сделки для React-острова: чтение, правка черновика, доступ.
 */
final class DealCardApiTest extends WebTestCaseBase
{
    private function loginMember(AccessLevel $access, bool $finance = false): void
    {
        $member = UserBuilder::aUser()->withIndex(9590)->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole('77777777-7777-4777-8777-777777779589', 'Чтение сделок', [Module::DEALS->value => $access->value] + ($finance ? [Module::FINANCE->value => AccessLevel::READ->value] : []), $this->company);
        $membership = CompanyMemberBuilder::aMember()->withCompany($this->company)->withUser($member)->withRole(CompanyMember::ROLE_OPERATOR)->withStatus(CompanyMember::STATUS_ACTIVE)->withAccessRole($role)->build();
        foreach ([$member, $role, $membership] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->client->loginUser($member);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
    }

    public function testDealsWriterCannotChangeArticles(): void
    {
        $this->open(9589);
        $category = Uuid::uuid7()->toString();
        $this->chargeType->setExpenseCategoryId($category);
        $this->loginMember(AccessLevel::WRITE);
        $type = $this->chargeType->getId();
        $token = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'deals_api')];
        $this->client->jsonRequest('PUT', '/api/deals/charge-types/'.$type, ['name' => 'Услуга', 'code' => 'SRV', 'kind' => 'service', 'expenseCategoryId' => self::UNKNOWN], $token);
        self::assertResponseIsSuccessful();
        self::assertSame($category, $this->em()->getConnection()->fetchOne('SELECT expense_category_id FROM deal_charge_types WHERE id=?', [$type]));
        $row = ['id' => Uuid::uuid7()->toString(), 'chargeTypeId' => $type, 'recognizedAt' => '2026-02-01', 'amount' => '10', 'expenseCategoryId' => self::UNKNOWN];
        self::assertArrayNotHasKey('expenseCategoryId', $this->call('POST', '/edit', ['charges' => [$row]])['charges'][0]);
    }

    public function testEditingHeaderLoadsInactiveChargeTypesTogether(): void
    {
        $this->open(9558);
        $rows = [];
        foreach (range(1, 5) as $i) {
            $type = new ChargeType(Uuid::uuid7()->toString(), $this->company, 'OLD_'.$i, 'Архив '.$i);
            $this->em()->persist($type);
            $rows[] = ['id' => Uuid::uuid7()->toString(), 'chargeTypeId' => $type->getId(), 'recognizedAt' => '2026-02-01', 'amount' => '10'];
        }
        $this->em()->flush();
        $measure = function (int $count) use ($rows): int {
            $db = $this->em()->getConnection();
            $db->executeStatement('UPDATE deal_charge_types SET is_active = true WHERE company_id = ?', [$this->company->getId()]);
            $this->call('POST', '/edit', ['charges' => array_slice($rows, 0, $count)]);
            $this->em()->getConnection()->executeStatement('UPDATE deal_charge_types SET is_active = false WHERE company_id = ?', [$this->company->getId()]);
            $this->client->enableProfiler();
            $card = $this->call('POST', '/edit', ['header' => $this->header(['title' => 'Архив '.$count])]);
            self::assertCount($count, $card['charges']);
            $profile = $this->client->getProfile();
            self::assertInstanceOf(\Symfony\Component\HttpKernel\Profiler\Profile::class, $profile);
            $collector = $profile->getCollector('db');
            self::assertInstanceOf(\Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector::class, $collector);

            return $collector->getQueryCount();
        };
        self::assertLessThanOrEqual($measure(1), $measure(5));
    }

    public function testAtomicEdit(): void
    {
        $this->open(9557);
        $id = Uuid::uuid7()->toString();
        $row = ['id' => $id, 'chargeTypeId' => $this->chargeType->getId(), 'recognizedAt' => '2026-02-01', 'amount' => '12.20', 'inputVat' => '2.20'];
        $edit = ['header' => $this->header(['title' => 'Смета']), 'terms' => ['version' => 0, 'comment' => 'Договор'], 'charges' => [$row]];
        foreach ([1, 2] as $_) {
            $card = $this->call('POST', '/edit', $edit);
            self::assertSame('Смета', $card['title']);
            self::assertSame('12.20', $card['total_direct_cost']);
            self::assertCount(1, $card['charges']);
        }
        $this->call('POST', '/edit', ['terms' => ['version' => 0, 'comment' => 'Конфликт']], 409);
        $bad = [...$row, 'id' => Uuid::uuid7()->toString(), 'amount' => '0'];
        $error = $this->call('POST', '/edit', ['header' => $this->header(), 'terms' => ['version' => 1], 'charges' => [$row, $bad]], 422);
        self::assertArrayHasKey('charges['.$bad['id'].'].amount', $error['error']['fields']);
        self::assertSame('Смета', $this->call('GET', '')['title']);
        foreach (['chargeTypeId', 'expenseCategoryId'] as $key) {
            $this->call('POST', '/edit', ['header' => $this->header(), 'terms' => ['version' => 1, 'comment' => 'Не записывать'], 'charges' => [[...$row, $key => self::UNKNOWN]]], 422);
            self::assertSame('Смета', $this->call('GET', '')['title']);
            self::assertSame('Договор', $this->call('GET', '/financials')['terms']['comment']);
        }
        self::assertSame('20.00', $this->call('POST', '/edit', ['terms' => ['version' => 1], 'charges' => [[...$row, 'amount' => '20']]])['total_direct_cost']);
        self::assertSame([], $this->call('POST', '/edit', ['charges' => []])['charges']);
        $this->call('POST', '/confirm');
        $this->client->request('GET', '/deals/'.self::DEAL.'/edit');
        self::assertResponseRedirects('/deals/'.self::DEAL.'?section=contract');
        $this->call('POST', '/edit', ['terms' => ['version' => 2]], 409);
        $this->call('POST', '/edit', ['charges' => []], 409);
    }

    public function testCreateEndpoints(): void
    {
        $this->open(9557);
        $token = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'deals_api')];
        $id = Uuid::uuid7()->toString();
        foreach ([1, 2] as $_) {
            $this->client->jsonRequest('POST', '/api/deals', $this->header(['requestId' => $id]) + ['terms' => ['version' => 0, 'comment' => 'Тест']], $token);
            self::assertResponseIsSuccessful();
            self::assertSame($id, json_decode((string) $this->client->getResponse()->getContent(), true)['id']);
        }
        $this->client->jsonRequest('POST', '/api/deals', $this->header(['requestId' => $id]) + ['terms' => ['version' => 0, 'comment' => 'Другой']], $token);
        self::assertResponseStatusCodeSame(422);
        $url = '/api/deals/charge-types';
        $body = ['code' => 'TEST_1', 'name' => 'Материал', 'kind' => 'material', 'isActive' => true];
        $this->client->jsonRequest('POST', $url, $body, $token);
        self::assertResponseIsSuccessful();
        $type = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('material', $type['kind']);
        $this->client->jsonRequest('POST', $url, $body, $token);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($type['id'], json_decode((string) $this->client->getResponse()->getContent(), true)['existingId']);
        $this->client->jsonRequest('PUT', $url.'/'.$type['id'], [...$body, 'kind' => 'goods'], $token);
        self::assertResponseIsSuccessful();
        self::assertSame('goods', json_decode((string) $this->client->getResponse()->getContent(), true)['kind']);
    }

    public function testDisabledDealsRejectFinancialWritesAndCard(): void
    {
        $this->open(9557);
        self::getContainer()->get(CompanyModules::class)->replace((string) $this->company->getId(), ['deals'], (string) $this->owner->getId());
        $this->call('GET', '', null, 403);
        $this->call('GET', '/financials', null, 403);
        $this->call('GET', '/cost-sources', null, 403);
        $this->client->request('GET', '/api/deals/financials?groupBy=customer');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/api/deals/financials');
        self::assertResponseStatusCodeSame(403);
        $this->call('POST', '/payments', ['currency' => 'RUB', 'requestId' => Uuid::uuid7()->toString(), 'cashId' => self::UNKNOWN], 403);
    }

    public function testProfitabilityGroupsBeforePagingAndKeepsPeriodAndVat(): void
    {
        $this->open(9741, Uuid::uuid7()->toString());
        $party = $this->counterparty($this->company, 9741);
        $this->deal->setCounterparty($party);
        $other = DealBuilder::aDeal()->withId(Uuid::uuid7()->toString())->withNumber('D-2')->forCompany($this->company)->build();
        $other->setCounterparty($party);
        $income = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $income->setName('Продажа')->setFlow(PLFlow::INCOME)->setType(PLCategoryType::LEAF_INPUT);
        $expense = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $expense->setName('Поставка')->setFlow(PLFlow::EXPENSE)->setType(PLCategoryType::LEAF_INPUT);
        $companyId = (string) $this->company->getId();
        foreach ([$other, $income, $expense, new CompanyTaxProfile($companyId, TaxRegime::OSNO, VatMode::GENERAL, null, new \DateTimeImmutable())] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        (self::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, (string) $this->owner->getId(), new \DateTimeImmutable('2026-01-01'));
        $original = $this->deal;
        $firstCorrection = [];
        foreach ([$this->deal, $other] as $i => $deal) {
            $this->deal = $deal;
            $day = $i ? '2026-03-10' : '2026-02-01';
            $price = $i ? '366' : '122';
            $cost = $i ? '180' : '120';
            $this->call('POST', '/items', ['requestId' => $line = Uuid::uuid7()->toString(), 'name' => 'Услуга', 'kind' => 'service', 'qty' => '1', 'price' => $price, 'plannedCost' => $i ? '200' : '90', 'vatMode' => 'included', 'vatRate' => 22]);
            $this->call('POST', '/charges', ['requestId' => Uuid::uuid7()->toString(), 'chargeTypeId' => $this->chargeType->getId(), 'recognizedAt' => $day, 'amount' => $cost, 'inputVat' => '0']);
            if ($i) {
                $this->call('POST', '/terms', ['version' => 0, 'managerId' => $this->owner->getId()]);
            }
            $this->call('POST', '/confirm');
            $this->call('POST', '/sales', ['requestId' => $sale = Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => 'А-'.$i, 'signedAt' => $day, 'recognizedAt' => $day, 'taxDate' => $day, 'dueDate' => $day, 'categoryId' => $income->getId(), 'gross' => $price, 'expenseCategoryId' => $expense->getId(), 'confirmedCost' => $cost]);
            if (0 === $i) {
                $firstCorrection = ['saleId' => $sale, 'lineAmounts' => [$line => '12.20']];
            }
        }
        $this->call('POST', '/corrections', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $sale, 'number' => 'К', 'signedAt' => '2026-04-01', 'reason' => 'Скидка', 'increase' => false, 'lineAmounts' => [$line => '24.40']]);
        $get = function (string $query): array {
            $this->client->request('GET', '/api/deals/financials?groupBy='.$query);
            self::assertResponseIsSuccessful();

            return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        };
        $report = $get('customer&asOf=2026-03-31');
        self::assertSame(1, $report['total']);
        $group = $report['items'][0];
        self::assertSame((string) $party->getId(), $group['key']);
        self::assertSame([2, 1, '400.00', '300.00', '100.00', '25.00'], [$group['deals'], $group['losses'], $group['revenue'], $group['cost'], $group['profit'], $group['margin']]);
        self::assertSame(['290.00', '110.00', '-10.00'], [$group['plan'], $group['plannedProfit'], $group['variance']]);
        self::assertSame(['-20.00', '120.00'], array_column($report['months'], 'profit'));
        $managers = $get('manager&limit=1&page=2');
        self::assertSame(2, $managers['total']);
        self::assertCount(1, $managers['items']);
        self::assertSame('80.00', $managers['totals']['profit']);
        self::assertSame('80.00', $get('manager&limit=1&page=3')['totals']['profit']);
        self::assertSame(1, $get('center')['total']);
        self::assertSame(1, $get('project')['total']);
        $loss = $get('manager&bucket=none&filter=loss')['items'][0];
        self::assertSame(self::DEAL, $loss['key']);
        self::assertSame('-20.00', $loss['margin']);
        self::assertCount(1, $loss['documents']);
        self::assertSame(0, $get('manager&bucket='.self::UNKNOWN)['total']);
        $april = $get('deal&from=2026-04-01');
        self::assertSame('-20.00', $april['totals']['profit']);
        self::assertNull($april['totals']['margin']);
        self::assertSame(['0.00', '-20.00', '0.00', 0], [$april['totals']['plan'], $april['totals']['plannedProfit'], $april['totals']['variance'], $april['totals']['missing']]);
        self::assertSame('2026-04-01', $april['items'][0]['documents'][0]['signedAt']);
        self::assertSame(['К'], array_column($april['items'][0]['documents'], 'number'));
        self::assertSame(0, $get('deal&asOf=2026-01-01')['total']);
        $this->call('POST', '/amendments', ['requestId' => Uuid::uuid7()->toString(), 'number' => 'ДС', 'signedAt' => '2026-05-01', 'reason' => 'Смена', 'version' => 1, 'changes' => ['managerId' => '']]);
        self::assertSame(2, $get('manager&asOf=2026-04-30')['total']);
        self::assertSame(1, $get('manager&asOf=2026-05-01')['total']);
        $this->client->request('GET', '/api/deals/financials?groupBy=bogus');
        self::assertResponseStatusCodeSame(422);
        $this->call('GET', '/financials?groupBy=customer', null, 422);
        self::assertContains($this->owner->getEmail(), array_column($get('manager&asOf=2026-04-30')['items'], 'label'));
        $this->deal = $original;
        $this->call('POST', '/corrections', ['requestId' => Uuid::uuid7()->toString(), 'number' => 'К-2', 'signedAt' => '2026-03-20', 'reason' => 'Скидка', 'increase' => false] + $firstCorrection);
        $march = $get('customer&from=2026-03-01&asOf=2026-03-31')['totals'];
        self::assertSame(['200.00', '90.00', '110.00', '20.00'], [$march['plan'], $march['plannedProfit'], $march['profit'], $march['variance']]);
        $company = $this->em()->getReference(Company::class, $companyId);
        self::assertInstanceOf(Company::class, $company);
        $this->company = $company;
        $this->loginMember(AccessLevel::READ, true);
        $reader = $get('manager&asOf=2026-04-30');
        self::assertCount(2, $reader['items']);
        self::assertNotContains($this->owner->getEmail(), array_column($reader['items'], 'label'));
    }

    public function testInputVatStaysInCostUntilDeductionIsConfirmed(): void
    {
        $this->open(9599);
        $this->em()->persist(new CompanyTaxProfile((string) $this->company->getId(), TaxRegime::OSNO, VatMode::GENERAL, null, new \DateTimeImmutable()));
        $this->em()->flush();
        $body = ['requestId' => Uuid::uuid7()->toString(), 'chargeTypeId' => $this->chargeType->getId(), 'recognizedAt' => '2026-02-28', 'amount' => '219600', 'inputVat' => '39600'];
        $card = $this->call('POST', '/charges', $body);
        self::assertSame('219600.00', $card['total_direct_cost']);
        self::assertSame('39600.00', $card['charges'][0]['inputVat']);
        $this->call('POST', '/charges', [...$body, 'deductibleVat' => '39600'], 422);
        $body['requestId'] = Uuid::uuid7()->toString();
        $this->call('POST', '/charges', [...$body, 'deductibleVat' => '39601'], 422);
        $card = $this->call('POST', '/charges', [...$body, 'deductibleVat' => '39600']);
        self::assertSame('399600.00', $card['total_direct_cost']);
        $summary = $this->call('GET', '/financials')['summary'];
        self::assertSame('39600.00', $summary['pending_vat']);
        self::assertTrue($summary['missing_vat_terms']);
        self::assertTrue($summary['possible_duplicate']);
        self::assertSame('0.00', $summary['cost']);
        $decision = ['chargeId' => $card['charges'][0]['id'], 'deductibleVat' => '39600'];
        $this->call('POST', '/charges/deduction', $decision);
        self::assertSame('360000.00', $this->call('POST', '/charges/deduction', $decision)['total_direct_cost']);
        self::assertSame('0.00', $this->call('GET', '/financials')['summary']['pending_vat']);
        $this->call('POST', '/charges/deduction', [...$decision, 'deductibleVat' => '0'], 409);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['rate'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['refund'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['refundAfter'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['order'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['exempt'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['exemptGoods'])]
    public function testDealPaymentProtection(string $case): void
    {
        $this->open(9596);
        $party = $this->counterparty($this->company, 9596);
        $this->deal->setCounterparty($party);
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($this->company)->build();
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount('110.00')->withDirection(CashDirection::INFLOW);
        $first = $builder->build()->setCounterparty($party)->setOccurredAt(new \DateTimeImmutable('2026-01-15'));
        $second = $builder->withId(Uuid::uuid7()->toString())->withDirection('order' === $case ? CashDirection::INFLOW : CashDirection::OUTFLOW)->build()->setCounterparty($party)->setOccurredAt(new \DateTimeImmutable('2026-01-15'));
        $category = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $category->setName('Выручка')->setFlow(PLFlow::INCOME)->setType(PLCategoryType::LEAF_INPUT);
        $companyId = (string) $this->company->getId();
        $profile = new CompanyTaxProfile($companyId, 'rate' === $case ? TaxRegime::USN : TaxRegime::OSNO, 'rate' === $case ? VatMode::USN_5 : VatMode::GENERAL, null, new \DateTimeImmutable());
        foreach ([$account, $first, $second, $category, $profile] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $actor = (string) $this->owner->getId();
        (self::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, $actor, new \DateTimeImmutable('2026-01-01'));
        $this->call('POST', '/items', ['requestId' => Uuid::uuid7()->toString(), 'name' => 'Услуга', 'kind' => 'exemptGoods' === $case ? 'good' : 'service', 'qty' => '1', 'price' => '110', 'vatMode' => str_starts_with($case, 'exempt') ? 'exempt' : 'included', 'vatRate' => str_starts_with($case, 'exempt') ? null : 10]);
        $this->call('POST', '/confirm');
        $a = (string) $first->getId();
        $b = (string) $second->getId();
        $input = ['requestId' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', 'currency' => 'RUB', 'cashId' => $a];
        if ('exempt' === $case) {
            $this->call('POST', '/payments', $input);
            $this->call('POST', '/sales', ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => '1', 'signedAt' => '2026-02-01', 'recognizedAt' => '2026-02-01', 'taxDate' => '2026-02-01', 'dueDate' => '2026-03-01', 'categoryId' => $category->getId(), 'gross' => '110.00']);
            $data = $this->call('GET', '/financials')['summary'];
            self::assertSame(['110.00', '0.00', '0.00', '0.00'], [$data['revenue'], $data['advance_vat'], $data['vat'], $data['debt']]);

            return;
        }
        if ('rate' === $case || 'exemptGoods' === $case) {
            $this->call('POST', '/payments', $input, 422);

            return;
        }
        if ('order' !== $case) {
            $version = self::getContainer()->get(\App\Cash\Infrastructure\Query\CashRefundQuery::class)->candidates($companyId, $b, $a)[0]['version'];
            if ('refundAfter' === $case) {
                $this->call('POST', '/payments', $input);
            }
            $linked = (self::getContainer()->get(\App\Cash\Application\Transaction\LinkCashRefundAction::class))($companyId, $a, $b, true, $version);
            self::assertSame('refund' === $case, $linked);
            if ('refund' === $case) {
                $this->call('POST', '/payments', $input, 422);
            }

            return;
        }
        $this->call('POST', '/payments', $input);
        $secondId = '11111111-1111-4111-8111-111111111111';
        $this->call('POST', '/payments', ['requestId' => $secondId, 'currency' => 'RUB', 'cashId' => $b]);
        $this->call('POST', '/sales', ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => '1', 'signedAt' => '2026-02-01', 'recognizedAt' => '2026-02-01', 'taxDate' => '2026-02-01', 'dueDate' => '2026-03-01', 'categoryId' => $category->getId(), 'gross' => '110.00']);
        $this->call('POST', '/payments/detach', ['paymentId' => $secondId, 'requestId' => Uuid::uuid7()->toString(), 'reason' => 'Исправление']);
        self::assertSame('0.00', $this->call('GET', '/financials')['summary']['debt']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['manual'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['flow'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['cash'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['refund'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['remainder'])]
    public function testSupplierExpenseCanBeAllocatedOnceWithoutPostingAgain(string $case): void
    {
        $this->open(9510);
        $party = $this->counterparty($this->company, 9510);
        $other = DealBuilder::aDeal()->withId(Uuid::uuid7()->toString())->withNumber('D-2')->forCompany($this->company)->withStatus(DealStatus::CONFIRMED)->build();
        $category = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $category->setName('Подряд')->setFlow(PLFlow::EXPENSE)->setType(PLCategoryType::LEAF_INPUT);
        $doc = new \App\Finance\Entity\Document(Uuid::uuid7()->toString(), $this->company);
        $doc->setNumber('П-41')->setDate(new \DateTimeImmutable('2026-01-15'))->setCounterparty($party);
        $op = (new \App\Finance\Entity\DocumentOperation())->setCategory($category)->setAmount('100.01');
        $doc->addOperation($op);
        $this->em()->persist(new CompanyTaxProfile((string) $this->company->getId(), TaxRegime::OSNO, VatMode::GENERAL, null, new \DateTimeImmutable()));
        $income = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $income->setName('Выручка')->setFlow(PLFlow::INCOME)->setType(PLCategoryType::LEAF_INPUT);
        $this->em()->persist($income);
        $this->deal->setCounterparty($party);
        foreach ([$category, $doc, $other] as $entity) {
            $this->em()->persist($entity);
        }
        $foreign = CompanyBuilder::aCompany()->withIndex(9511)->withOwner($this->owner)->build();
        $foreignCategory = new PLCategory(Uuid::uuid7()->toString(), $foreign);
        $foreignCategory->setName('Подряд')->setFlow(PLFlow::EXPENSE)->setType(PLCategoryType::LEAF_INPUT);
        $this->em()->persist($foreign);
        $this->em()->persist($foreignCategory);
        $invalid = [];
        foreach ([[$foreign, $foreignCategory], [$this->company, $income]] as [$company, $article]) {
            $invalidDoc = new \App\Finance\Entity\Document(Uuid::uuid7()->toString(), $company);
            $invalidDoc->setNumber('П-410')->setDate(new \DateTimeImmutable('2026-01-15'));
            $invalidOp = (new \App\Finance\Entity\DocumentOperation())->setCategory($article)->setAmount('100.01');
            $invalidDoc->addOperation($invalidOp);
            $this->em()->persist($invalidDoc);
            $invalid[] = ['documentId' => $invalidDoc->getId(), 'operationId' => $invalidOp->getId()];
        }
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($this->company)->build();
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount('100.01');
        if ('remainder' === $case) {
            $dds = new \App\Cash\Entity\Transaction\CashflowCategory(Uuid::uuid7()->toString(), $this->company);
            $dds->setName('Подряд')->setOperationType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::OUTFLOW);
            $dds->setAllowPlDocument(true);
            $dds->setPlCategory($category);
            $this->em()->persist($dds);
            $builder = $builder->withAmount('140.01')->withCashflowCategory($dds);
        }
        $cash = $builder->withDirection(CashDirection::OUTFLOW)->build()->setCounterparty($party);
        $refund = $builder->withId(Uuid::uuid7()->toString())->withDirection(CashDirection::INFLOW)->build()->setCounterparty($party);
        foreach ([$account, $cash, $refund] as $entity) {
            $this->em()->persist($entity);
        }
        if (in_array($case, ['cash', 'refund', 'remainder'], true)) {
            $doc->setCashTransaction($cash);
        }
        $this->em()->flush();
        $companyId = (string) $this->company->getId();
        $docId = (string) $doc->getId();
        $key = Uuid::uuid7()->toString();
        $body = ['requestId' => $key, 'documentId' => $docId, 'operationId' => $op->getId(), 'amount' => '40.01'];
        (self::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, (string) $this->owner->getId(), new \DateTimeImmutable('2026-01-01'));
        $this->call('POST', '/items', ['requestId' => Uuid::uuid7()->toString(), 'name' => 'Услуга', 'kind' => 'service', 'qty' => '1', 'price' => '122', 'vatMode' => 'included', 'vatRate' => 22]);
        $this->call('POST', '/confirm');
        foreach ($invalid as $source) {
            $this->call('POST', '/costs', $source + $body, 422);
        }
        if (in_array($case, ['cash', 'refund'], true)) {
            $version = self::getContainer()->get(\App\Cash\Infrastructure\Query\CashRefundQuery::class)->candidates($companyId, (string) $refund->getId(), (string) $cash->getId())[0]['version'];
            $link = self::getContainer()->get(\App\Cash\Application\Transaction\LinkCashRefundAction::class);
            if ('refund' === $case) {
                self::assertTrue($link($companyId, (string) $cash->getId(), (string) $refund->getId(), true, $version));
                $this->call('POST', '/costs', $body, 422);

                return;
            }
            $this->call('POST', '/costs', $body);
            self::assertFalse($link($companyId, (string) $cash->getId(), (string) $refund->getId(), true, $version));
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('Расход распределён');
            self::getContainer()->get('event_dispatcher')->dispatch(new \App\Cash\Domain\Event\CashSettlementSourceChanging($companyId, (string) $cash->getId(), true));

            return;
        }
        if ('remainder' === $case) {
            $this->call('POST', '/costs', $body);
            $result = (self::getContainer()->get(\App\Cash\Application\Document\CreateDocumentFromTransactionAction::class))($cash, false);
            self::assertSame('40.00', $this->em()->getConnection()->fetchOne('SELECT amount FROM document_operations WHERE document_id=?', [$result->documentId]));
            $storedDoc = $this->em()->getRepository(\App\Finance\Entity\Document::class)->findOneBy(['company' => $this->company, 'id' => $docId]);
            self::assertInstanceOf(\App\Finance\Entity\Document::class, $storedDoc);
            $storedDoc->setDescription('Уточнение');
            $update = self::getContainer()->get(\App\Finance\Application\UpdateManualDocumentAction::class);
            $update($storedDoc, $storedDoc->getStatus(), $storedDoc->getDate());
            $operation = $storedDoc->getOperations()->first();
            self::assertInstanceOf(\App\Finance\Entity\DocumentOperation::class, $operation);
            $operation->setAmount('95.00');
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('Расход распределён');
            $update($storedDoc, $storedDoc->getStatus(), $storedDoc->getDate());

            return;
        }
        $items = $this->call('GET', '/cost-sources?q=41')['items'];
        self::assertCount(1, $items);
        self::assertSame('100.01', $items[0]['available']);
        $this->call('POST', '/costs', ['documentId' => self::UNKNOWN] + $body, 422);
        $this->call('POST', '/costs', $body);
        $this->call('POST', '/costs', $body);
        $this->call('POST', '/costs', ['amount' => '50'] + $body, 422);
        $this->call('POST', '/cancel', null, 409);
        if ('flow' === $case) {
            $stored = $this->em()->getRepository(PLCategory::class)->findOneBy(['company' => $this->company, 'id' => $category->getId()]);
            self::assertInstanceOf(PLCategory::class, $stored);
            $stored->setFlow(PLFlow::INCOME);
            $this->expectException(\App\Finance\Exception\PLCategoryFlowChangeException::class);
            (self::getContainer()->get(\App\Finance\Application\SavePLCategoryAction::class))($stored, PLFlow::EXPENSE);

            return;
        }
        $first = $this->deal;
        $this->deal = $other;
        $next = ['requestId' => Uuid::uuid7()->toString(), 'amount' => '60.01'] + $body;
        $this->call('POST', '/costs', $next, 422);
        $this->call('POST', '/costs', ['amount' => '60.00'] + $next);
        self::assertSame('0.00', $this->call('GET', '/cost-sources')['items'][0]['available']);
        self::assertSame(2, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents WHERE company_id=?', [$companyId]));
        $this->deal = $first;
        $jan = $this->call('GET', '/financials?asOf=2026-01-31')['summary'];
        self::assertSame('0.00', $jan['cost']);
        self::assertSame('40.01', $jan['source_cost']);
        $post = ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => '9', 'signedAt' => '2026-02-01', 'recognizedAt' => '2026-02-01', 'taxDate' => '2026-02-01', 'dueDate' => '2026-03-01', 'categoryId' => $income->getId(), 'gross' => '122.00'];
        $this->call('POST', '/sales', $post);
        $feb = $this->call('GET', '/financials?from=2026-02-01&asOf=2026-02-28');
        self::assertFalse($feb['summary']['preliminary']);
        self::assertSame('59.99', $feb['summary']['profit']);
        self::assertSame('40.01', $feb['summary']['cost']);
        self::assertSame('0.00', $feb['summary']['source_cost']);
        self::assertSame('2026-01-15', $feb['allocations'][0]['incurred_on']);
        self::assertSame('2026-02-01', $feb['allocations'][0]['recognized_on']);
        self::assertNull($feb['sales'][0]['cost_document_id']);
        $db = $this->em()->getConnection();
        $db->update('companies', ['finance_lock_before' => '2026-03-01'], ['id' => $companyId]);
        $this->call('POST', '/costs/unlink', ['allocationId' => $key, 'reason' => 'Перенос'], 422);
        $db->update('companies', ['finance_lock_before' => null], ['id' => $companyId]);
        $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $post['requestId'], 'reason' => 'Отмена']);
        self::assertSame('0.00', $this->call('GET', '/financials')['summary']['cost']);
        self::assertSame('40.01', $this->call('GET', '/financials')['summary']['allocated_cost']);
        $this->call('POST', '/costs/unlink', ['allocationId' => $key, 'reason' => 'Перенос']);
        $this->call('POST', '/costs/unlink', ['allocationId' => $key, 'reason' => 'Перенос']);
        self::assertSame('40.01', $this->call('GET', '/cost-sources')['items'][0]['available']);
        self::assertSame('100.01', $this->em()->getConnection()->fetchOne('SELECT amount FROM document_operations WHERE document_id=?', [$docId]));
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Расход распределён по сделкам');
        (self::getContainer()->get(\App\Finance\Application\SoftDeleteDocumentAction::class))($companyId, $docId);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true])]
    public function testExpenseMappingsAndSplitPosting(bool $checkFlow, bool $override = false): void
    {
        $this->open(9512);
        $this->deal->setCounterparty($this->counterparty($this->company, 9512));
        $companyId = (string) $this->company->getId();
        $second = new ChargeType(Uuid::uuid7()->toString(), $this->company, 'other', 'Монтаж');
        $this->em()->persist($second);
        $this->em()->persist(new CompanyTaxProfile($companyId, TaxRegime::OSNO, VatMode::GENERAL, null, new \DateTimeImmutable()));
        $group = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $group->setName('Расходы')->setFlow(PLFlow::EXPENSE)->setType(PLCategoryType::SUBTOTAL);
        $this->em()->persist($group);
        $ids = [];
        foreach (['Акт', 'Доставка', 'Монтаж', 'Скрытая'] as $name) {
            $category = new PLCategory(Uuid::uuid7()->toString(), $this->company);
            $category->setName($name)->setFlow('Акт' === $name ? PLFlow::INCOME : PLFlow::EXPENSE)->setType(PLCategoryType::LEAF_INPUT)->setIsVisible('Скрытая' !== $name);
            if ('Акт' !== $name) {
                $category->setParent($group)->setLevel(2);
            }
            $this->em()->persist($category);
            $ids[] = (string) $category->getId();
        }
        $this->em()->flush();
        $a = (string) $this->chargeType->getId();
        $b = (string) $second->getId();
        $url = '/api/deals/charge-types/'.$a;
        $token = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'deals_api')];
        foreach ([[$ids[0], 422], [$ids[3], 422], [self::UNKNOWN, 422], [$ids[1], 200], [$ids[1], 200]] as [$article,$status]) {
            $this->client->jsonRequest('PUT', $url, ['name' => 'Доставка', 'kind' => 'service', 'code' => 'DELIVERY', 'isActive' => true, 'previousCategoryId' => null, 'expenseCategoryId' => $article], $token);
            self::assertResponseStatusCodeSame($status);
        }
        $this->client->jsonRequest('PUT', $url, ['name' => 'Старая форма', 'kind' => 'service', 'code' => 'DELIVERY', 'previousCategoryId' => null, 'expenseCategoryId' => null], $token);
        self::assertResponseStatusCodeSame(409);
        $choices = $this->call('GET', '/financials')['choices'];
        self::assertSame($ids[1], $choices['expenseMappings'][$a]);
        $nodes = array_column($choices['categoryTree'], null, 'id');
        self::assertSame($group->getId(), $nodes[$ids[1]]['parentId']);
        self::assertFalse($nodes[$group->getId()]['selectable']);
        self::assertArrayNotHasKey($ids[3], $nodes);
        self::assertEqualsCanonicalizing(array_slice($ids, 0, 3), array_column($choices['categories'], 'id'));
        (self::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, (string) $this->owner->getId(), new \DateTimeImmutable('2026-01-01'));
        $this->call('POST', '/items', ['requestId' => Uuid::uuid7()->toString(), 'name' => 'Услуга', 'kind' => 'service', 'qty' => '1', 'price' => '122', 'plannedCost' => '35', 'vatMode' => 'included', 'vatRate' => 22]);
        foreach ([$a, $a, $b] as $type) {
            $this->call('POST', '/charges', ['requestId' => Uuid::uuid7()->toString(), 'chargeTypeId' => $type, 'recognizedAt' => '2026-02-01', 'amount' => '12.20', 'inputVat' => '2.20', 'deductibleVat' => '2.20']);
        }
        $this->call('POST', '/confirm');
        $post = ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => '9', 'signedAt' => '2026-02-01', 'recognizedAt' => '2026-02-01', 'taxDate' => '2026-02-01', 'dueDate' => '2026-03-01', 'categoryId' => $ids[0], 'gross' => '122.00', 'confirmedCost' => '30'];
        foreach ([[$a => $ids[1]], [$a => $ids[3], $b => $ids[2]], [$a => self::UNKNOWN, $b => $ids[2]]] as $invalid) {
            $this->call('POST', '/sales', $post + ['expenseCategories' => $invalid], 422);
        }
        $post['expenseCategories'] = [$a => $ids[1], $b => $ids[2]];
        if ($override) {
            $this->em()->getConnection()->update('deal_charges', ['expense_category_id' => $ids[2]], ['charge_type_id' => $b]);
            unset($post['expenseCategories'][$b]);
        }
        $this->call('POST', '/sales', $post);
        $this->call('POST', '/sales', $post);
        $report = $this->call('GET', '/financials');
        self::assertSame('70.00', $report['summary']['profit']);
        $rows = $this->em()->getConnection()->fetchAllKeyValue('SELECT category_id,amount FROM document_operations WHERE document_id=?', [$report['sales'][0]['cost_document_id']]);
        self::assertCount(2, $rows);
        self::assertSame('20.00', $rows[$ids[1]]);
        self::assertSame('10.00', $rows[$ids[2]]);
        if ($checkFlow) {
            $stored = $this->em()->getRepository(PLCategory::class)->findOneBy(['company' => $this->company, 'id' => $ids[1]]);
            self::assertInstanceOf(PLCategory::class, $stored);
            $stored->setFlow(PLFlow::INCOME);
            $this->expectException(\App\Finance\Exception\PLCategoryFlowChangeException::class);
            (self::getContainer()->get(\App\Finance\Application\SavePLCategoryAction::class))($stored, PLFlow::EXPENSE);

            return;
        }
        self::assertSame('-5.00', $report['summary']['cost_variance']);
        self::assertSame('5.00', $report['summary']['profit_variance']);
        $march = $this->call('GET', '/financials?from=2026-03-01&asOf=2026-03-31')['summary'];
        self::assertNull($march['cost_variance']);
        self::assertNull($march['profit_variance']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, true])]
    public function testTwoSalesOneAdvanceAndOnePaymentAcrossBothDebts(bool $withCosts, bool $prepaid = false, bool $freed = false): void
    {
        $this->open(9514);
        $party = $this->counterparty($this->company, 9514);
        $this->deal->setCounterparty($party);
        $companyId = (string) $this->company->getId();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($this->company)->build();
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withDirection(CashDirection::INFLOW);
        $advance = $builder->withAmount($prepaid ? '1220000.00' : ($freed ? '610000.00' : '366000.00'))->build()->setCounterparty($party)->setOccurredAt(new \DateTimeImmutable('2026-01-15'));
        $payment = $builder->withId(Uuid::uuid7()->toString())->withAmount('854000.00')->build()->setCounterparty($party)->setOccurredAt(new \DateTimeImmutable('2026-03-20'));
        $category = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $category->setName('Выручка')->setFlow(PLFlow::INCOME)->setType(PLCategoryType::LEAF_INPUT);
        foreach ([$account, $advance, $payment, $category, new CompanyTaxProfile($companyId, TaxRegime::OSNO, VatMode::GENERAL, null, new \DateTimeImmutable())] as $entity) {
            $this->em()->persist($entity);
        }
        $expense = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $expense->setName('Подряд')->setFlow(PLFlow::EXPENSE)->setType(PLCategoryType::LEAF_INPUT);
        $source = new \App\Finance\Entity\Document(Uuid::uuid7()->toString(), $this->company);
        $source->setDate(new \DateTimeImmutable('2026-01-30'));
        $operation = (new \App\Finance\Entity\DocumentOperation())->setCategory($expense)->setAmount('100000');
        $source->addOperation($operation);
        $this->em()->persist($expense);
        $this->em()->persist($source);
        $this->em()->flush();
        (self::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, (string) $this->owner->getId(), new \DateTimeImmutable('2026-01-01'));
        $id = Uuid::uuid7()->toString();
        $this->call('POST', '/items', ['requestId' => $id, 'name' => 'Услуги', 'kind' => 'service', 'qty' => '10', 'price' => '122000', 'vatMode' => 'included', 'vatRate' => 22, 'plannedCost' => '600000']);
        $charge = Uuid::uuid7()->toString();
        $allocation = Uuid::uuid7()->toString();
        if ($withCosts) {
            $this->call('POST', '/charges', ['requestId' => $charge, 'chargeTypeId' => $this->chargeType->getId(), 'amount' => '610000', 'inputVat' => '110000', 'deductibleVat' => '110000', 'recognizedAt' => '2026-02-01']);
        }
        $this->call('POST', '/confirm');
        if ($withCosts) {
            $this->call('POST', '/costs', ['requestId' => $allocation, 'documentId' => $source->getId(), 'operationId' => $operation->getId(), 'amount' => '100000']);
        }
        $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $advance->getId(), 'currency' => 'RUB']);
        $first = ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => '1', 'signedAt' => '2026-02-01', 'recognizedAt' => '2026-02-01', 'taxDate' => '2026-02-01', 'dueDate' => '2026-02-28', 'categoryId' => $category->getId(), 'gross' => '488000.00', 'quantities' => [$id => '4']];
        if ($withCosts) {
            $first += ['expenseCategoryId' => $expense->getId(), 'confirmedCost' => '210000', 'costAmounts' => [$charge => '210000']];
            $this->call('POST', '/sales', ['recognizedAt' => '2026-01-31'] + $first, 422);
            $this->call('POST', '/sales', ['costAmounts' => [$charge => '500001']] + $first, 422);
        }
        $preview = $this->call('POST', '/sales/preview', $first);
        self::assertSame('400000.00', $preview['net']);
        self::assertSame($withCosts ? '250000.00' : '0.00', $preview['cost']);
        self::assertCount(0, $this->call('GET', '/financials')['sales']);
        $this->call('POST', '/sales', ['previewVersion' => str_repeat('0', 64)] + $first, 422);
        $first['previewVersion'] = $preview['version'];
        $this->call('POST', '/sales', $first);
        $this->call('POST', '/sales', $first);
        $second = ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'upd', 'number' => '2', 'signedAt' => '2026-03-01', 'recognizedAt' => '2026-03-01', 'taxDate' => '2026-03-01', 'dueDate' => '2026-03-31', 'categoryId' => $category->getId(), 'gross' => '732000.00', 'lineAmounts' => [$id => '732000']];
        $this->call('POST', '/sales', ['gross' => '732000.01', 'lineAmounts' => [$id => '732000.01']] + $second, 422);
        if ($withCosts) {
            $second += ['expenseCategoryId' => $expense->getId(), 'confirmedCost' => '290000'];
            $this->call('POST', '/sales/preview', ['costItems' => [$allocation => $id]] + $second, 422);
            $error = $this->call('POST', '/sales/preview', ['recognizedAt' => '2026-01-31'] + $second, 422);
            self::assertStringContainsString('последнего акта', $error['error']['message']);
        }
        $this->call('POST', '/sales', $second);
        if ($freed) {
            $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $first['requestId'], 'reason' => 'Отмена первого']);
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $payment->getId(), 'currency' => 'RUB']);
            $data = $this->call('GET', '/financials');
            self::assertSame('732000.00', $data['summary']['advance']);
            self::assertSame('44000.00', $data['payments'][1]['advance_vat']);
            self::assertSame('0.00', $data['summary']['debt']);
            $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $second['requestId'], 'reason' => 'Отмена второго']);
            $summary = $this->call('GET', '/financials')['summary'];
            self::assertSame(['854000.00', '610000.00'], [$summary['advance'], $summary['unallocated']]);
            self::assertSame('61000000', (string) $this->em()->getConnection()->fetchOne("SELECT SUM(delta_amount_minor) FROM settlement_movements WHERE company_id=? AND bucket='unallocated_in'", [$companyId]));
            $this->call('POST', '/sales', ['requestId' => Uuid::uuid7()->toString(), 'number' => '3', 'signedAt' => '2026-03-25', 'recognizedAt' => '2026-03-25', 'taxDate' => '2026-03-25', 'gross' => '976000.00', 'lineAmounts' => [$id => '976000']] + $second);
            $summary = $this->call('GET', '/financials')['summary'];
            self::assertSame(['0.00', '610000.00', '122000.00', '154000.00', '154000.00'], [$summary['advance'], $summary['unallocated'], $summary['debt'], $summary['advance_vat'], $summary['offset_vat']]);

            return;
        }
        if ($prepaid) {
            $data = $this->call('GET', '/financials');
            self::assertSame('220000.00', $data['summary']['offset_vat']);
            self::assertSame('0.00', $data['summary']['advance']);
            self::assertSame('0.00', $data['summary']['debt']);
            $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $first['requestId'], 'reason' => 'Отмена первого']);
            $revised = $this->call('GET', '/financials');
            self::assertSame('488000.00', $revised['summary']['advance']);
            self::assertSame('0.00', $revised['summary']['unallocated']);
            self::assertSame('132000.00', $revised['summary']['offset_vat']);
            self::assertSame('0.00', $revised['sales'][0]['outstanding']);

            return;
        }
        $payId = Uuid::uuid7()->toString();
        $this->call('POST', '/payments', ['requestId' => $payId, 'cashId' => $payment->getId(), 'currency' => 'RUB']);
        self::assertNull($this->call('GET', '/financials?asOf=2026-02-28')['sales'][0]['outstanding']);
        $feb = $this->call('GET', '/financials?asOf=2026-02-28')['summary'];
        self::assertSame(['400000.00', '88000.00', '122000.00', '66000.00', '732000.00'], [$feb['revenue'], $feb['vat'], $feb['debt'], $feb['offset_vat'], $feb['unrealized']]);
        $march = $this->call('GET', '/financials?from=2026-03-01&asOf=2026-03-31')['summary'];
        self::assertSame(['600000.00', '132000.00', '0.00', '0.00', '0.00'], [$march['revenue'], $march['vat'], $march['debt'], $march['advance'], $march['advance_vat']]);
        $report = $this->call('GET', '/financials');
        self::assertCount(2, $report['sales']);
        self::assertSame(['0.00', '0.00'], array_column($report['sales'], 'outstanding'));
        self::assertSame('1000000.00', $report['summary']['revenue']);
        if ($withCosts) {
            self::assertTrue($march['date_difference']);
            self::assertSame('250000.00', $feb['cost']);
            self::assertSame('150000.00', $feb['profit']);
            self::assertSame('350000.00', $march['cost']);
            self::assertSame('250000.00', $march['profit']);
            self::assertSame('110000.00', $report['summary']['deductible']);
            self::assertSame('0.00', $report['summary']['unrecognized_cost']);
            self::assertCount(1, $report['allocations']);
            $this->call('POST', '/costs/unlink', ['allocationId' => $allocation, 'reason' => 'Сверка'], 422);
        }
        if (!$withCosts) {
            $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $first['requestId'], 'reason' => 'Отмена первого']);
            $cancelled = $this->call('GET', '/financials');
            self::assertSame('122000.00', $cancelled['summary']['unallocated']);
            self::assertSame('366000.00', $cancelled['summary']['advance']);
            self::assertSame('0.00', $cancelled['sales'][0]['outstanding']);
            self::assertSame('0.00', $cancelled['summary']['offset_vat']);
            $replacement = ['requestId' => Uuid::uuid7()->toString(), 'recognizedAt' => '2026-03-21', 'signedAt' => '2026-03-21', 'taxDate' => '2026-03-21', 'dueDate' => '2026-03-31'] + $first;
            $this->call('POST', '/sales', $replacement);
            $restored = $this->call('GET', '/financials')['summary'];
            self::assertSame('122000.00', $restored['unallocated']);
            self::assertSame('122000.00', $restored['debt']);
            self::assertSame('122000.00', $restored['remaining']);
            self::assertSame('0.00', $restored['advance']);

            return;
        }
        $this->call('POST', '/payments/detach', ['requestId' => Uuid::uuid7()->toString(), 'paymentId' => $payId, 'reason' => 'Сверка']);
        self::assertSame('854000.00', $this->call('GET', '/financials')['summary']['debt']);
        $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $second['requestId'], 'reason' => 'Ошибочный УПД']);
        $after = $this->call('GET', '/financials')['summary'];
        self::assertSame('400000.00', $after['revenue']);
        self::assertSame('122000.00', $after['debt']);
        self::assertSame('732000.00', $after['unrealized']);
    }

    public function testProjectGroup(): void
    {
        $this->open(9596);
        $group = new ProjectDirection(Uuid::uuid7()->toString(), $this->company, 'Общий');
        $general = new ProjectDirection(Uuid::uuid7()->toString(), $this->company, 'Переименован', ProjectDirection::CODE_GENERAL);
        foreach ([$group, $general] as $project) {
            $this->em()->persist($project);
        }
        $this->em()->flush();
        $this->call('POST', '/terms', ['version' => 0, 'projectId' => $group->getId()]);
        foreach ([$group, $general] as $index => $project) {
            $parent = $this->em()->getReference(ProjectDirection::class, $project->getId());
            $company = $this->em()->getReference(Company::class, $this->company->getId());
            self::assertNotNull($company);
            $this->em()->persist((new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Дочерний '.$index))->setParent($parent));
        }
        $this->em()->flush();
        $this->call('POST', '/terms', ['version' => 1, 'projectId' => $group->getId(), 'comment' => 'Изменение']);
        $this->call('POST', '/terms', ['version' => 2, 'projectId' => $general->getId()]);
        $response = $this->call('POST', '/terms', ['version' => 3, 'projectId' => $group->getId()], 422);
        self::assertSame('Выберите конкретный проект. Для общих сумм есть проект „Общий“', $response['error']['fields']['projectId']);
    }

    public function testSaleRejectsNewProjectGroup(): void
    {
        $this->open(9595);
        $this->deal->setCounterparty($this->counterparty($this->company, 9595));
        $companyId = (string) $this->company->getId();
        $group = new ProjectDirection(Uuid::uuid7()->toString(), $this->company, 'Направление');
        $leaf = (new ProjectDirection(Uuid::uuid7()->toString(), $this->company, 'Проект'))->setParent($group);
        $category = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $category->setName('Выручка')->setFlow(PLFlow::INCOME)->setType(PLCategoryType::LEAF_INPUT);
        foreach ([$group, $leaf, $category, new CompanyTaxProfile($companyId, TaxRegime::OSNO, VatMode::GENERAL, null, new \DateTimeImmutable())] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        (self::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, (string) $this->owner->getId(), new \DateTimeImmutable('2026-01-01'));
        $this->call('POST', '/items', ['requestId' => Uuid::uuid7()->toString(), 'name' => 'Услуга', 'kind' => 'service', 'qty' => '1', 'price' => '122', 'vatMode' => 'included', 'vatRate' => 22]);
        $this->call('POST', '/terms', ['version' => 0, 'projectId' => $leaf->getId()]);
        $this->call('POST', '/confirm');
        $body = ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => '1', 'signedAt' => '2026-02-01', 'recognizedAt' => '2026-02-01', 'taxDate' => '2026-02-01', 'dueDate' => '2026-03-01', 'categoryId' => $category->getId(), 'gross' => '122'];
        $response = $this->call('POST', '/sales', ['projectId' => $group->getId()] + $body, 422);
        self::assertSame('Выберите конкретный проект. Для общих сумм есть проект „Общий“', $response['error']['fields']['projectId']);
        $company = $this->em()->getReference(Company::class, $companyId);
        $parent = $this->em()->getReference(ProjectDirection::class, $leaf->getId());
        self::assertNotNull($company);
        $replacement = (new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Участок'))->setParent($parent);
        $current = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Текущий');
        $this->em()->persist($replacement);
        $this->em()->persist($current);
        $this->em()->flush();
        $this->call('POST', '/amendments', ['requestId' => Uuid::uuid7()->toString(), 'number' => 'ДС-1', 'signedAt' => '2026-03-01', 'reason' => 'Перенос', 'version' => 1, 'changes' => ['projectId' => (string) $current->getId()]]);
        $body['termsVersion'] = 2;
        $this->call('POST', '/sales', $body, 422);
        $this->call('POST', '/sales', ['projectId' => $leaf->getId()] + $body, 422);
        $this->call('POST', '/sales', ['projectId' => $replacement->getId(), 'centerId' => self::UNKNOWN] + $body, 422);
        $this->call('POST', '/sales', ['projectId' => $replacement->getId()] + $body);
        $report = $this->call('GET', '/financials');
        self::assertSame($current->getId(), $report['terms']['project_id']);
        self::assertSame($leaf->getId(), $report['amendments'][0]['previous']['terms']['project_id']);
        self::assertSame($replacement->getId(), $this->em()->getConnection()->fetchOne("SELECT request->>'projectId' FROM deal_sales WHERE company_id=? AND id=?", [$companyId, $body['requestId']]));
    }

    public function testTermsAndCalendar(): void
    {
        $this->open(9597);
        $this->deal->setCounterparty($this->counterparty($this->company, 9597));
        $category = new \App\Cash\Entity\Transaction\CashflowCategory(Uuid::uuid7()->toString(), $this->company);
        $category->setName('Оплата клиента')->setOperationType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::INFLOW);
        $this->em()->persist($category);
        $this->em()->flush();
        $terms = ['contractNumber' => '123', 'version' => 0];
        $this->call('POST', '/terms', $terms);
        $this->call('POST', '/terms', $terms);
        $this->call('POST', '/terms', ['version' => 0, 'contractNumber' => 'new'], 409);
        $this->call('POST', '/terms', ['version' => 1, 'managerId' => self::UNKNOWN], 422);
        $this->call('POST', '/items', ['requestId' => Uuid::uuid7()->toString(), 'name' => 'Услуга', 'kind' => 'service', 'qty' => '1', 'price' => '100', 'vatMode' => 'included', 'vatRate' => 22]);
        $this->call('POST', '/confirm');
        $plan = ['requestId' => Uuid::uuid7()->toString(), 'plannedAt' => '2027-01-03', 'gross' => '100.00', 'categoryId' => $category->getId(), 'currency' => 'RUB'];
        $this->call('POST', '/schedule', $plan);
        $this->call('POST', '/schedule', $plan);
        $this->call('POST', '/schedule', ['gross' => '50.00'] + $plan, 422);
        $data = $this->call('GET', '/financials');
        self::assertSame('123', $data['terms']['contract_number']);
        self::assertCount(1, $data['schedule']);
        self::assertSame('PLANNED', $data['schedule'][0]['calendar']['status']);
        self::assertSame('2027-01-03', $data['schedule'][0]['calendar']['expected_at']);
        $this->call('POST', '/cancel', null, 409);
        $this->em()->getConnection()->update('payment_plan', ['status' => 'PAID'], ['id' => $data['schedule'][0]['plan_id']]);
        $this->call('POST', '/cancel');
        $this->client->request('GET', '/api/deals/financials');
        self::assertSame(0, json_decode((string) $this->client->getResponse()->getContent(), true, 32, \JSON_THROW_ON_ERROR)['total']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false, false, true])]
    public function testSignedSalePostsNetRevenueAndGrossDebtOnce(bool $advance, bool $later, bool $lateAdvance = false, bool $final = false): void
    {
        $this->open(9598);
        $party = $this->counterparty($this->company, 9598);
        $this->deal->setCounterparty($party);
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($this->company)->build();
        $cash = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount('183000.00')->withDirection(CashDirection::INFLOW)->build();
        $cash->setOccurredAt(new \DateTimeImmutable($later ? '2026-03-05' : '2026-01-15'))->setCounterparty($party);
        $this->em()->persist($account);
        $this->em()->persist($cash);
        if ($final) {
            $second = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount('183000.00')->withDirection(CashDirection::INFLOW)->build();
            $second->setOccurredAt(new \DateTimeImmutable('2026-03-05'))->setCounterparty($party);
            $this->em()->persist($second);
        }
        $category = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $category->setName('Выручка')->setFlow(PLFlow::INCOME)->setType(PLCategoryType::LEAF_INPUT);
        $this->em()->persist($category);
        $expense = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $expense->setName('Услуги')->setFlow(PLFlow::EXPENSE)->setType(PLCategoryType::LEAF_INPUT);
        $this->em()->persist($expense);
        $companyId = (string) $this->company->getId();
        $this->em()->persist(new CompanyTaxProfile($companyId, TaxRegime::OSNO, VatMode::GENERAL, null, new \DateTimeImmutable()));
        $this->em()->flush();
        (self::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, (string) $this->owner->getId(), new \DateTimeImmutable('2026-01-01'));
        $this->call('POST', '/items', ['requestId' => Uuid::uuid7()->toString(), 'name' => 'Услуга', 'kind' => 'service', 'qty' => '1', 'price' => '366000', 'vatMode' => 'included', 'vatRate' => 22]);
        $this->call('POST', '/charges', ['requestId' => Uuid::uuid7()->toString(), 'chargeTypeId' => $this->chargeType->getId(), 'recognizedAt' => '2026-02-28', 'amount' => '219600', 'inputVat' => '39600', 'deductibleVat' => '39600']);
        $this->call('POST', '/confirm');
        if ($advance) {
            $input = ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'cashId' => $cash->getId()];
            $this->call('POST', '/payments', $input);
            $this->call('POST', '/payments', $input);
        }
        $body = ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => '125', 'signedAt' => '2026-02-28', 'recognizedAt' => '2026-02-28', 'taxDate' => '2026-02-28', 'dueDate' => '2026-03-10', 'categoryId' => $category->getId(), 'gross' => '366000.00', 'expenseCategoryId' => $expense->getId(), 'confirmedCost' => '180000.00'];
        $this->call('POST', '/sales', [...$body, 'currency' => 'USD'], 422);
        $this->call('POST', '/sales', [...$body, 'categoryId' => self::UNKNOWN], 422);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM documents WHERE company_id=? AND source='deals'", [$companyId]));
        $this->call('POST', '/sales', $body);
        $this->call('POST', '/sales', $body);
        $db = $this->em()->getConnection();
        $report = $this->call('GET', '/financials?asOf=2026-02-28');
        self::assertSame('300000.00', $report['summary']['revenue']);
        self::assertSame('120000.00', $report['summary']['profit']);
        self::assertSame('40.00', $report['summary']['marginPercent']);
        self::assertSame($advance ? '183000.00' : '366000.00', $report['summary']['debt']);
        self::assertSame('66000.00', $report['summary']['vat']);
        self::assertSame('39600.00', $report['summary']['deductible']);
        $this->client->request('GET', '/api/deals/financials?asOf=2026-03-11&filter=overdue');
        self::assertResponseIsSuccessful();
        $registry = json_decode((string) $this->client->getResponse()->getContent(), true, 32, \JSON_THROW_ON_ERROR);
        self::assertSame('300000.00', $registry['totals']['revenue']);
        self::assertSame(1, $registry['total']);
        $this->client->request('GET', '/api/deals/financials?asOf=2026-03-11&filter=overdue&page=2&rate=22');
        $emptyPage = json_decode((string) $this->client->getResponse()->getContent(), true, 32, \JSON_THROW_ON_ERROR);
        self::assertSame([], $emptyPage['items']);
        self::assertSame(1, $emptyPage['total']);
        self::assertSame('120000.00', $emptyPage['totals']['profit']);
        self::assertSame('300000.00', $report['summary']['planned_revenue']);
        if ($advance) {
            self::assertSame('33000.00', $db->fetchOne('SELECT advance_vat FROM deal_payments WHERE company_id=?', [$companyId]));
            self::assertSame('33000.00', $db->fetchOne('SELECT vat FROM deal_offsets WHERE company_id=?', [$companyId]));
        }
        self::assertSame(['300000.00'], $db->fetchFirstColumn('SELECT o.amount FROM document_operations o JOIN deal_sales s ON o.document_id = s.finance_id WHERE s.company_id = ?', [$companyId]));
        self::assertSame(['180000.00'], $db->fetchFirstColumn('SELECT o.amount FROM document_operations o JOIN deal_sales s ON o.document_id = s.cost_document_id WHERE s.company_id = ?', [$companyId]));
        self::assertSame($advance ? '18300000' : '36600000', (string) $db->fetchOne("SELECT SUM(delta_amount_minor) FROM settlement_movements WHERE company_id = ? AND bucket='receivable'", [$companyId]));
        $this->client->request('GET', '/api/finance/documents?type=DEAL_SALE&dateFrom=2026-02-01&dateTo=2026-02-28');
        self::assertResponseIsSuccessful();
        $items = json_decode((string) $this->client->getResponse()->getContent(), true, 32, \JSON_THROW_ON_ERROR)['items'];
        self::assertTrue($items[0]['dealManaged']);
        self::assertFalse($items[0]['payrollManaged']);
        $this->client->request('GET', '/documents/'.$items[0]['documentId'].'/edit');
        self::assertResponseStatusCodeSame(403);
        $this->call('POST', '/cancel', null, 409);
        $this->call('POST', '/sales', [...$body, 'number' => '126'], 422);
        $this->call('POST', '/sales', [...$body, 'requestId' => Uuid::uuid7()->toString()], 409);
        if (isset($second)) {
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'cashId' => $second->getId()]);
            $march = $this->call('GET', '/financials?from=2026-03-01&asOf=2026-03-31')['summary'];
            self::assertSame(['366000.00', '183000.00', '0.00', '0.00', '0.00'], [$march['received'], $march['inflow'], $march['debt'], $march['advance'], $march['revenue']]);
            self::assertSame('183000.00', $this->call('GET', '/financials?asOf=2026-02-28')['summary']['debt']);

            return;
        }
        if ($later || $lateAdvance) {
            $paymentId = Uuid::uuid7()->toString();
            $this->call('POST', '/payments', ['requestId' => $paymentId, 'cashId' => $cash->getId(), 'currency' => 'RUB']);
            $this->call('POST', '/payments/detach', ['requestId' => Uuid::uuid7()->toString(), 'paymentId' => $paymentId, 'reason' => 'Исправление']);
        }
        $this->call('POST', '/sales/cancel', ['saleId' => $body['requestId'], 'requestId' => Uuid::uuid7()->toString(), 'reason' => 'Исправление акта']);
        self::assertSame('0', (string) $this->em()->getConnection()->fetchOne("SELECT SUM(delta_amount_minor) FROM settlement_movements WHERE company_id=? AND bucket='receivable'", [$companyId]));
        if ($later) {
            self::assertSame('36600000', (string) $this->em()->getConnection()->fetchOne("SELECT SUM(delta_amount_minor) FROM settlement_movements WHERE company_id=? AND bucket='receivable' AND effective_date<='2026-02-28'", [$companyId]));
            $history = $this->call('GET', '/financials?asOf=2026-02-28');
            self::assertSame('366000.00', $history['summary']['debt']);
            self::assertSame('0.00', $history['summary']['revenue']);
            self::assertSame('2026-03-05', $history['sales'][0]['debtCancelledOn']);
            self::assertSame(0, (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM documents WHERE company_id=? AND source='deals' AND deleted_at IS NULL", [$companyId]));
        }
        self::assertSame($advance || $later || $lateAdvance ? '18300000' : '0', (string) $this->em()->getConnection()->fetchOne('SELECT SUM(delta_amount_minor) FROM settlement_movements WHERE company_id=?', [$companyId]));
        if ($advance) {
            $db->update('companies', ['finance_lock_before' => '2026-02-01'], ['id' => $companyId]);
            $this->call('POST', '/payments/detach', ['paymentId' => $input['requestId'], 'requestId' => Uuid::uuid7()->toString(), 'reason' => 'Проверка закрытого периода'], 422);
            $january = $this->call('GET', '/financials?asOf=2026-01-31')['summary'];
            self::assertSame('33000.00', $january['advance_vat']);
            self::assertSame('183000.00', $january['advance']);
            $db->update('companies', ['finance_lock_before' => null], ['id' => $companyId]);
            $this->call('POST', '/payments/detach', ['paymentId' => $input['requestId'], 'requestId' => Uuid::uuid7()->toString(), 'reason' => 'Смена договора']);
            self::assertSame('18300000', (string) $this->em()->getConnection()->fetchOne('SELECT SUM(delta_amount_minor) FROM settlement_movements WHERE company_id=?', [$companyId]));
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'cashId' => $cash->getId()]);
        }
    }

    public function testVatOnTopAndIncludedPersistAndRejectConflictingRepeat(): void
    {
        $this->open(9597);
        $body = ['requestId' => Uuid::uuid7()->toString(), 'name' => 'Услуга', 'kind' => 'service', 'qty' => '2', 'price' => '150000', 'vatMode' => 'extra', 'vatRate' => 22, 'plannedCost' => '180000'];
        $card = $this->call('POST', '/items', $body);
        self::assertSame('366000.00', $card['total_amount']);
        $this->em()->clear();
        $row = $this->call('POST', '/items', $body)['items'][0];
        self::assertSame(['extra', 22, '66000.00', '300000.00', '180000.00'], [$row['vatMode'], $row['vatRate'], $row['vatAmount'], $row['netAmount'], $row['plannedCost']]);
        $this->call('POST', '/items', [...$body, 'vatRate' => 10], 422);
        unset($body['requestId']);
        $path = '/items/'.$row['id'];
        $row = $this->call('PUT', $path, [...$body, 'price' => '183000', 'vatMode' => 'included'])['items'][0];
        self::assertSame(['366000.00', '66000.00'], [$row['amount'], $row['vatAmount']]);
        $this->call('PUT', $path, [...$body, 'vatRate' => 99], 422);
        $this->call('PUT', $path, [...$body, 'vatMode' => 'exempt'], 422);
        $this->call('PUT', $path, [...$body, 'vatRate' => null], 422);
    }

    private const DEAL = '44444444-4444-4444-8444-444444449580';
    private const UNKNOWN = '00000000-0000-4000-8000-000000000000';

    private KernelBrowser $client;
    private User $owner;
    private Company $company;
    private Deal $deal;
    private ChargeType $chargeType;

    public function testCardCarriesHeaderAndLines(): void
    {
        $this->open(9581);
        $party = $this->counterparty($this->company, 9581);
        $this->deal->setCounterparty($party);
        $item = $this->item();
        $charge = new DealCharge(new \DateTimeImmutable('2026-12-02'), '40.00', $this->chargeType, $this->deal, 'до склада');
        $this->deal->addCharge($charge);
        $this->deal->setTotalAmount('100.00');
        $this->deal->setTotalDirectCost('140.50');
        $this->em()->persist($charge);
        $this->em()->flush();
        $this->em()->clear();

        $card = $this->call('GET', '');

        self::assertSame(['id' => $party->getId(), 'name' => $party->getDisplayName() ?? $party->getName()], $card['counterparty']);
        self::assertSame(['100.00', '140.50', '-40.50'], [$card['total_amount'], $card['total_direct_cost'], $card['margin']]);
        self::assertSame([['id' => $item->getId(), 'name' => 'Кабель', 'kind' => 'good', 'unit' => 'м', 'qty' => '2.00', 'price' => '50.00', 'amount' => '100.00']], $card['items']);
        self::assertSame([['id' => $charge->getId(), 'charge_type_id' => $this->chargeType->getId(), 'charge_type' => $this->chargeType->getName(), 'recognized_at' => '2026-12-02', 'amount' => '40.00', 'comment' => 'до склада']], $card['charges']);
        self::assertSame([], $card['adjustments']);
    }

    public function testDraftHeaderIsEditedAndNumberStays(): void
    {
        $this->open(9582);
        $party = $this->counterparty($this->company, 9582);
        $this->em()->flush();

        $card = $this->call('PUT', '', $this->header(['title' => ' Поставка ', 'counterpartyId' => (string) $party->getId()]));

        self::assertSame(
            ['Поставка', 'project', 'wholesale', '2026-12-10', $party->getId(), $this->deal->getNumber()],
            [$card['title'], $card['type'], $card['channel'], $card['recognized_at'], $card['counterparty']['id'], $card['number']],
        );

        $card = $this->call('PUT', '', $this->header(['title' => '', 'counterpartyId' => '']));
        self::assertSame([null, null], [$card['title'], $card['counterparty']]);
    }

    public function testArchivedCounterpartyStaysButCannotBeChosen(): void
    {
        $this->open(9583);
        $current = $this->counterparty($this->company, 9583);
        $other = $this->counterparty($this->company, 9584);
        $this->deal->setCounterparty($current);
        $current->archive();
        $other->archive();
        $this->em()->flush();

        self::assertSame($current->getId(), $this->call('PUT', '', $this->header(['counterpartyId' => (string) $current->getId()]))['counterparty']['id']);
        self::assertSame('Контрагент не найден или в архиве.', $this->call('PUT', '', $this->header(['counterpartyId' => (string) $other->getId()]), 422)['error']['message']);
    }

    public function testReferencesOfAnotherCompanyAreRefused(): void
    {
        $this->open(9592);
        $stranger = UserBuilder::aUser()->withIndex(9593)->build();
        $foreign = CompanyBuilder::aCompany()->withIndex(9593)->withOwner($stranger)->build();
        $type = ChargeTypeBuilder::aChargeType()->withId(Uuid::uuid7()->toString())->forCompany($foreign)->build();
        foreach ([$stranger, $foreign, $type] as $entity) {
            $this->em()->persist($entity);
        }
        $party = $this->counterparty($foreign, 9593);
        $this->em()->flush();

        $this->call('PUT', '', $this->header(['title' => 'Чужой', 'counterpartyId' => (string) $party->getId()]), 422);
        $this->call('POST', '/charges', ['requestId' => Uuid::uuid7()->toString(), 'chargeTypeId' => (string) $type->getId(), 'recognizedAt' => '2026-12-01', 'amount' => '1'], 422);

        $this->em()->clear();
        $card = $this->call('GET', '');
        self::assertSame([null, null, []], [$card['title'], $card['counterparty'], $card['charges']]);
    }

    public function testTotalBeyondColumnIsRefusedNotCrashed(): void
    {
        $this->open(9594);
        $item = $this->item();
        $item->setAmount('9999999999999999.00');
        $this->em()->flush();
        $this->em()->clear();

        $error = $this->call('POST', '/items', ['requestId' => Uuid::uuid7()->toString(), 'name' => 'Товар', 'kind' => 'good', 'qty' => '1', 'price' => '1'], 422)['error'];

        self::assertSame('Итог сделки слишком большой. Проверьте количество и цену.', $error['message']);
    }

    public function testControlCharactersAreDroppedAndRepeatStillMatches(): void
    {
        $this->open(9595);
        $body = ['requestId' => Uuid::uuid7()->toString(), 'name' => "Ка\0бель", 'kind' => 'good', 'qty' => '1', 'price' => '1', 'unit' => "м\0"];

        self::assertSame('Кабель', $this->call('POST', '/items', $body)['items'][0]['name']);
        $this->em()->clear();
        self::assertSame(['Кабель', 'м'], array_values(array_intersect_key($this->call('POST', '/items', $body)['items'][0], ['name' => 1, 'unit' => 1])));
    }

    public function testWrongTypeIsExplainedInRussian(): void
    {
        $this->open(9596);
        $this->client->jsonRequest('PUT', '/api/deals/'.self::DEAL, [...$this->header(), 'title' => 5], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'deals_api')]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['title' => 'Неверный тип значения.'], json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['error']['fields']);
    }

    public function testItemIsEditedAndRemovedWithTotals(): void
    {
        $this->open(9585);
        $item = $this->item();
        $this->em()->flush();
        $this->em()->clear();
        $path = '/items/'.$item->getId();

        $card = $this->call('PUT', $path, ['name' => 'Провод', 'kind' => 'service', 'qty' => '0.5', 'price' => '0.25']);
        self::assertSame(['Провод', 'service', null, '0.13'], [$card['items'][0]['name'], $card['items'][0]['kind'], $card['items'][0]['unit'], $card['items'][0]['amount']]);
        self::assertSame('0.13', $card['total_amount']);

        $card = $this->call('DELETE', $path);
        self::assertSame([[], '0.00'], [$card['items'], $card['total_amount']]);
        self::assertSame('Позиция не найдена.', $this->call('DELETE', $path, null, 422)['error']['message']);
    }

    public function testConfirmedDealAcceptsOnlyAdjustments(): void
    {
        $this->open(9586);
        $item = $this->item();
        $this->em()->flush();
        self::assertSame('confirmed', $this->call('POST', '/confirm')['status']);

        foreach ([['PUT', '', $this->header()], ['DELETE', '/items/'.$item->getId(), null], ['PUT', '/items/'.$item->getId(), ['name' => 'Провод', 'kind' => 'good', 'qty' => '1', 'price' => '1']], ['POST', '/confirm', null]] as [$method, $path, $body]) {
            self::assertSame('invalid_state', $this->call($method, $path, $body, 409)['error']['code'], $method.' '.$path);
        }

        $this->call('POST', '/adjustments', ['requestId' => Uuid::uuid7()->toString(), 'type' => 'return', 'recognizedAt' => '2026-12-20', 'amount' => '30', 'comment' => 'брак'], 409);

        self::assertSame('cancelled', $this->call('POST', '/cancel')['status']);
        self::assertSame('Сделка уже отменена.', $this->call('POST', '/cancel', null, 409)['error']['message']);
    }

    public function testCorrectionLowersDraftDealAndRepeatDoesNotDoubleIt(): void
    {
        $this->open(9597);
        $this->item();
        $this->em()->flush();
        $body = ['requestId' => Uuid::uuid7()->toString(), 'type' => 'correction', 'recognizedAt' => '2026-12-20', 'amount' => '-30.5', 'comment' => 'ошибка в цене'];

        foreach ([1, 2] as $attempt) {
            $card = $this->call('POST', '/adjustments', $body);
            self::assertSame(['69.50', ['-30.50']], [$card['total_amount'], array_column($card['adjustments'], 'amount')], 'попытка '.$attempt);
        }
        self::assertSame('Эта форма', mb_substr($this->call('POST', '/adjustments', [...$body, 'amount' => '30.5'], 422)['error']['message'], 0, 9));
    }

    #[DataProvider('refusedAdjustmentAmounts')]
    public function testAdjustmentSignIsChecked(string $type, string $amount, string $expected): void
    {
        $this->open(9598);

        $error = $this->call('POST', '/adjustments', ['requestId' => Uuid::uuid7()->toString(), 'type' => $type, 'recognizedAt' => '2026-12-20', 'amount' => $amount], 422)['error'];

        self::assertSame(['amount' => $expected], $error['fields']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function refusedAdjustmentAmounts(): iterable
    {
        yield 'возврат с минусом' => ['return', '-5', 'Сумма должна быть больше нуля.'];
        yield 'скидка с минусом' => ['discount', '-5', 'Сумма должна быть больше нуля.'];
        yield 'нулевое исправление' => ['correction', '0', 'Сумма не должна быть нулевой.'];
        yield 'исправление «минус ноль»' => ['correction', '-0.00', 'Сумма не должна быть нулевой.'];
        yield 'два минуса' => ['correction', '--5', 'Сумма — число до 12 цифр, не больше двух знаков после запятой.'];
    }

    /** @param array<string, string|int|bool|array<string,string>>|null $body */
    #[DataProvider('routes')]
    public function testForeignDealIsNotFound(string $method, string $path, ?array $body): void
    {
        $this->open(9587);
        $stranger = UserBuilder::aUser()->withIndex(9588)->build();
        $foreign = CompanyBuilder::aCompany()->withIndex(9588)->withOwner($stranger)->build();
        $this->deal = DealBuilder::aDeal()->withId('44444444-4444-4444-8444-444444449588')->withStatus(DealStatus::CONFIRMED)->forCompany($foreign)->build();
        foreach ([$stranger, $foreign, $this->deal] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        if ('GET' === $method) {
            $this->call('GET', '/financials', null, 404);
            $this->call('GET', '/cost-sources', null, 404);
            $this->client->request('GET', '/api/deals/financials');
            self::assertSame(0, json_decode((string) $this->client->getResponse()->getContent(), true, 32, \JSON_THROW_ON_ERROR)['total']);
        }
        self::assertSame('not_found', $this->call($method, $path, $body, 404)['error']['code']);
    }

    /** @param array<string, string|int|bool|array<string,string>>|null $body */
    #[DataProvider('routes')]
    public function testReaderSeesCardButCannotChangeIt(string $method, string $path, ?array $body): void
    {
        $this->open(9589);
        $this->loginMember(AccessLevel::READ);
        if ('GET' === $method) {
            $this->call('GET', '/financials', null, 403);
            $this->call('GET', '/cost-sources', null, 403);
            $this->client->request('GET', '/api/deals/financials');
            self::assertResponseStatusCodeSame(403);
        }
        $response = $this->call($method, $path, $body, 'GET' === $method ? 200 : 403);

        self::assertSame('GET' === $method ? null : 'access_denied', $response['error']['code'] ?? null);
    }

    /** @param array<string, string|int|bool|array<string,string>>|null $body */
    #[DataProvider('routes')]
    public function testChangeWithoutTokenIsRefused(string $method, string $path, ?array $body): void
    {
        $this->open(9591);

        $response = $this->call($method, $path, $body, 'GET' === $method ? 200 : 403, 'wrong');

        self::assertSame('GET' === $method ? null : 'invalid_csrf', $response['error']['code'] ?? null);
    }

    /** @return iterable<string, array{string, string, array<string, string|int|bool|array<string,string>>|null}> */
    public static function routes(): iterable
    {
        yield 'форма' => ['POST', '/edit', []];
        $key = ['requestId' => '01936d00-0000-7000-8000-000000000001'];
        $item = ['name' => 'Товар', 'kind' => 'good', 'qty' => '1', 'price' => '1'];
        $money = ['recognizedAt' => '2026-12-01', 'amount' => '1'];
        yield 'карточка' => ['GET', '', null];
        yield 'разнесение' => ['POST', '/costs', [...$key, 'documentId' => self::UNKNOWN, 'operationId' => self::UNKNOWN, 'amount' => '10']];
        yield 'отвязка расхода' => ['POST', '/costs/unlink', ['allocationId' => self::UNKNOWN, 'reason' => 'Проверка']];
        yield 'договор' => ['POST', '/terms', ['version' => 0]];
        yield 'график' => ['POST', '/schedule', [...$key, 'currency' => 'RUB', 'categoryId' => self::UNKNOWN, 'plannedAt' => '2027-01-03', 'gross' => '10.00']];
        yield 'шапка' => ['PUT', '', ['recognizedAt' => '2026-12-01', 'type' => 'sale', 'channel' => 'shop']];
        yield 'подтверждение' => ['POST', '/confirm', null];
        yield 'реализация' => ['POST', '/sales', [...$key, 'currency' => 'RUB', 'kind' => 'act', 'number' => '1', 'signedAt' => '2026-02-28', 'recognizedAt' => '2026-02-28', 'taxDate' => '2026-02-28', 'dueDate' => '2026-03-10', 'categoryId' => self::UNKNOWN, 'gross' => '100.00']];
        yield 'корректировка акта' => ['POST', '/corrections', [...$key, 'saleId' => self::UNKNOWN, 'number' => 'К', 'reason' => 'Скидка', 'signedAt' => '2026-03-01', 'increase' => false, 'lineAmounts' => [self::UNKNOWN => '10']]];
        yield 'возврат' => ['POST', '/refunds', [...$key, 'cashId' => self::UNKNOWN, 'paymentId' => self::UNKNOWN, 'reason' => 'Возврат']];
        yield 'допсоглашение' => ['POST', '/amendments', [...$key, 'number' => 'ДС-1', 'version' => 0, 'reason' => 'Перенос', 'signedAt' => '2026-02-01', 'changes' => ['paymentTerms' => 'В течение месяца']]];
        yield 'отмена реализации' => ['POST', '/sales/cancel', [...$key, 'saleId' => self::UNKNOWN, 'reason' => 'Исправление']];
        yield 'оплата' => ['POST', '/payments', [...$key, 'cashId' => self::UNKNOWN, 'currency' => 'RUB']];
        yield 'отвязка' => ['POST', '/payments/detach', [...$key, 'paymentId' => self::UNKNOWN, 'reason' => 'Исправление']];
        yield 'подтверждение вычета' => ['POST', '/charges/deduction', ['chargeId' => self::UNKNOWN, 'deductibleVat' => '0']];
        yield 'отмена' => ['POST', '/cancel', null];
        yield 'новая позиция' => ['POST', '/items', [...$key, ...$item]];
        yield 'правка позиции' => ['PUT', '/items/'.self::UNKNOWN, $item];
        yield 'удаление позиции' => ['DELETE', '/items/'.self::UNKNOWN, null];
        yield 'новый расход' => ['POST', '/charges', [...$key, ...$money, 'chargeTypeId' => self::UNKNOWN]];
        yield 'удаление расхода' => ['DELETE', '/charges/'.self::UNKNOWN, null];
        yield 'корректировка' => ['POST', '/adjustments', [...$key, ...$money, 'type' => 'return']];
    }

    /**
     * @param array<string, string|int|bool|array<array-key, string|int|array<string,string|null>>|null>|null $body
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, ?array $body = null, int $status = 200, ?string $token = null): array
    {
        $this->client->jsonRequest($method, '/api/deals/'.$this->deal->getId().$path, $body ?? [], ['HTTP_X_CSRF_TOKEN' => $token ?? $this->csrfToken($this->client, 'deals_api')]);
        self::assertResponseStatusCodeSame($status);

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private function header(array $values = []): array
    {
        return [...['recognizedAt' => '2026-12-10', 'type' => 'project', 'channel' => 'wholesale'], ...$values];
    }

    private function item(): DealItem
    {
        $item = new DealItem(name: 'Кабель', kind: DealItemKind::GOOD, qty: '2.00', price: '50.00', amount: '100.00', lineIndex: 1, deal: $this->deal, unit: 'м');
        $this->deal->addItem($item);
        $this->em()->persist($item);

        return $item;
    }

    private function counterparty(Company $company, int $index): Counterparty
    {
        $party = CounterpartyBuilder::aCounterparty()->withIndex($index)->withId(Uuid::uuid7()->toString())->withCompany($company)->build();
        $this->em()->persist($party);

        return $party;
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, true, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true, true])]
    public function testReturnMoneyAndAdjustRevenueSeparately(bool $advance, bool $distributed = false, bool $increase = false): void
    {
        $this->open(9626);
        $party = $this->counterparty($this->company, 9626);
        $this->deal->setCounterparty($party);
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($this->company)->build();
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount('97.60');
        $incoming = $builder->withDirection(CashDirection::INFLOW)->build()->setCounterparty($party)->setOccurredAt(new \DateTimeImmutable('2026-01-15'));
        $category = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $category->setName('Выручка')->setFlow(PLFlow::INCOME)->setType(PLCategoryType::LEAF_INPUT);
        $dds = new \App\Cash\Entity\Transaction\CashflowCategory(Uuid::uuid7()->toString(), $this->company);
        $dds->setName('Возврат покупателю')->setOperationType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::OUTFLOW);
        $dds->setPlCategory($category);
        $this->em()->persist($dds);
        $outgoing = $builder->withCashflowCategory($dds)->withId(Uuid::uuid7()->toString())->withAmount('24.40')->withDirection(CashDirection::OUTFLOW)->build()->setCounterparty($party)->setOccurredAt(new \DateTimeImmutable('2026-04-15'));
        $old = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount('48.80')->withDirection(CashDirection::INFLOW)->build()->setCounterparty($party)->setOccurredAt(new \DateTimeImmutable('2026-02-20'));
        $late = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount($increase && $distributed ? '122.00' : '48.80')->withDirection(CashDirection::INFLOW)->build()->setCounterparty($party)->setOccurredAt(new \DateTimeImmutable('2026-04-20'));
        $extra = $builder->withId(Uuid::uuid7()->toString())->withAmount('73.20')->build()->setCounterparty($party)->setOccurredAt(new \DateTimeImmutable('2026-04-16'));
        $companyId = (string) $this->company->getId();
        $profile = new CompanyTaxProfile($companyId, TaxRegime::OSNO, VatMode::GENERAL, null, new \DateTimeImmutable());
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $this->company, 'Услуги');
        foreach ([$project, $account, $incoming, $outgoing, $extra, $late, $old, $category, $profile] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        (self::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, (string) $this->owner->getId(), new \DateTimeImmutable('2026-01-01'));
        $this->call('POST', '/items', ['requestId' => $line = Uuid::uuid7()->toString(), 'name' => 'Услуга', 'kind' => 'service', 'qty' => '1', 'price' => '122', 'vatMode' => 'included', 'vatRate' => 22]);
        $this->call('POST', '/confirm');
        if ($increase && $distributed) {
            $this->call('POST', '/sales', ['requestId' => $sale = Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => '1', 'signedAt' => '2026-02-01', 'recognizedAt' => '2026-02-01', 'taxDate' => '2026-02-01', 'dueDate' => '2026-03-01', 'projectId' => $project->getId(), 'categoryId' => $category->getId(), 'gross' => '122']);
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $old->getId(), 'currency' => 'RUB', 'advances' => [(string) $this->deal->getId() => '48.80']]);
            $this->call('POST', '/corrections', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $sale, 'number' => 'К', 'signedAt' => '2026-05-01', 'reason' => 'Доплата', 'increase' => true, 'lineAmounts' => [$line => '48.80']]);
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $late->getId(), 'currency' => 'RUB'] + ($advance ? ['saleAmounts' => [$sale => '122']] : []));
            $report = $this->call('GET', '/financials?from=2026-04-01&asOf=2026-04-30');
            self::assertSame(['0.00', '0.00'], [$report['summary']['advance_vat'], $report['summary']['debt']]);
            self::assertSame('48.80', $report['payments'][0]['available']);

            return;
        }
        $this->call('POST', '/payments', ['requestId' => $payment = Uuid::uuid7()->toString(), 'currency' => 'RUB', 'cashId' => $incoming->getId()] + ($distributed ? ['advances' => [(string) $this->deal->getId() => '97.60']] : []));
        $db = $this->em()->getConnection();
        $refund = ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $outgoing->getId(), 'reason' => 'Возврат покупателю'];
        if ($increase && $advance) {
            $this->call('POST', '/sales', ['requestId' => $sale = Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => '1', 'signedAt' => '2026-02-01', 'recognizedAt' => '2026-02-01', 'taxDate' => '2026-02-01', 'dueDate' => '2026-03-01', 'projectId' => $project->getId(), 'categoryId' => $category->getId(), 'gross' => '122.00']);
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $late->getId(), 'currency' => 'RUB']);
            $this->call('POST', '/corrections', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $sale, 'signedAt' => '2026-05-01', 'number' => 'К-5', 'increase' => true, 'reason' => 'Доплата', 'lineAmounts' => [$line => '48.80']]);
            $may = $this->call('GET', '/financials?from=2026-05-01&asOf=2026-05-31')['summary'];
            self::assertSame(['24.40', '0.00', '4.40'], [$may['debt'], $may['advance'], $may['offset_vat']]);
            self::assertSame([], (self::getContainer()->get(\App\Settlement\Application\ReconcileSettlementRegisterAction::class))($companyId)->differences);

            return;
        }
        if ($advance) {
            $refund['paymentId'] = $payment;
        } else {
            $this->call('POST', '/sales', ['requestId' => $sale = Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => '1', 'signedAt' => '2026-02-01', 'recognizedAt' => '2026-02-01', 'taxDate' => '2026-02-01', 'dueDate' => '2026-03-01', 'projectId' => $project->getId(), 'categoryId' => $category->getId(), 'gross' => '122.00']);
            $change = ['requestId' => Uuid::uuid7()->toString(), 'number' => 'К-1', 'saleId' => $sale, 'signedAt' => '2026-03-01', 'increase' => false, 'reason' => 'Скидка', 'lineAmounts' => [$line => '48.80']];
            $db->update('companies', ['finance_lock_before' => '2026-04-01'], ['id' => $companyId]);
            $this->call('POST', '/corrections', $change, 422);
            $db->update('companies', ['finance_lock_before' => '2026-03-01'], ['id' => $companyId]);
            $this->call('POST', '/corrections', $change);
            $this->call('POST', '/corrections', $change);
            $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $sale, 'reason' => 'Отмена'], 422);
            $this->call('POST', '/corrections', ['increase' => true] + $change, 422);
            $this->call('POST', '/corrections', ['requestId' => Uuid::uuid7()->toString(), 'number' => 'К-2', 'lineAmounts' => [$line => '74']] + $change, 422);
            $feb = $this->call('GET', '/financials?asOf=2026-02-28')['summary'];
            self::assertSame(['100.00', '24.40'], [$feb['revenue'], $feb['debt']]);
            $march = $this->call('GET', '/financials?from=2026-03-01&asOf=2026-03-31')['summary'];
            self::assertSame(['-40.00', '-8.80', '0.00', '24.40'], [$march['revenue'], $march['vat'], $march['debt'], $march['refund_due']]);
            self::assertSame('-40.00', $this->em()->getConnection()->fetchOne("SELECT sum(amount_income) FROM pl_daily_totals WHERE company_id=? AND date='2026-03-01'", [$companyId]));
            $export = self::getContainer()->get(\App\Finance\Infrastructure\Export\PlOperationJsonExporter::class)->export($companyId, 'Тест', new \DateTimeImmutable());
            self::assertTrue($export['operations'][0]['refund']);
            self::assertSame('-40.00', $this->call('GET', '/financials?filter=posted&from=2026-03-01&asOf=2026-03-31')['summary']['revenue']);
            if ($increase) {
                $this->call('POST', '/corrections', ['requestId' => Uuid::uuid7()->toString(), 'number' => 'К-4', 'signedAt' => '2026-04-10', 'increase' => true] + $change);
                $report = $this->call('GET', '/financials');
                self::assertSame(['24.40', '0.00'], [$report['summary']['debt'], $report['summary']['refund_due']]);
                self::assertSame('0.00', $report['corrections'][1]['available']);
                self::assertSame([], (self::getContainer()->get(\App\Settlement\Application\ReconcileSettlementRegisterAction::class))($companyId)->differences);

                return;
            }
            $db->update('companies', ['finance_lock_before' => null], ['id' => $companyId]);
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $old->getId(), 'currency' => 'RUB'], 422);
            $refund['correctionId'] = $change['requestId'];
        }
        $db->update('companies', ['finance_lock_before' => '2026-05-01'], ['id' => $companyId]);
        $this->call('POST', '/refunds', $refund, 422);
        $db->update('companies', ['finance_lock_before' => null], ['id' => $companyId]);
        $this->call('POST', '/refunds', ['correctionId' => self::UNKNOWN, 'paymentId' => self::UNKNOWN] + $refund, 422);
        $this->call('POST', '/refunds', $refund);
        $this->call('POST', '/refunds', $refund);
        $this->call('POST', '/refunds', ['requestId' => Uuid::uuid7()->toString()] + $refund, 422);
        $report = $this->call('GET', '/financials?from=2026-04-01&asOf=2026-04-30');
        self::assertTrue($report['payments'][0]['protected']);
        $april = $report['summary'];
        self::assertSame(['73.20', '0.00', '0.00', $advance ? '73.20' : '0.00', $advance ? '4.40' : '0.00'], [$april['received'], $april['revenue'], $april['refund_due'], $april['advance'], $april['refund_vat']]);
        if ($advance) {
            $this->call('POST', '/cancel', null, 409);
        }
        $this->call('POST', '/refunds', ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $extra->getId()] + $refund, $advance ? 200 : 422);
        $this->call('POST', '/payments/detach', ['requestId' => Uuid::uuid7()->toString(), 'paymentId' => $payment, 'reason' => 'Ошибка'], 422);
        $reconcile = self::getContainer()->get(\App\Settlement\Application\ReconcileSettlementRegisterAction::class);
        self::assertSame([], $reconcile($companyId)->differences);
        if ($advance) {
            $this->call('POST', '/cancel');
        } else {
            $before = $this->call('GET', '/financials?from=2026-03-01&asOf=2026-03-31');
            self::assertSame('24.40', $before['corrections'][0]['available']);
            self::assertNull($before['summary']['marginPercent']);

            $this->call('POST', '/corrections', ['requestId' => Uuid::uuid7()->toString(), 'number' => 'К-3', 'increase' => true, 'signedAt' => '2026-05-01'] + $change);
            self::assertSame('48.80', $this->call('GET', '/financials')['summary']['debt']);
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $late->getId(), 'currency' => 'RUB', 'saleAmounts' => [$sale => '48.80']]);
            self::assertSame('8.80', $this->call('GET', '/financials?from=2026-04-01&asOf=2026-04-30')['summary']['advance_vat']);
            self::assertSame('8.80', $this->call('GET', '/financials?from=2026-05-01&asOf=2026-05-31')['summary']['offset_vat']);
        }
    }

    public function testRefundSourceMustBeAnOutgoingTransactionOfTheBuyer(): void
    {
        $this->open(9627);
        $party = $this->counterparty($this->company, 9627);
        $other = $this->counterparty($this->company, 9628);
        $this->deal->setCounterparty($party);
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($this->company)->build();
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount('110.00');
        $incoming = $builder->withDirection(CashDirection::INFLOW)->build()->setCounterparty($party);
        $outgoing = $builder->withId(Uuid::uuid7()->toString())->withDirection(CashDirection::OUTFLOW)->build()->setCounterparty($party);
        $foreign = $builder->withId(Uuid::uuid7()->toString())->build()->setCounterparty($other);
        foreach ([$account, $incoming, $outgoing, $foreign] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $choices = $this->call('GET', '/financials')['choices'];
        self::assertSame([(string) $outgoing->getId()], array_column($choices['outflows'], 'id'));
        $cash = self::getContainer()->get(\App\Cash\Facade\CashFacade::class);
        $companyId = (string) $this->company->getId();
        $this->em()->getConnection()->transactional(function () use ($cash, $companyId, $outgoing, $incoming): void {
            self::assertSame('110.00', $cash->dealRefund($companyId, (string) $outgoing->getId())->amount->toDecimalString());
            $this->expectException(\DomainException::class);
            $cash->dealRefund($companyId, (string) $incoming->getId());
        });
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false, true])]
    public function testDistributeReceiptAndCancelAllShares(bool $cancelSale, bool $multiple = false, bool $early = false): void
    {
        $this->open(9722);
        $party = $this->counterparty($this->company, 9722);
        $first = $this->deal;
        $first->setCounterparty($party);
        $other = DealBuilder::aDeal()->withId(Uuid::uuid7()->toString())->withNumber('D-2')->forCompany($this->company)->build();
        $other->setCounterparty($party);
        $foreign = DealBuilder::aDeal()->withId(Uuid::uuid7()->toString())->withNumber('D-3')->forCompany($this->company)->build();
        $foreign->setCounterparty($this->counterparty($this->company, 9723));
        $this->em()->persist($foreign);
        $companyId = (string) $this->company->getId();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($this->company)->build();
        $cash = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount('100000.00')->withDirection(CashDirection::INFLOW)->build();
        $cash->setOccurredAt(new \DateTimeImmutable($early ? '2026-01-15' : '2026-03-05'))->setCounterparty($party);
        if ($multiple) {
            $later = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount('10.00')->withDirection(CashDirection::INFLOW)->build();
            $later->setOccurredAt(new \DateTimeImmutable('2026-03-05'))->setCounterparty($party);
            $this->em()->persist($later);
        }
        if ($early && !$cancelSale) {
            for ($n = 0; $n < 100; ++$n) {
                $recent = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount('1.00')->withDirection(CashDirection::INFLOW)->build();
                $recent->setOccurredAt(new \DateTimeImmutable('2026-03-15'))->setCounterparty($party);
                $this->em()->persist($recent);
            }
        }
        $category = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $category->setName('Выручка')->setFlow(PLFlow::INCOME)->setType(PLCategoryType::LEAF_INPUT);
        foreach ([$account, $cash, $other, $category, new CompanyTaxProfile($companyId, TaxRegime::OSNO, VatMode::GENERAL, null, new \DateTimeImmutable())] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        (self::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, (string) $this->owner->getId(), new \DateTimeImmutable('2026-01-01'));
        foreach ([$foreign, $other, $first] as $deal) {
            $this->deal = $deal;
            $this->call('POST', '/items', ['requestId' => $lineId = Uuid::uuid7()->toString(), 'name' => 'Услуга', 'kind' => 'service', 'qty' => '2', 'price' => '61000', 'vatMode' => 'included', 'vatRate' => 22]);
            $this->call('POST', '/confirm');
        }
        if ($cancelSale && !$early) {
            $legacy = ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $cash->getId(), 'currency' => 'RUB'];
            $this->call('POST', '/payments', $legacy);
            $this->call('POST', '/payments/detach', ['requestId' => Uuid::uuid7()->toString(), 'paymentId' => $legacy['requestId'], 'reason' => 'Разбить по сделкам']);
        }
        $sale = ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => 'A', 'signedAt' => '2026-02-01', 'recognizedAt' => '2026-02-01', 'taxDate' => '2026-02-01', 'dueDate' => '2026-02-28', 'categoryId' => $category->getId(), 'gross' => '122000.00'];
        if ($multiple) {
            $firstAct = ['gross' => '61000.00', 'quantities' => [$lineId => '1']] + $sale;
            $secondAct = ['requestId' => Uuid::uuid7()->toString(), 'number' => 'B'] + $firstAct;
            $this->call('POST', '/sales', $firstAct);
            $this->call('POST', '/sales', $secondAct);
            $payment = ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $cash->getId(), 'currency' => 'RUB'];
            $this->call('POST', '/payments', ['saleAmounts' => [$firstAct['requestId'] => '61000.01']] + $payment, 422);
            $this->call('POST', '/payments', ['saleAmounts' => [$firstAct['requestId'] => '10000', $secondAct['requestId'] => '50000'], 'advances' => [(string) $first->getId() => '12200', (string) $other->getId() => '12200']] + $payment);
            $card = $this->call('GET', '/financials');
            $debts = array_column($card['sales'], 'outstanding', 'number');
            self::assertSame(['51000.00', '11000.00'], [$debts['A'], $debts['B']]);
            self::assertSame('12200.00', $card['summary']['advance']);
            self::assertSame('2200.00', $card['summary']['advance_vat']);
            $this->call('POST', '/payments', ['cashId' => $later->getId(), 'requestId' => Uuid::uuid7()->toString(), 'advances' => [(string) $first->getId() => '10']] + $payment);
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'saleAmounts' => [$secondAct['requestId'] => '11000']] + $payment);
            $after = $this->call('GET', '/financials');
            self::assertSame('4600.00', $after['choices']['receipts'][0]['available']);
            self::assertSame('12210.00', $after['summary']['advance']);
            self::assertSame('51000.00', $after['summary']['debt']);
            self::assertSame('460000', (string) $this->em()->getConnection()->fetchOne("SELECT sum(delta_amount_minor) FROM settlement_movements WHERE company_id=? AND bucket='unallocated_in'", [$companyId]));

            $this->call('POST', '/payments/detach', ['requestId' => Uuid::uuid7()->toString(), 'paymentId' => $after['payments'][0]['id'], 'distributionVersion' => $after['payments'][0]['distribution_version'], 'reason' => 'Повторное назначение']);
            $restored = $this->call('GET', '/financials')['summary'];
            self::assertSame('10.00', $restored['advance']);
            self::assertSame('122000.00', $restored['debt']);

            return;
        }
        $this->call('POST', '/sales', $sale);
        $otherId = (string) $other->getId();
        $input = ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $cash->getId(), 'currency' => 'RUB', 'saleAmounts' => [$sale['requestId'] => '60000'], 'advances' => [$otherId => '24400']];
        if ($early) {
            $input['saleAmounts'] = [$sale['requestId'] => '61000'];
            if ($cancelSale) {
                $this->deal = $other;
                unset($input['advances']);
            }
            $this->call('POST', '/payments', $input);
            if ($cancelSale) {
                self::assertNull($this->em()->getConnection()->fetchOne('SELECT currency FROM deals WHERE company_id=? AND id=?', [$companyId, $otherId]));
                $this->deal = $first;
            }
            $jan = $this->call('GET', '/financials?asOf=2026-01-31')['summary'];
            self::assertSame(['61000.00', '11000.00', '0.00'], [$jan['advance'], $jan['advance_vat'], $jan['offset_vat']]);
            $feb = $this->call('GET', '/financials?from=2026-02-01&asOf=2026-02-28')['summary'];
            self::assertSame(['61000.00', '0.00', '11000.00'], [$feb['debt'], $feb['advance'], $feb['offset_vat']]);
            if ($cancelSale) {
                $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $sale['requestId'], 'reason' => 'Ошибочный акт']);
                self::assertSame('61000.00', $this->call('GET', '/financials')['summary']['advance']);
            }
            $payment = $this->call('GET', '/financials')['payments'][0];
            $this->call('POST', '/payments/detach', ['requestId' => Uuid::uuid7()->toString(), 'paymentId' => $payment['id'], 'reason' => 'Перенос', 'distributionVersion' => $payment['distribution_version']]);
            $released = array_column($this->call('GET', '/financials')['choices']['receipts'], 'available', 'id');
            self::assertSame('100000.00', $released[$cash->getId()] ?? null);
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'cashId' => $cash->getId(), 'advances' => [$otherId => '100000']]);
            $this->deal = $other;
            $new = $this->call('GET', '/financials');
            $latest = $new['payments'][array_key_last($new['payments'])];
            self::assertSame('2026-01-15', $latest['paid_at']);
            self::assertSame('2026-02-01', $latest['assigned_at']);
            $priorMonth = $this->call('GET', '/financials?asOf=2026-01-31')['summary'];
            self::assertSame(['100000.00', '100000.00', '0.00'], [$priorMonth['inflow'], $priorMonth['unallocated'], $priorMonth['advance_vat']]);
            self::assertTrue($new['summary']['date_difference']);
            self::assertSame('0.00', $this->call('GET', '/financials?asOf=2026-01-31')['summary']['advance']);
            self::assertSame('100000.00', $new['summary']['advance']);

            return;
        }
        $this->call('POST', '/payments', ['advances' => [$otherId => '40000.01']] + $input, 422);
        $this->call('POST', '/payments', ['advances' => [(string) $foreign->getId() => '40000']] + $input, 422);
        $this->call('POST', '/payments', ['saleAmounts' => [Uuid::uuid7()->toString() => '10']] + $input, 422);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM deal_payments WHERE company_id=? AND detached_at IS NULL', [$companyId]));
        $this->call('POST', '/payments', ['advances' => [Uuid::uuid7()->toString() => '4000']] + $input, 422);
        $this->call('POST', '/payments', $input);
        $this->call('POST', '/payments', $input);
        $this->call('POST', '/payments', ['advances' => [$otherId => '10']] + $input, 422);
        $data = $this->call('GET', '/financials');
        self::assertSame('60000.00', $data['summary']['received']);
        self::assertSame('62000.00', $data['summary']['debt']);
        self::assertSame('15600.00', $data['choices']['receipts'][0]['available']);
        $data['payments'] = array_values(array_filter($data['payments'], static fn (array $payment): bool => null === $payment['detached_at']));
        self::assertCount(2, $data['payments'][0]['shares']);
        self::assertCount(2, $data['choices']['paymentTargets']);
        self::assertSame('62000.00', array_column($data['choices']['paymentTargets'], 'due', 'sale_id')[$sale['requestId']]);
        $oldVersion = $data['payments'][0]['distribution_version'];
        if ($cancelSale) {
            $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $sale['requestId'], 'reason' => 'Ошибочный акт']);
            $after = $this->call('GET', '/financials');
            self::assertSame('75600.00', $after['choices']['receipts'][0]['available']);
            self::assertSame('60000.00', $after['summary']['unallocated']);
            $this->call('POST', '/payments/detach', ['requestId' => Uuid::uuid7()->toString(), 'paymentId' => $data['payments'][0]['id'], 'reason' => 'Проверка', 'distributionVersion' => $oldVersion], 422);
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'advances' => [$otherId => '75600'], 'currency' => 'RUB', 'cashId' => $cash->getId()]);
            $moved = $this->call('GET', '/financials');
            self::assertSame('0.00', $moved['summary']['received']);
            self::assertSame('0.00', $moved['summary']['unallocated']);
            self::assertSame([], $moved['choices']['receipts']);
            $this->call('POST', '/sales', ['requestId' => $corrected = Uuid::uuid7()->toString(), 'number' => 'A2'] + $sale);
            self::assertSame('122000.00', $this->call('GET', '/financials')['summary']['debt']);
            $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $corrected, 'reason' => 'Отмена договора']);
            $this->call('POST', '/cancel');
            $this->deal = $other;
            self::assertSame('100000.00', $this->call('GET', '/financials')['summary']['advance']);
            $this->call('POST', '/sales', ['requestId' => Uuid::uuid7()->toString(), 'number' => 'B', 'signedAt' => '2026-03-10', 'recognizedAt' => '2026-03-10', 'taxDate' => '2026-03-10', 'dueDate' => '2026-03-15'] + $sale);
            $posted = $this->call('GET', '/financials')['summary'];
            self::assertSame('22000.00', $posted['debt']);
            self::assertSame($posted['advance_vat'], $posted['offset_vat']);

            $paid = $this->call('GET', '/financials')['payments'][0];
            $this->call('POST', '/payments/detach', ['requestId' => Uuid::uuid7()->toString(), 'paymentId' => $paid['id'], 'reason' => 'Изменить распределение', 'distributionVersion' => $paid['distribution_version']]);
            $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'cashId' => $cash->getId(), 'advances' => [$otherId => '100000']]);
            self::assertSame('100000.00', $this->call('GET', '/financials')['summary']['advance']);

            return;
        }
        $this->deal = $other;
        $data = $this->call('GET', '/financials');
        self::assertSame('24400.00', $data['summary']['advance']);
        self::assertSame('4400.00', $data['summary']['advance_vat']);
        $add = ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $cash->getId(), 'currency' => 'RUB', 'advances' => [$otherId => '15600']];
        $this->call('POST', '/payments', ['advances' => [$otherId => '15600.01']] + $add, 422);
        $this->call('POST', '/payments', $add);
        $this->call('POST', '/payments', $add);
        $data = $this->call('GET', '/financials');
        self::assertSame([3, 0], array_map(static fn (array $payment): int => count($payment['shares']), $data['payments']));
        self::assertSame('40000.00', $data['summary']['advance']);
        $db = $this->em()->getConnection();
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(DISTINCT item_id) FROM deal_payments WHERE company_id=?', [$companyId]));
        self::assertSame('4000000', (string) $db->fetchOne("SELECT sum(delta_amount_minor) FROM settlement_movements WHERE company_id=? AND bucket='advance_received'", [$companyId]));
        $detach = ['requestId' => Uuid::uuid7()->toString(), 'paymentId' => $data['payments'][0]['id'], 'reason' => 'Переназначение'];
        $this->call('POST', '/payments/detach', $detach, 422);
        $this->call('POST', '/payments/detach', ['distributionVersion' => $oldVersion] + $detach, 422);
        $detach['distributionVersion'] = $data['payments'][0]['distribution_version'];
        $db->update('companies', ['finance_lock_before' => '2026-04-01'], ['id' => $companyId]);
        $this->call('POST', '/payments/detach', $detach, 422);
        $db->update('companies', ['finance_lock_before' => null], ['id' => $companyId]);
        $this->call('POST', '/payments/detach', $detach);
        $this->call('POST', '/payments/detach', $detach);
        self::assertSame('0.00', $this->call('GET', '/financials')['summary']['advance']);
        $this->deal = $first;
        self::assertSame('122000.00', $this->call('GET', '/financials')['summary']['debt']);
        self::assertSame('10000000', (string) $this->em()->getConnection()->fetchOne("SELECT sum(delta_amount_minor) FROM settlement_movements WHERE company_id=? AND bucket='unallocated_in'", [$companyId]));
        $this->deal = $other;
        $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'cashId' => $cash->getId(), 'currency' => 'RUB']);
        self::assertSame('100000.00', $this->call('GET', '/financials')['summary']['advance']);
    }

    public function testPriceAmendmentPreservesAdvanceAndItsVat(): void
    {
        $this->open(9736);
        $party = $this->counterparty($this->company, 9736);
        $this->deal->setCounterparty($party);
        $companyId = (string) $this->company->getId();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($this->company)->build();
        $cash = CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($account)->withAmount('244.00')->withDirection(CashDirection::INFLOW)->build();
        $cash->setOccurredAt(new \DateTimeImmutable('2026-01-15'))->setCounterparty($party);
        foreach ([$account, $cash, new CompanyTaxProfile($companyId, TaxRegime::OSNO, VatMode::GENERAL, null, new \DateTimeImmutable())] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        (self::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, (string) $this->owner->getId(), new \DateTimeImmutable('2026-01-01'));
        $this->call('POST', '/items', ['requestId' => $line = Uuid::uuid7()->toString(), 'name' => 'Сервис', 'kind' => 'service', 'qty' => '1', 'price' => '200', 'vatMode' => 'extra', 'vatRate' => 22]);
        $this->call('POST', '/confirm');
        $this->call('POST', '/payments', ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'cashId' => $cash->getId()]);
        $this->em()->getConnection()->insert('deal_terms', ['company_id' => $companyId, 'deal_id' => self::DEAL, 'manager_id' => self::UNKNOWN, 'comment' => '', 'version' => 1]);
        $before = $this->call('GET', '/financials');
        $request = ['requestId' => Uuid::uuid7()->toString(), 'number' => 'ДС-2', 'remainingAmounts' => [$line => '122'], 'expectedRemaining' => [$line => '244.00'], 'signedAt' => '2026-02-01', 'reason' => 'Скидка', 'version' => 1];
        $this->call('POST', '/amendments', $request);
        $this->call('POST', '/amendments', $request);
        $after = $this->call('GET', '/financials');
        self::assertSame($before['payments'], $after['payments']);
        self::assertSame('', $after['terms']['comment']);
        self::assertSame(self::UNKNOWN, $after['terms']['manager_id']);
        self::assertSame('244.00', $after['summary']['advance']);
        self::assertSame('44.00', $after['summary']['advance_vat']);
        self::assertSame('122.00', $after['summary']['gross']);
        self::assertSame('22.00', $after['summary']['planned_vat']);
        self::assertCount(1, $after['amendments']);
    }

    public function testAmendmentKeepsPostedActAndChecksVersionForNextOne(): void
    {
        $this->open(9735);
        $party = $this->counterparty($this->company, 9735);
        $this->deal->setCounterparty($party);
        $companyId = (string) $this->company->getId();
        $category = new PLCategory(Uuid::uuid7()->toString(), $this->company);
        $category->setName('Выручка')->setFlow(PLFlow::INCOME)->setType(PLCategoryType::LEAF_INPUT);
        $profile = new CompanyTaxProfile($companyId, TaxRegime::OSNO, VatMode::GENERAL, null, new \DateTimeImmutable());
        $this->em()->persist($category);
        $this->em()->persist($profile);
        $this->em()->flush();
        $db = $this->em()->getConnection();
        (self::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, (string) $this->owner->getId(), new \DateTimeImmutable('2026-01-01'));
        $this->call('POST', '/items', ['requestId' => $line = Uuid::uuid7()->toString(), 'name' => 'Сервис', 'kind' => 'service', 'qty' => '2', 'price' => '122', 'vatMode' => 'included', 'vatRate' => 22]);
        $this->call('POST', '/confirm');
        $first = ['requestId' => Uuid::uuid7()->toString(), 'currency' => 'RUB', 'kind' => 'act', 'number' => '1', 'signedAt' => '2026-01-15', 'recognizedAt' => '2026-01-15', 'taxDate' => '2026-01-15', 'dueDate' => '2026-01-31', 'categoryId' => $category->getId(), 'gross' => '122.00', 'quantities' => [$line => '1']];
        $this->call('POST', '/sales', $first);
        $this->call('POST', '/amendments', ['requestId' => Uuid::uuid7()->toString(), 'version' => 0, 'number' => 'Срок', 'reason' => 'Перенос', 'signedAt' => '2026-02-01', 'changes' => ['plannedDate' => '2026-03-01']]);
        $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $first['requestId'], 'reason' => 'Уточнение']);
        $first = ['termsVersion' => 1, 'requestId' => Uuid::uuid7()->toString()] + $first;
        $this->call('POST', '/sales', $first);
        $before = $this->call('GET', '/financials');
        $request = ['requestId' => Uuid::uuid7()->toString(), 'number' => 'ДС-01', 'remainingAmounts' => [$line => '244'], 'expectedRemaining' => [$line => '122.00'], 'signedAt' => '2026-02-01', 'reason' => 'Перенос', 'version' => 1, 'changes' => ['plannedDate' => '2026-03-10']];
        $db->update('companies', ['finance_lock_before' => '2026-02-02'], ['id' => $companyId]);
        $this->call('POST', '/amendments', $request, 422);
        $db->update('companies', ['finance_lock_before' => '2026-02-01'], ['id' => $companyId]);
        $this->call('POST', '/amendments', ['expectedRemaining' => [$line => '244']] + $request, 409);
        $this->call('POST', '/amendments', ['remainingAmounts' => [$line => '0']] + $request, 422);
        $this->call('POST', '/amendments', $request);
        $this->call('POST', '/sales', $first);
        $after = $this->call('GET', '/financials');
        self::assertSame($before['sales'], $after['sales']);
        self::assertSame(2, $after['terms']['version']);
        $past = $this->call('GET', '/financials?asOf=2026-01-31');
        self::assertNull($past['terms']);
        self::assertSame('244.00', $past['summary']['gross']);
        self::assertSame('44.00', $past['summary']['planned_vat']);
        self::assertSame('366.00', $after['summary']['gross']);
        self::assertSame('66.00', $after['summary']['planned_vat']);
        foreach (['vat', 'debt', 'revenue', 'profit', 'cost', 'received'] as $name) {
            self::assertSame($before['summary'][$name], $after['summary'][$name]);
        }
        $db->update('companies', ['finance_lock_before' => null], ['id' => $companyId]);
        $this->call('POST', '/sales/cancel', ['requestId' => Uuid::uuid7()->toString(), 'saleId' => $first['requestId'], 'reason' => 'Отмена'], 422);
        $next = ['gross' => '244.00', 'requestId' => Uuid::uuid7()->toString(), 'number' => '2', 'signedAt' => '2026-03-10', 'recognizedAt' => '2026-03-10', 'taxDate' => '2026-03-10', 'dueDate' => '2026-04-01'] + $first;
        unset($next['termsVersion']);
        $this->call('POST', '/sales', $next, 409);
        $this->call('POST', '/sales', ['termsVersion' => 2, 'signedAt' => '2026-01-30'] + $next, 422);
        $this->call('POST', '/sales', ['termsVersion' => 0] + $next, 409);
        $this->call('POST', '/sales', ['termsVersion' => 2] + $next);
        self::assertSame('300.00', $this->call('GET', '/financials')['summary']['revenue']);
        $this->client->request('GET', '/api/deals/financials?groupBy=deal');
        self::assertResponseIsSuccessful();
        $analytics = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(1, $analytics['totals']['missing']);
        self::assertNull($analytics['totals']['plan']);
        self::assertCount(2, $analytics['items'][0]['documents']);
        $this->call('POST', '/amendments', ['version' => 2, 'signedAt' => '2026-03-11', 'requestId' => Uuid::uuid7()->toString()] + $request, 422);
    }

    public function testSignedAmendmentsKeepVersionsAndDoNotCreateRevenue(): void
    {
        $this->open(9734);
        $party = $this->counterparty($this->company, 9734);
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $this->company, 'Новый проект');
        $this->em()->persist($project);
        $this->deal->setCounterparty($party);
        $this->em()->flush();
        $this->call('POST', '/items', ['requestId' => Uuid::uuid7()->toString(), 'name' => 'Сервис', 'kind' => 'service', 'qty' => '1', 'price' => '122', 'vatMode' => 'included', 'vatRate' => 22]);
        $this->call('POST', '/terms', ['version' => 0, 'contractNumber' => 'Д-8', 'contractDate' => '2026-01-01', 'paymentTerms' => 'До 1 марта', 'comment' => 'Исходный']);
        $request = ['requestId' => Uuid::uuid7()->toString(), 'number' => 'ДС-1', 'signedAt' => '2026-02-01', 'reason' => 'Перенос', 'version' => 1, 'changes' => ['paymentTerms' => 'До 1 апреля', 'plannedDate' => '2026-03-20', 'projectId' => (string) $project->getId()]];
        $this->call('POST', '/amendments', $request, 409);
        $this->call('POST', '/confirm');
        $this->call('POST', '/terms', ['version' => 1, 'comment' => 'В обход соглашения'], 409);
        $this->call('POST', '/amendments', ['changes' => ['managerId' => self::UNKNOWN]] + $request, 422);
        $this->call('POST', '/amendments', ['changes' => ['contractNumber' => 'Подмена']] + $request, 422);
        $this->call('POST', '/amendments', ['changes' => ['comment' => 'Исходный']] + $request, 422);
        $this->call('POST', '/amendments', $request);
        $this->call('POST', '/amendments', ['reason' => 'Иное'] + $request, 422);
        $second = ['requestId' => Uuid::uuid7()->toString(), 'number' => 'ДС-2', 'signedAt' => '2026-03-02', 'changes' => ['comment' => 'Вторая версия']] + $request;
        $this->call('POST', '/amendments', $second, 409);
        $this->call('POST', '/amendments', ['version' => 2] + $second);
        $this->call('POST', '/amendments', $request);
        $data = $this->call('GET', '/financials');
        self::assertSame([3, 2], array_column($data['amendments'], 'version'));
        $this->call('POST', '/edit', ['terms' => ['version' => 3, 'comment' => 'В обход истории']], 409);
        self::assertSame('Вторая версия', $data['terms']['comment']);
        self::assertSame('До 1 апреля', $data['terms']['payment_terms']);
        self::assertSame('Д-8', $data['terms']['contract_number']);
        self::assertSame('0.00', $data['summary']['revenue']);
        self::assertSame('0.00', $data['summary']['debt']);
        self::assertSame('До 1 марта', $this->call('GET', '/financials?asOf=2026-01-31')['terms']['payment_terms']);
        self::assertSame('Исходный', $this->call('GET', '/financials?asOf=2026-02-01')['terms']['comment']);
        foreach (['2026-02-01' => 1, '2026-01-31' => 0] as $date => $total) {
            $this->client->request('GET', '/api/deals/financials?project='.$project->getId().'&asOf='.$date);
            self::assertResponseIsSuccessful();
            self::assertSame($total, json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['total']);
        }
    }

    public function testAgreementHistoryIsScopedAndRetriesBeforeCheckingVersion(): void
    {
        $this->open(9733);
        $history = new \App\Deals\Service\AmendmentHistory($this->em()->getConnection());
        $company = (string) $this->company->getId();
        $request = ['requestId' => Uuid::uuid7()->toString(), 'version' => 0, 'number' => 'ДС-01', 'signedAt' => '2026-03-01', 'reason' => 'Изменение сроков'];
        $before = ['terms' => null, 'gross' => '100.00'];
        $after = ['terms' => ['version' => 1, 'planned_date' => '2026-04-20'], 'gross' => '100.00'];
        self::assertFalse($history->isReplay($company, self::DEAL, $request, 0));
        $history->append($company, self::DEAL, (string) $this->owner->getId(), $request, $before, $after);
        self::assertTrue($history->isReplay($company, self::DEAL, array_reverse($request, true), 1));
        self::assertSame([], $history->forDeal(self::UNKNOWN, self::DEAL));
        self::assertSame([], $history->forDeal($company, self::UNKNOWN));
        $entries = $history->forDeal($company, self::DEAL);
        self::assertCount(1, $entries);
        self::assertEquals($before, $entries[0]['previous']);
        self::assertEquals($after, $entries[0]['current']);
        foreach ([['reason' => 'Подмена'], ['requestId' => Uuid::uuid7()->toString(), 'number' => 'ДС-02'], ['requestId' => Uuid::uuid7()->toString(), 'version' => 1, 'number' => 'ДС-03', 'signedAt' => '2026-02-28']] as $override) {
            try {
                $history->isReplay($company, self::DEAL, $override + $request, 1);
                self::fail('Ожидался конфликт повтора, версии или даты.');
            } catch (\App\Deals\Exception\InvalidDealState|\App\Deals\Exception\ValidationFailed $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }

        $file = dirname(__DIR__, 3).'/migrations/Version20261227070000.php';
        require_once $file;
        $class = 'DoctrineMigrations\\'.basename($file, '.php');
        self::assertTrue(is_subclass_of($class, \Doctrine\Migrations\AbstractMigration::class));
        $migration = new $class($this->em()->getConnection(), new \Psr\Log\NullLogger());
        $this->expectException(\Doctrine\Migrations\Exception\AbortMigration::class);
        $migration->down(new \Doctrine\DBAL\Schema\Schema());
    }

    private function open(int $index, ?string $ownerId = null): void
    {
        $this->client = static::createClient();
        $user = UserBuilder::aUser()->withIndex($index);
        $this->owner = (null === $ownerId ? $user : $user->withId($ownerId))->build();
        $this->company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($this->owner)->build();
        $this->deal = DealBuilder::aDeal()->withId(self::DEAL)->forCompany($this->company)->build();
        $this->chargeType = ChargeTypeBuilder::aChargeType()->withId(Uuid::uuid7()->toString())->forCompany($this->company)->build();
        foreach ([$this->owner, $this->company, $this->deal, $this->chargeType] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->client->loginUser($this->owner);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
    }
}
