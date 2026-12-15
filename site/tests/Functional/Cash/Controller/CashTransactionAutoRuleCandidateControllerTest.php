<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Application\AutoRule\RequestCashRulePhraseAction;
use App\Cash\Application\Service\AutoRule\CashRulePhraseResultConsumer;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Review\CashCategoryReviewItem;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Review\CashCategoryReviewItemKind;
use App\Cash\Enum\Review\CashCategorySource;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Infrastructure\Query\CashTransactionAutoRuleCandidateQuery;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\ServiceGateway\Application\DTO\AiCompanyBudget;
use App\ServiceGateway\Application\DTO\AiTaskResult;
use App\ServiceGateway\Enum\AiResultStatus;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

final class CashTransactionAutoRuleCandidateControllerTest extends WebTestCaseBase
{
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testCompoundCandidateMeasuresLaterOperations(bool $equivalentParent): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = $this->account($company, 1, 'Основной счёт');
        $party = CounterpartyBuilder::aCounterparty()->withIndex(1)->withCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->withName('Хостинг')->build();
        $other = CashflowCategoryBuilder::aCashflowCategory()->withIndex(2)->withCompany($company)->withName('Прочие услуги')->build();
        foreach ([$user, $company, $account, $party, $category, $other] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        for ($i = 0; $i < 30; ++$i) {
            if ($equivalentParent && 5 === $i) {
                continue;
            }
            $categoryForOperation = \in_array($i, [5, 29], true) ? $other : $category;
            $operation = $this->transactions($company, $account, [$categoryForOperation], 'bank', $today->modify('-'.($i < 6 ? 35 + $i : $i).' days'))[0];
            $operation->setCounterparty($party);
            $prefix = 29 === $i ? 'Платёж за услуги связи по договору и частично аванс за период июль август сентябрь ' : '';
            $operation->setDescription(5 === $i ? 'Услуги связи' : $prefix.'Аренда сервера '.(100000 + $i));
            $this->em()->persist($operation);
            $this->em()->persist($this->manualCategoryAudit($operation, $user, $today));
        }
        $this->em()->flush();

        $candidates = self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashRuleHistoryCandidates::class)
            ->report((string) $company->getId(), $today)->candidates;
        self::assertCount(1, $candidates);
        $candidate = $candidates[0];
        self::assertSame(5, $candidate->sampleCount);
        self::assertSame($equivalentParent ? null : 'аренда сервера', $candidate->conditions[0]['value'] ?? null);
        self::assertNotNull($candidate->evidence);
        self::assertSame(24, $candidate->evidence->matches);
        self::assertSame(1, $candidate->evidence->counterexamples);
        self::assertSame(95.8, $candidate->evidence->accuracy());
        self::assertSame('Прочие услуги', $candidate->evidence->mistakes[0]['category']);

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $path = '/cash-transaction-auto-rules/candidates';
        $page = $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#verified-candidates', '23 из 24 с целевой статьёй (95,8%)');
        self::assertSelectorTextContains('#verified-candidates', 'Прочие услуги');
        self::assertSelectorExists('#verified-candidates a[href$="/'.$candidate->evidence->mistakes[0]['id'].'"]');
        self::assertSelectorTextContains('body', 'Поиск фраз недоступен');
        $draft = $page->selectLink('Уточнить черновик')->link();
        $form = $page->filter('#verified-candidates')->selectButton('Отклонить')->form();
        $values = $form->getPhpValues();

        $client->click($draft);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name$="[mode]"] option[value="disabled"][selected]');
        if (!$equivalentParent) {
            self::assertSelectorExists('input[value="аренда сервера"]');
        }
        $client->request('POST', $path.'/dismiss', array_replace($values, ['_token' => 'invalid']));
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $path.'/dismiss', array_replace($values, ['key' => str_repeat('b', 64)]));
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', $path.'/dismiss', $values);
        self::assertResponseRedirects($path, 303);
        $client->request('POST', $path.'/dismiss', $values);
        self::assertResponseRedirects($path, 303);
        $client->followRedirect();
        self::assertSelectorNotExists('.verified-candidate');
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne(
            'SELECT count(*) FROM cash_rule_candidate_dismissal WHERE company_id = ? AND candidate_key = ?',
            [$company->getId(), $candidate->key()],
        ));
    }

    public function testMonthEndCandidateUsesItsOwnDisabledDraft(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = $this->account($company, 1, 'Основной счёт');
        $party = CounterpartyBuilder::aCounterparty()->withIndex(1)->withCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->build();
        foreach ([$user, $company, $account, $party, $category] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        foreach ([3, 3, 4, 4, 5] as $offset) {
            $date = $today->modify('first day of this month')->modify('-'.$offset.' months')->modify('last day of this month');
            $operation = $this->transactions($company, $account, [$category], 'bank', $date)[0];
            $operation->setCounterparty($party);
            $this->em()->persist($operation);
            $this->em()->persist($this->manualCategoryAudit($operation, $user, $today));
        }
        $this->em()->flush();
        $companyId = (string) $company->getId();
        $strict = self::getContainer()->get(CashTransactionAutoRuleCandidateQuery::class)->findForCompany($companyId, $today->modify('-180 days'), $today);
        $verified = self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashRuleHistoryCandidates::class)->report($companyId, $today)->candidates;
        $strictParty = array_find($strict, static fn ($item): bool => $item->value === $party->getId());
        self::assertNotNull($strictParty);
        self::assertCount(1, $verified);
        self::assertSame('Ежемесячные платежи контрагенту', $verified[0]->evidence?->reason);
        self::assertNotSame($strictParty->key(), $verified[0]->key());

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $companyId);
        $client->request('GET', '/cash-transaction-auto-rules/new?candidate='.$strictParty->key());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name$="[mode]"] option[value="automatic"][selected]');
        $client->request('GET', '/cash-transaction-auto-rules/new?candidate='.$verified[0]->key());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name$="[mode]"] option[value="disabled"][selected]');
    }

    /** @param list<string> $fields */
    #[\PHPUnit\Framework\Attributes\TestWith(['amount', ['CURRENCY', 'AMOUNT']])]
    #[\PHPUnit\Framework\Attributes\TestWith(['merchant', []])]
    #[\PHPUnit\Framework\Attributes\TestWith(['document', ['DOCUMENT_TYPE', 'DESCRIPTION']])]
    public function testHistoryFeaturesKeepTheirMatchingScope(string $signal, array $fields): void
    {
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = $this->account($company, 1, 'Основной счёт');
        $party = CounterpartyBuilder::aCounterparty()->withIndex(1)->withCompany($company)->build();
        $target = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->build();
        $other = CashflowCategoryBuilder::aCashflowCategory()->withIndex(2)->withCompany($company)->build();
        foreach ([$user, $company, $account, $party, $target, $other] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        for ($i = 0; $i < 9; ++$i) {
            $targetOperation = $i < 5 || 6 === $i;
            $operation = $this->transactions($company, $account, [$targetOperation ? $target : $other], 'bank', $today->modify('-'.($i < 6 ? 35 + $i : $i).' days'))[0];
            $operation->setDescription('Лицензии');
            if ('amount' === $signal) {
                $operation->setCounterparty($party)->setCurrency($targetOperation || 8 === $i ? 'RUB' : 'USD');
                $amount = 8 === $i ? '2000.00' : '1999.99';
                $operation->setAmount($amount);
                $operation->replaceSplits([new CashTransactionSplit($operation, $targetOperation ? $target : $other, $amount, CashTransactionSplitSource::MANUAL)]);
            } elseif ('merchant' === $signal) {
                $operation->setDirection(8 === $i ? \App\Cash\Enum\Transaction\CashDirection::INFLOW : \App\Cash\Enum\Transaction\CashDirection::OUTFLOW);
                $operation->setCardPayment(['merchant' => $targetOperation || 8 === $i ? 'HOSTKEY' : 'Другой', 'kind' => 8 === $i ? 'REFUND' : 'PURCHASE', 'mcc' => null, 'terminalId' => null]);
            } else {
                $operation->setDocType($targetOperation ? 'Платёжное поручение' : 'Списание');
                $operation->setDescription('Оплата лицензии');
            }
            $this->em()->persist($operation);
            $this->em()->persist($this->manualCategoryAudit($operation, $user, $today));
        }
        $this->em()->flush();
        $candidates = self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashRuleHistoryCandidates::class)->report((string) $company->getId(), $today)->candidates;
        self::assertCount(1, $candidates);
        $candidate = $candidates[0];
        self::assertSame($fields, array_map(static fn (array $condition): string => $condition['field']->value, $candidate->conditions));
        self::assertNotNull($candidate->evidence);
        self::assertSame(1, $candidate->evidence->matches);
        self::assertSame(0, $candidate->evidence->counterexamples);
    }

    public function testDismissalRevealsNextStrictCandidateAndItsDraft(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->build();
        foreach ([$user, $company, $category] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        for ($i = 1; $i <= CashTransactionAutoRuleCandidateQuery::MAX_CANDIDATES + 1; ++$i) {
            $account = $this->account($company, $i, 'Счёт '.$i);
            $this->em()->persist($account);
            foreach ($this->transactions($company, $account, array_fill(0, 5, $category), 'bank', $today) as $operation) {
                $this->em()->persist($operation);
                $this->em()->persist($this->manualCategoryAudit($operation, $user, $today));
            }
        }
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $page = $client->request('GET', '/cash-transaction-auto-rules/candidates');
        $selectors = '.auto-rule-candidates .auto-rule-candidate a[href*="candidate="]';
        $links = static fn ($page): array => $page->filter($selectors)->each(static fn ($link): string => $link->link()->getUri());
        $oldLinks = $links($page);
        self::assertCount(CashTransactionAutoRuleCandidateQuery::MAX_CANDIDATES, $oldLinks);
        $client->submit($page->filter('.auto-rule-candidates')->selectButton('Отклонить')->first()->form());
        self::assertResponseRedirects('/cash-transaction-auto-rules/candidates', 303);
        $page = $client->followRedirect();
        $newLinks = $links($page);
        self::assertCount(CashTransactionAutoRuleCandidateQuery::MAX_CANDIDATES, $newLinks);
        $revealed = array_values(array_diff($newLinks, $oldLinks));
        self::assertCount(1, $revealed);
        self::assertNotContains($oldLinks[0], $newLinks);
        $client->request('GET', $revealed[0]);
        self::assertResponseIsSuccessful();
    }

    public function testSystemArticleCountsAsCounterexampleToAnAssignableArticle(): void
    {
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = $this->account($company, 1, 'Основной');
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        $target = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->build();
        $technical = CashflowCategoryBuilder::aCashflowCategory()->withIndex(2)->withCompany($company)->build()
            ->markAsSystem(CashflowCategory::CODE_TECHNICAL_OUT);
        foreach ([$user, $company, $account, $party, $target, $technical] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        $training = $this->transactions($company, $account, array_fill(0, 5, $target), 'bank', $today->modify('-40 days'));
        $checking = $this->transactions($company, $account, [$technical], 'bank', $today);
        foreach ([...$training, ...$checking] as $operation) {
            $operation->setCounterparty($party)->setDescription('Аренда сервера');
            $this->em()->persist($operation);
            $this->em()->persist($this->manualCategoryAudit($operation, $user, $today));
        }
        $this->em()->flush();
        $companyId = (string) $company->getId();
        $strict = self::getContainer()->get(CashTransactionAutoRuleCandidateQuery::class)->findForCompany($companyId, $today->modify('-180 days'), $today);
        self::assertSame([], $strict);
        $verified = self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashRuleHistoryCandidates::class)->report($companyId, $today)->candidates;
        self::assertCount(1, $verified);
        self::assertSame(1, $verified[0]->evidence?->counterexamples);
    }

    public function testOpeningCandidateRequiresFinanceRead(): void
    {
        $client = static::createClient();
        $owner = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $member = UserBuilder::aUser()->withIndex(2)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($owner)->build();
        $role = new \App\Company\Entity\CompanyRole(Uuid::uuid7()->toString(), 'Без доступа к финансам', []);
        $membership = \App\Tests\Builders\Company\CompanyMemberBuilder::aMember()->withCompany($company)->withUser($member)->withAccessRole($role)->build();
        $account = $this->account($company, 1, 'Основной');
        $category = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->build();
        $transaction = $this->transactions($company, $account, [$category], 'bank', new \DateTimeImmutable('today'))[0];
        $transaction->setDescription('Платёж с ограниченным доступом');
        foreach ([$owner, $member, $company, $role, $membership, $account, $category, $transaction] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($member);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $client->request('GET', '/cash-transaction-auto-rules/new?candidate='.Uuid::uuid7()->toString());
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/cash-transaction-auto-rules/new?fromTransaction='.$transaction->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testReportIsAuthenticatedCompanyScopedAndReadOnly(): void
    {
        $client = static::createClient();

        $client->request('GET', '/cash-transaction-auto-rules/candidates');
        self::assertResponseRedirects();

        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()
            ->withIndex(1)
            ->withCompany($company)
            ->withName('Комиссия банку')
            ->build();
        $otherCategory = CashflowCategoryBuilder::aCashflowCategory()
            ->withIndex(2)
            ->withCompany($company)
            ->withName('Аренда')
            ->build();

        $eligibleAccount = $this->account($company, 1, 'Основной счёт');
        $conflictingAccount = $this->account($company, 2, 'Счёт с конфликтом');
        $autoChangedAccount = $this->account($company, 3, 'Счёт после автоправила');
        $sameDayAccount = $this->account($company, 4, 'Счёт одного дня');
        $nestedAuditAccount = $this->account($company, 6, 'Счёт вложенного аудита');

        $otherUser = UserBuilder::aUser()->withIndex(2)->asCompanyOwner()->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(2)->withOwner($otherUser)->build();
        $otherCompanyCategory = CashflowCategoryBuilder::aCashflowCategory()
            ->withIndex(3)
            ->withCompany($otherCompany)
            ->withName('Чужая статья')
            ->build();
        $otherCompanyAccount = $this->account($otherCompany, 5, 'Чужой счёт');

        foreach ([
            $user,
            $company,
            $category,
            $otherCategory,
            $eligibleAccount,
            $conflictingAccount,
            $autoChangedAccount,
            $sameDayAccount,
            $nestedAuditAccount,
            $otherUser,
            $otherCompany,
            $otherCompanyCategory,
            $otherCompanyAccount,
        ] as $entity) {
            $this->em()->persist($entity);
        }

        $today = new \DateTimeImmutable('today');
        $eligible = $this->transactions($company, $eligibleAccount, array_fill(0, 5, $category), 'eligible', $today);
        $blankSource = $this->transactions($company, $eligibleAccount, array_fill(0, 5, $category), '   ', $today);
        $conflicting = $this->transactions(
            $company,
            $conflictingAccount,
            [$category, $category, $category, $category, $otherCategory],
            'conflict',
            $today,
        );
        $autoChanged = $this->transactions($company, $autoChangedAccount, array_fill(0, 5, $category), 'auto', $today);
        $sameDay = $this->transactions(
            $company,
            $sameDayAccount,
            array_fill(0, 5, $category),
            'same-day',
            $today,
            sameDay: true,
        );
        $nestedAudit = $this->transactions(
            $company,
            $nestedAuditAccount,
            array_fill(0, 5, $category),
            'nested',
            $today,
        );
        $foreign = $this->transactions(
            $otherCompany,
            $otherCompanyAccount,
            array_fill(0, 5, $otherCompanyCategory),
            'foreign',
            $today,
        );

        foreach (array_merge($eligible, $blankSource, $conflicting, $autoChanged, $sameDay, $nestedAudit, $foreign) as $transaction) {
            $this->em()->persist($transaction);
        }
        $this->em()->flush();

        $manualAuditAt = new \DateTimeImmutable('-2 hours');
        foreach ([
            [$eligible, $user],
            [$blankSource, $user],
            [$conflicting, $user],
            [$autoChanged, $user],
            [$sameDay, $user],
            [$foreign, $otherUser],
        ] as [$transactions, $actor]) {
            foreach ($transactions as $transaction) {
                $this->em()->persist($this->manualCategoryAudit($transaction, $actor, $manualAuditAt));
            }
        }
        foreach ($nestedAudit as $transaction) {
            $this->em()->persist($this->manualCategoryAudit($transaction, $user, $manualAuditAt, nested: true));
        }
        $this->em()->flush();

        $this->em()->persist(new AuditLog(
            (string) $company->getId(),
            CashTransaction::class,
            (string) $autoChanged[0]->getId(),
            AuditLogAction::UPDATE,
            [
                'correlationId' => Uuid::uuid7()->toString(),
                'autoRules' => ['cashflowCategory' => ['id' => Uuid::uuid4()->toString(), 'revision' => 1]],
                'changes' => ['cashflowCategory' => ['before' => $category->getId(), 'after' => $category->getId()]],
            ],
            $user->getId(),
            new \DateTimeImmutable('-1 hour'),
        ));
        $this->em()->flush();

        $auditCountBefore = $this->em()->getRepository(AuditLog::class)->count([]);

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $crawler = $client->request('GET', '/cash-transaction-auto-rules/candidates');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.auto-rule-candidates[data-candidate-count="4"]');
        self::assertSelectorCount(4, '.auto-rule-candidate');
        self::assertSelectorTextContains('body', 'Основной счёт');
        self::assertSelectorTextContains('body', 'eligible');
        self::assertSelectorTextContains('body', 'Счёт вложенного аудита');
        self::assertSelectorTextContains('body', 'nested');
        self::assertSelectorTextContains('body', 'Комиссия банку');
        self::assertSelectorTextContains('body', '5 операций / 5 дат');
        self::assertSelectorTextContains('body', '10 операций / 5 дат');
        self::assertSelectorTextNotContains('body', 'Счёт с конфликтом');
        self::assertSelectorTextNotContains('body', 'Счёт после автоправила');
        self::assertSelectorTextNotContains('body', 'Счёт одного дня');
        self::assertSelectorTextNotContains('body', 'Чужой счёт');
        self::assertSelectorTextNotContains('body', 'Чужая статья');
        self::assertSame($auditCountBefore, $this->em()->getRepository(AuditLog::class)->count([]));
        $accountRow = $crawler->filter('.auto-rule-candidate')->reduce(static fn ($row) => str_contains($row->text(), 'Основной счёт'));
        self::assertCount(5, $accountRow->filter('a.operation-example'));
        $client->click($accountRow->selectLink('Подготовить правило')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name$="[field]"] option[value="MONEY_ACCOUNT"][selected]');
        self::assertSelectorExists('select[name$="[moneyAccount]"] option[value="'.$eligibleAccount->getId().'"][selected]');
    }

    public function testCurrentVerdictMakesAutomaticAssignmentEligibleForLearning(): void
    {
        static::createClient();
        $user = UserBuilder::aUser()->withIndex(177)->build();
        $company = CompanyBuilder::aCompany()->withIndex(177)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $account = $this->account($company, 177, 'Доказанные назначения');
        foreach ([$user, $company, $category, $account] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        $rule = Uuid::uuid7()->toString();
        $ops = $this->transactions($company, $account, array_fill(0, 8, $category), 'verified', $today);
        foreach ($ops as $index => $operation) {
            $operation->setDescription('Оплата HOSTKEY');
            $operation->replaceSplits([new CashTransactionSplit($operation, $category, $operation->getAmount(), 6 === $index ? CashTransactionSplitSource::MANUAL : CashTransactionSplitSource::AUTO)]);
            $this->em()->persist($operation);
            $companyId = (string) $company->getId();
            $id = (string) $operation->getId();
            $categoryId = (string) $category->getId();
            $actor = (string) $user->getId();
            $this->em()->persist(new AuditLog($companyId, CashTransaction::class, $id, AuditLogAction::UPDATE, [
                'changes' => ['cashflowCategory' => ['before' => null, 'after' => $categoryId]],
            ] + (6 === $index ? [] : ['autoRules' => ['cashflowCategory' => ['id' => $rule, 'revision' => 1]]]), createdAt: $today->modify('-2 hours')));
            if ($index < 5 || 7 === $index) {
                $this->em()->persist(new CashCategoryReviewItem(
                    $companyId, $id, CashCategoryReviewItemKind::SAMPLE, [], CashCategorySource::RULE,
                    $categoryId, $categoryId, false, $actor, $today->modify('-1 hour'),
                ));
            }
            if (7 === $index) {
                $this->em()->persist(new AuditLog($companyId, CashTransaction::class, $id, AuditLogAction::UPDATE, [
                    'autoRules' => ['cashflowCategory' => ['id' => $rule, 'revision' => 2]],
                    'changes' => ['cashflowCategory' => ['before' => null, 'after' => $categoryId]],
                ], createdAt: $today));
            }
        }
        $this->em()->flush();

        $history = static::getContainer()->get(CashTransactionAutoRuleCandidateQuery::class);
        $items = $history->findForCompany((string) $company->getId(), $today->modify('-180 days'), $today);
        $scoped = array_values(array_filter($items, static fn ($item): bool => $item->value === $account->getId()));
        self::assertCount(1, $scoped);
        self::assertSame(5, $scoped[0]->sampleCount);
        foreach (array_slice($ops, 5) as $op) {
            self::assertNotContains($op->getId(), array_column($scoped[0]->examples, 'id'));
        }
    }

    public function testAiProposalOpensPrefilledRuleForm(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->withName('Аренда офиса')->build();
        $account = $this->account($company, 1, 'Основной счёт');
        $landlord = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid4()->toString())->withCompany($company)->withName('ООО Арендодатель')->build();
        foreach ([$user, $company, $category, $account, $landlord] as $entity) {
            $this->em()->persist($entity);
        }
        $transactions = $this->transactions($company, $account, array_fill(0, 3, $category), 'bank', new \DateTimeImmutable('today'));
        foreach ($transactions as $transaction) {
            $transaction->setCounterparty($landlord);
            $this->em()->persist($transaction);
            $this->em()->persist($this->manualCategoryAudit($transaction, $user, new \DateTimeImmutable()));
        }
        $this->em()->flush();
        foreach ($transactions as $transaction) {
            $this->em()->getConnection()->insert('cash_category_suggestion', [
                'id' => Uuid::uuid7()->toString(),
                'company_id' => (string) $company->getId(),
                'transaction_id' => (string) $transaction->getId(),
                'task_id' => Uuid::uuid4()->toString(),
                'status' => 'accepted',
                'category_id' => (string) $category->getId(),
                'confidence' => '0.9500',
                'verdict' => 'accepted',
                'requested_at' => '2026-10-01 12:00:00',
            ]);
        }

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $crawler = $client->request('GET', '/cash-transaction-auto-rules/candidates');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.auto-rule-ai-proposals[data-proposal-count="1"]');
        self::assertSelectorTextContains('.auto-rule-ai-proposal', 'ООО Арендодатель');
        self::assertSelectorTextContains('.auto-rule-ai-proposal', 'Аренда офиса');
        self::assertSelectorTextContains('.auto-rule-ai-proposal', '3 операций');
        $link = $crawler->filter('.auto-rule-ai-proposal a')->link();
        // Образец — последняя по дате подтверждённая операция.
        self::assertStringContainsString('fromTransaction='.$transactions[0]->getId(), $link->getUri());

        $client->click($link);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[value="ООО Арендодатель → Аренда офиса"]');
        $page = $client->request('GET', '/cash-transaction-auto-rules/candidates');
        $client->submit($page->filter('.auto-rule-ai-proposal')->selectButton('Отклонить')->form());
        self::assertResponseRedirects('/cash-transaction-auto-rules/candidates', 303);
        $client->followRedirect();
        self::assertSelectorExists('.auto-rule-ai-proposals[data-proposal-count="0"]');
    }

    public function testPhraseSearchChecksCompanyBudgetAndValidatesOtherHumanCategoriesBeforePrefill(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $target = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->withName('Лицензия')->build();
        $other = CashflowCategoryBuilder::aCashflowCategory()->withIndex(2)->withCompany($company)->withName('Внедрение')->build();
        $historic = CashflowCategoryBuilder::aCashflowCategory()->withIndex(3)->withCompany($company)->withName('Архивная покупка')->build();
        $account = $this->account($company, 1, 'Основной');
        $party = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Тестовый поставщик')->build();
        foreach ([$user, $company, $target, $other, $historic, $account, $party] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        $ops = $this->transactions($company, $account, [$target, $target, $other, $other], 'bank', $today->modify('-2 days'));
        $ops[3]->setOccurredAt($today->modify('-7 days'));
        $descriptions = ['Лицензии по счёту №123 Фамилия', 'Лицензии по счёту №124', 'Лицензии и внедрение', 'Внедрение'];
        foreach ($ops as $i => $op) {
            $op->setCounterparty($party)->setDescription($descriptions[$i]);
            $this->em()->persist($op);
            $this->em()->persist($this->manualCategoryAudit($op, $user, $today));
        }
        $later = $this->transactions($company, $account, [$target, $target, $other, $other], 'bank', $today, sameDay: true);
        foreach (['Лицензии аренда', 'Оплата лицензии', 'Лицензии и внедрение', 'Услуги'] as $i => $description) {
            $later[$i]->setCounterparty($party)->setDescription($description);
            $this->em()->persist($later[$i]);
            $this->em()->persist($this->manualCategoryAudit($later[$i], $user, $today));
        }
        // Пять платежей за пределами окна выгрузки составляют обычный исторический кандидат.
        $old = $this->transactions($company, $account, array_fill(0, 5, $historic), 'historic-source', $today->modify('-40 days'));
        foreach ($old as $op) {
            $op->setCounterparty($party)->setDescription('Обслуживание по договору');
            $this->em()->persist($op);
            $this->em()->persist($this->manualCategoryAudit($op, $user, $today));
        }
        $olderConflict = $this->transactions($company, $account, [$other], 'bank', $today->modify('-50 days'))[0];
        $olderConflict->setCounterparty($party)->setDescription('Лицензии возврат старый');
        $this->em()->persist($olderConflict);
        $this->em()->persist($this->manualCategoryAudit($olderConflict, $user, $today));
        $this->em()->flush();

        $taskId = Uuid::uuid7()->toString();
        $requests = new class {
            public bool $exhausted = false;
            public ?string $overlapStatus = null;
            /** @var list<string> */
            public array $keys = [];

            public function sent(): int
            {
                return \count($this->keys);
            }
        };
        $gateway = $this->createMock(AiTaskFacadeInterface::class);
        $gateway->method('isEnabledForCompany')->willReturn(true);
        $gateway->method('budgetFor')->willReturnCallback(static function () use ($requests): AiCompanyBudget {
            return new AiCompanyBudget(100, $requests->exhausted ? 100 : 0, 1000, 10, 7);
        });
        $retryTask = Uuid::uuid7()->toString();
        $gateway->method('taskIdFor')->willReturnCallback(static fn ($companyId, $type, $key) => str_ends_with($key, ':2') ? $retryTask : $taskId);
        $gateway->expects(self::exactly(6))->method('requestTask')->willReturnCallback(static function ($companyId, $type, $payload, $key, $actor) use ($taskId, $retryTask, $company, $user, $requests, $party, $target, $ops): ?string {
            self::assertSame($company->getId(), $companyId);
            self::assertSame($user->getId(), $actor);
            self::assertSame('cash_rule_phrase', $type);
            self::assertCount(4, $payload['examples']);
            self::assertCount(2, array_filter(array_column($payload['examples'], 'target')));
            $text = json_encode($payload, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('№123', $text);
            self::assertStringNotContainsString('фамилия', $text);
            self::assertStringNotContainsString('поставщик', $text);
            self::assertStringContainsString('лицензии', $text);
            self::assertStringNotContainsString('обслуживание', $text);
            self::assertStringNotContainsString('аренда', $text);

            $requests->keys[] = $key;
            if (1 === $requests->sent()) {
                $action = self::getContainer()->get(RequestCashRulePhraseAction::class);
                $requests->overlapStatus = $action((string) $companyId, (string) $actor, $party->getId(), $ops[0]->getDirection()->value, (string) $target->getId());
            }

            return match (\count($requests->keys)) {
                1 => throw new \RuntimeException('synthetic transport failure'),
                2 => null,
                6 => $retryTask,
                default => $taskId,
            };
        });
        static::getContainer()->set(AiTaskFacadeInterface::class, $gateway);
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $path = '/cash-transaction-auto-rules/candidates';
        $page = $client->request('GET', $path);
        self::assertSelectorTextContains('.auto-rule-candidates', 'historic-source');
        self::assertSelectorTextNotContains('#phrase-target', 'Архивная покупка');
        $option = $party->getId().'/'.$ops[0]->getDirection()->value.'/'.$target->getId();
        $form = $page->selectButton('Найти повторяющуюся фразу с ИИ')->form(['target' => $option]);
        $values = $form->getPhpValues();
        $client->request('POST', $path.'/phrases', ['target' => $option, '_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $requests->exhausted = true;
        $client->request('POST', $path.'/phrases', $values);
        self::assertResponseRedirects();
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM cash_rule_phrase_search WHERE company_id = ?', [$company->getId()]));
        $requests->exhausted = false;
        $client->request('POST', $path.'/phrases', $values);
        self::assertResponseRedirects();

        $db = $this->em()->getConnection();
        $status = static fn () => $db->fetchOne('SELECT status FROM cash_rule_phrase_search WHERE company_id = ?', [$company->getId()]);
        self::assertSame('sending', $requests->overlapStatus);
        self::assertSame(1, $requests->sent());
        self::assertSame('retryable', $status());
        $client->request('POST', $path.'/phrases', $values);
        self::assertSame('retryable', $status());
        $client->request('POST', $path.'/phrases', $values);
        self::assertSame('pending', $status());
        $client->request('POST', $path.'/phrases', $values);
        self::assertSame(3, $requests->sent());
        $db->executeStatement("UPDATE cash_rule_phrase_search SET requested_at = CURRENT_TIMESTAMP - INTERVAL '2 hours' WHERE company_id = ?", [$company->getId()]);
        $client->request('GET', $path);
        self::assertSelectorTextContains('body', 'Ответ задерживается');
        $client->request('POST', $path.'/phrases', $values);
        self::assertSame(4, $requests->sent());
        $db->executeStatement("UPDATE cash_rule_phrase_search SET status = 'sending', requested_at = CURRENT_TIMESTAMP - INTERVAL '2 hours' WHERE company_id = ?", [$company->getId()]);
        $client->request('POST', $path.'/phrases', $values);
        self::assertSame('pending', $status());
        self::assertSame(5, $requests->sent());
        self::assertCount(1, array_unique($requests->keys));

        $consumer = static::getContainer()->get(CashRulePhraseResultConsumer::class);
        $failure = new AiTaskResult($taskId, 'cash_rule_phrase', (string) $company->getId(), AiResultStatus::FAILED,
            null, [], null, $taskId, [], null, 0, 0, 'llm_unavailable', $today);
        $consumer->consume($failure);
        self::assertSame('failed', $status());
        $client->request('POST', $path.'/phrases', $values);
        self::assertSame('pending', $status());
        self::assertNotSame($requests->keys[0], $requests->keys[5]);
        $consumer->consume($failure);
        self::assertSame('pending', $status());
        $result = new AiTaskResult($retryTask, 'cash_rule_phrase', (string) $company->getId(), AiResultStatus::NEEDS_REVIEW,
            ['phrase' => 'лицензии'], [], null, $taskId, [], 'cash_rule_phrase/v1', 0, 0, null, $today);
        $consumer->consume($result);
        $consumer->consume($result);
        $yesterday = $today->modify('-1 day')->format('Y-m-d');
        $db->executeStatement('UPDATE cash_rule_phrase_search SET checking_from = ?, checking_to = ? WHERE company_id = ?', [$yesterday, $yesterday, $company->getId()]);
        $client->request('POST', $path.'/phrases', $values);
        self::assertResponseRedirects();
        self::assertSame(6, $requests->sent());
        self::assertSame($today->format('Y-m-d'), $db->fetchOne('SELECT checking_to FROM cash_rule_phrase_search WHERE company_id = ?', [$company->getId()]));
        self::assertSame($yesterday, $db->fetchOne('SELECT checking_from FROM cash_rule_phrase_search WHERE company_id = ?', [$company->getId()]));
        $client->request('GET', $path.'?search='.Uuid::uuid7()->toString());
        self::assertResponseStatusCodeSame(404);
        $page = $client->request('GET', $path.'?search='.$retryTask);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#phrase-review', 'Выбрана предлагаемая статья — 2');
        self::assertSelectorTextContains('#phrase-review', 'Человек выбрал другую статью — 1');
        self::assertSelectorTextContains('#phrase-review', 'Лицензии и внедрение');
        self::assertSelectorTextContains('#phrase-history', 'Человек выбрал другую статью — 2');
        self::assertSelectorTextContains('#phrase-history', 'Лицензии возврат старый');
        $client->click($page->selectLink('Подготовить правило по фразе')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[value="лицензии"]');
        self::assertSelectorExists('select[name$="[field]"] option[value="COUNTERPARTY"][selected]');
        $page = $client->request('GET', $path.'?search='.$retryTask);
        $client->submit($page->filter('#phrase-review')->selectButton('Отклонить')->form());
        self::assertResponseRedirects($path, 303);
        $page = $client->followRedirect();
        self::assertSelectorTextContains('.list-group', 'Отклонено');
        self::assertCount(0, $page->selectLink('Проверить «лицензии»'));
        $client->request('GET', $path.'?search='.$retryTask);
        self::assertSelectorTextContains('#phrase-review', 'Это предложение отклонено.');
        $client->request('GET', '/cash-transaction-auto-rules/new?candidate='.$retryTask);
        self::assertResponseStatusCodeSame(404);
    }

    public function testPhraseExclusionUsesRuleCorrectionsAndOpensItsRevision(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $target = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->build();
        $other = CashflowCategoryBuilder::aCashflowCategory()->withIndex(2)->withCompany($company)->build();
        $account = $this->account($company, 1, 'Основной');
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        foreach ([$user, $company, $target, $other, $account, $party] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        $categories = [$target, $target, $other, $other];
        $training = $this->transactions($company, $account, $categories, 'bank', $today->modify('-12 days'));
        $checking = $this->transactions($company, $account, $categories, 'bank', $today, sameDay: true);
        $rule = new \App\Cash\Entity\Transaction\CashTransactionAutoRule(
            Uuid::uuid7()->toString(), $company, 'Правило аренды',
            \App\Cash\Enum\Transaction\CashTransactionAutoRuleAction::FILL,
            \App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType::from($training[0]->getDirection()->value), $target,
        );
        $rule->setComparisonVersion(\App\Cash\Enum\Transaction\CashTransactionAutoRuleComparisonVersion::NORMALIZED);
        $rule->addCondition(new \App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition(
            field: \App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField::COUNTERPARTY,
            operator: \App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator::EQUAL, counterparty: $party,
        ));
        $this->em()->persist($rule);
        foreach (['Аренда сервера', 'Оплата аренды', 'Доставка товара', 'Доставка по договору', 'Аренда', 'Аренда и доставка', '', 'Доставка'] as $i => $description) {
            $operation = [...$training, ...$checking][$i];
            $operation->setCounterparty($party)->setDescription($description);
            $this->em()->persist($operation);
            $this->em()->persist($this->manualCategoryAudit($operation, $user, $today));
            if (\in_array($i, [2, 3], true)) {
                $this->em()->persist(new AuditLog(
                    (string) $company->getId(), CashTransaction::class, (string) $operation->getId(), AuditLogAction::UPDATE,
                    [
                        'autoRules' => ['cashflowCategory' => ['id' => $rule->getId(), 'revision' => $rule->getRevision()]],
                        'changes' => ['cashflowCategory' => ['before' => null, 'after' => $target->getId()]],
                    ], createdAt: $today->modify('-1 hour'),
                ));
            }
        }
        $unrelated = $this->transactions($company, $account, [$other], 'bank', $today->modify('-11 days'))[0];
        $unrelated->setCounterparty($party)->setDescription('Доставка по другому договору');
        $this->em()->persist($unrelated);
        $this->em()->persist($this->manualCategoryAudit($unrelated, $user, $today));
        $this->em()->flush();

        $companyId = (string) $company->getId();
        $tasks = [Uuid::uuid7()->toString(), Uuid::uuid7()->toString()];
        $gateway = $this->createMock(AiTaskFacadeInterface::class);
        $gateway->method('isEnabledForCompany')->willReturn(true);
        $gateway->method('budgetFor')->willReturn(new AiCompanyBudget(100, 0, 1000, 10, 30));
        $gateway->method('taskIdFor')->willReturnCallback(static fn ($companyId, $type, $key) => $tasks[str_ends_with($key, ':2') ? 1 : 0]);
        $gateway->expects(self::exactly(2))->method('requestTask')->willReturnCallback(static function ($companyId, $type, $payload, $key) use ($tasks): string {
            self::assertCount(4, $payload['examples']);
            foreach ($payload['examples'] as $example) {
                self::assertSame(str_contains($example['text'], 'доставка'), $example['target']);
            }

            return $tasks[str_ends_with($key, ':2') ? 1 : 0];
        });
        static::getContainer()->set(AiTaskFacadeInterface::class, $gateway);
        $search = static::getContainer()->get(RequestCashRulePhraseAction::class);
        $params = [$companyId, (string) $user->getId(), (string) $party->getId(), $training[0]->getDirection()->value, (string) $target->getId(), true, (string) $rule->getId(), $rule->getRevision()];
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $companyId);
        $page = $client->request('GET', '/cash-transaction-auto-rules/'.$rule->getId().'/quality/'.$rule->getRevision().'/corrected');
        $page = $client->click($page->selectLink('Найти исключение для правила')->link());
        $client->submit($page->selectButton('Найти фразу для исключения')->form());
        self::assertResponseRedirects('/cash-transaction-auto-rules/candidates');
        $consumer = static::getContainer()->get(CashRulePhraseResultConsumer::class);
        $result = static fn (string $task, string $company, string $phrase): AiTaskResult => new AiTaskResult(
            $task, 'cash_rule_phrase', $company, AiResultStatus::NEEDS_REVIEW, ['phrase' => $phrase], [], null, $task, [], 'cash_rule_phrase/v1', 0, 0, null, $today,
        );
        $db = $this->em()->getConnection();
        $consumer->consume($result($tasks[0], Uuid::uuid7()->toString(), 'доставка'));
        self::assertSame('pending', $db->fetchOne('SELECT status FROM cash_rule_phrase_search WHERE company_id = ?', [$companyId]));
        $consumer->consume($result($tasks[0], $companyId, 'аренда'));
        self::assertSame('failed', $db->fetchOne('SELECT status FROM cash_rule_phrase_search WHERE company_id = ?', [$companyId]));
        self::assertSame('pending', $search(...$params));
        $consumer->consume($result($tasks[1], $companyId, 'доставка'));

        $review = static::getContainer()->get(\App\Cash\Infrastructure\Query\CashRulePhraseQuery::class)->review($companyId, $tasks[1]);
        self::assertNotNull($review);
        self::assertTrue($review->exclusion);
        self::assertSame(1, $review->checking['excludedTarget']);
        self::assertSame(1, $review->checking['excludedOther']);
        self::assertSame(1, $review->checking['target']);
        self::assertSame(1, $review->checking['other']);
        self::assertSame($checking[2]->getId(), $review->checking['examples']['other'][0]->id);
        self::assertNotNull($review->candidate);
        self::assertSame(\App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup::EXCLUSION, $review->candidate->conditions[0]['group'] ?? null);

        $page = $client->request('GET', '/cash-transaction-auto-rules/candidates?search='.$tasks[1]);
        $edit = $page->selectLink('Уточнить правило с исключением')->link();
        self::assertStringContainsString('/'.$rule->getId().'/edit?exclusion=', $edit->getUri());
        $page = $client->click($edit);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name$="[group]"] option[value="EXCLUSION"][selected]');
        self::assertSelectorExists('input[value="доставка"]');
        $staleForm = $page->selectButton('Проверить')->form();
        self::assertStringContainsString('?exclusion=', $staleForm->getUri());
        $page = $client->submit($staleForm);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('button[name="intent"][value="confirm"]');
        self::assertCount(1, $rule->getConditions());

        $confirmation = $page->selectButton('Подтвердить и включить')->form();
        $revision = $rule->getRevision();
        $client->submit($confirmation);
        self::assertResponseRedirects('/cash-transaction-auto-rules/');
        $client->submit($confirmation);
        self::assertResponseRedirects('/cash-transaction-auto-rules/');
        self::assertSame($revision + 1, (int) $db->fetchOne(
            'SELECT revision FROM cash_transaction_auto_rule WHERE company_id = ? AND id = ?', [$companyId, $rule->getId()],
        ));
        $client->submit($staleForm);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', $edit->getUri());
        self::assertResponseStatusCodeSame(404);
    }

    public function testPreviouslyStoredPhraseUsesSameComparisonAsTheDraft(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->build();
        $account = $this->account($company, 1, 'Основной');
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        foreach ([$user, $company, $category, $account, $party] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        $operations = $this->transactions($company, $account, array_fill(0, 4, $category), 'bank', $today);
        foreach (['Оплата  услуг', 'Оплата услуг', 'Доставка-123', 'Доставка-456'] as $i => $description) {
            $operations[$i]->setCounterparty($party)->setDescription($description);
            $this->em()->persist($operations[$i]);
            $this->em()->persist($this->manualCategoryAudit($operations[$i], $user, $today));
        }
        $this->em()->flush();
        $task = Uuid::uuid7()->toString();
        $this->em()->getConnection()->insert('cash_rule_phrase_search', [
            'task_id' => $task, 'company_id' => $company->getId(), 'counterparty_id' => $party->getId(),
            'direction' => $operations[0]->getDirection()->value, 'category_id' => $category->getId(),
            'status' => 'ready', 'phrase' => 'оплата услуг', 'attempt' => 1,
            'request_key' => hash('sha256', $task), 'requested_at' => $today->format('Y-m-d H:i:s'),
        ]);
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $page = $client->request('GET', '/cash-transaction-auto-rules/candidates?search='.$task);
        self::assertSelectorTextContains('#phrase-review', 'Выбрана предлагаемая статья — 2');
        $client->click($page->selectLink('Подготовить правило по фразе')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name$="[operator]"] option[value="CONTAINS"][selected]');

        $pending = Uuid::uuid7()->toString();
        $db = $this->em()->getConnection();
        $db->insert('cash_rule_phrase_search', [
            'task_id' => $pending, 'company_id' => $company->getId(), 'counterparty_id' => $party->getId(),
            'direction' => $operations[0]->getDirection()->value, 'category_id' => $category->getId(),
            'status' => 'pending', 'attempt' => 1,
            'request_key' => hash('sha256', $pending), 'requested_at' => $today->format('Y-m-d H:i:s'),
        ]);
        static::getContainer()->get(CashRulePhraseResultConsumer::class)->consume(new AiTaskResult(
            $pending, 'cash_rule_phrase', (string) $company->getId(), AiResultStatus::NEEDS_REVIEW,
            ['phrase' => 'доставка'], [], null, $pending, [], 'cash_rule_phrase/v1', 0, 0, null, $today,
        ));
        self::assertSame('ready', $db->fetchOne('SELECT status FROM cash_rule_phrase_search WHERE task_id = ?', [$pending]));
    }

    public function testExportHistoryLimitsBothGroupsAndKeepsFullLocalHistory(): void
    {
        static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $target = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->build();
        $other = CashflowCategoryBuilder::aCashflowCategory()->withIndex(2)->withCompany($company)->build();
        $account = $this->account($company, 1, 'Основной');
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        foreach ([$user, $company, $target, $other, $account, $party] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        $rows = $this->transactions($company, $account, [...array_fill(0, 32, $target), ...array_fill(0, 31, $other)], 'bank', $today);
        foreach ($rows as $op) {
            $op->setDescription('Оплата по договору')->setCounterparty($party);
            $this->em()->persist($op);
            $this->em()->persist($this->manualCategoryAudit($op, $user, $today));
        }
        $this->em()->flush();
        $history = static::getContainer()->get(CashTransactionAutoRuleCandidateQuery::class);
        $args = [(string) $company->getId(), (string) $party->getId(), $rows[0]->getDirection()->value];
        self::assertCount(63, iterator_to_array($history->phraseHistory(...$args)));
        $sample = iterator_to_array($history->phraseHistory(...$args, sampleForCategory: $target->getId()));
        self::assertCount(60, $sample);
        self::assertSame([$target->getId() => 30, $other->getId() => 30], array_count_values(array_column($sample, 'categoryId')));
        self::assertNotContains($rows[31]->getId(), array_column($sample, 'id'));
        self::assertNotContains($rows[62]->getId(), array_column($sample, 'id'));
    }

    private function account(Company $company, int $index, string $name): MoneyAccount
    {
        return MoneyAccountBuilder::aMoneyAccount()
            ->withId(sprintf('33333333-3333-3333-3333-%012d', $index))
            ->withName($name)
            ->forCompany($company)
            ->build();
    }

    /**
     * @param list<CashflowCategory> $categories
     *
     * @return list<CashTransaction>
     */
    private function transactions(
        Company $company,
        MoneyAccount $account,
        array $categories,
        string $source,
        \DateTimeImmutable $today,
        bool $sameDay = false,
    ): array {
        $transactions = [];
        foreach ($categories as $index => $category) {
            $transaction = CashTransactionBuilder::aCashTransaction()
                ->forCompany($company)
                ->withMoneyAccount($account)
                ->withCashflowCategory($category)
                ->build();
            $transaction
                ->setOccurredAt($sameDay ? $today : $today->modify(sprintf('-%d days', $index)))
                ->setImportSource($source);
            $transactions[] = $transaction;
        }

        return $transactions;
    }

    private function manualCategoryAudit(
        CashTransaction $transaction,
        User $actor,
        \DateTimeImmutable $createdAt,
        bool $nested = false,
    ): AuditLog {
        $change = [null, $transaction->getCashflowCategory()?->getId()];

        return new AuditLog(
            (string) $transaction->getCompany()->getId(),
            CashTransaction::class,
            (string) $transaction->getId(),
            AuditLogAction::UPDATE,
            $nested ? ['changes' => ['cashflowCategory' => $change]] : ['cashflowCategory' => $change],
            $actor->getId(),
            $createdAt,
        );
    }
}
