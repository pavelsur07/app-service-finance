<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashCategorySuggestion;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashCategorySuggestionStatus;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLFlow;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Routing\RouterInterface;

/**
 * JSON-действия со строками операций ДДС для React-острова.
 */
final class CashTransactionActionsApiTest extends WebTestCaseBase
{
    public function testEveryMutatingCashApiRouteRequiresTheToken(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9201);
        $tx = $this->tx($company, $account, 1);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        /** @var RouterInterface $router */
        $router = static::getContainer()->get('router');
        $checked = 0;
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $unsafe = array_intersect($route->getMethods(), ['POST', 'PUT', 'PATCH', 'DELETE']);
            if (!str_starts_with($route->getPath(), '/api/cash/') || [] === $unsafe) {
                continue;
            }
            // Слушатель узнаёт маршрут по имени: маршрут /api/cash/* с другим именем ушёл бы без проверки.
            self::assertStringStartsWith('api_cash_', $name);
            $path = (string) preg_replace('/\{[^}]+\}/', (string) $tx->getId(), $route->getPath());
            // Роутер сопоставляет декодированный путь: `%63` = `c` ведёт в тот же контроллер.
            foreach ([$path, str_replace('/api/cash/', '/api/%63ash/', $path)] as $url) {
                foreach ([null, 'чужой-токен'] as $token) {
                    $client->request(reset($unsafe), $url, server: null === $token ? [] : ['HTTP_X_CSRF_TOKEN' => $token]);
                    self::assertResponseStatusCodeSame(403, $url);
                    self::assertSame('cash_invalid_csrf', $this->decode($client)['error']['code'], $url);
                }
            }
            ++$checked;
        }

        self::assertGreaterThanOrEqual(6, $checked, 'Изменяющих маршрутов /api/cash/* меньше ожидаемого — тест ничего не проверил.');
        $this->em()->clear();
        self::assertFalse($this->reload($tx)->isDeleted());
    }

    public function testDeleteIsSoftRecordsActorAndRepeats(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9202);
        $tx = $this->tx($company, $account, 1);
        [, $foreignCompany, $foreignAccount] = $this->seedCompany(9203);
        $foreign = $this->tx($foreignCompany, $foreignAccount, 1);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $this->call($client, 'DELETE', '/api/cash/transactions/'.$tx->getId());
        self::assertResponseStatusCodeSame(204);
        $this->em()->clear();
        $deleted = $this->reload($tx);
        self::assertTrue($deleted->isDeleted());
        self::assertSame($owner->getId(), $this->deletedBy($deleted));

        $this->call($client, 'DELETE', '/api/cash/transactions/'.$tx->getId());
        self::assertResponseStatusCodeSame(204, 'Повтор удаления — тот же результат, не ошибка.');

        $this->call($client, 'DELETE', '/api/cash/transactions/'.$foreign->getId());
        self::assertResponseStatusCodeSame(404);
        self::assertSame('cash_transaction_not_found', $this->decode($client)['error']['code']);
        $this->em()->clear();
        self::assertFalse($this->reload($foreign)->isDeleted());
    }

    public function testDeleteOfTransferLegIsRefusedWithMessage(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9204);
        $leg = $this->tx($company, $account, 1, transfer: true);
        $cash = MoneyAccountBuilder::aMoneyAccount()->withId('39204000-0000-4000-8000-000000000002')->forCompany($company)->withName('Касса')->build();
        $this->em()->persist($cash);
        $target = $this->tx($company, $cash, 2, transfer: true, direction: CashDirection::INFLOW);
        $this->em()->persist(new CashTransfer('69204000-0000-4000-8000-0000000000cc', $company, $leg, $target, 'transfer-9204'));
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $this->call($client, 'GET', '/api/cash/transactions/ids');
        self::assertSame(0, $this->decode($client)['total']);
        $this->call($client, 'POST', '/api/cash/transactions/assign', ['field' => 'category', 'items' => [['id' => $leg->getId(), 'value' => null, 'expected' => null]]]);
        self::assertResponseStatusCodeSame(422);

        $this->call($client, 'DELETE', '/api/cash/transactions/'.$leg->getId());

        self::assertResponseStatusCodeSame(422);
        $error = $this->decode($client)['error'];
        self::assertSame('domain_rule_violated', $error['code']);
        self::assertNotSame('', $error['message']);
        $this->em()->clear();
        self::assertFalse($this->reload($leg)->isDeleted());
    }

    public function testAssignSelectionAuditUndoAndRestore(): void
    {
        $client = static::createClient();
        [$owner,$company,$account] = $this->seedCompany(9270);
        $category = $this->category($company, 9270);
        $tx = $this->tx($company, $account, 1);
        $id = $tx->getId();
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $this->call($client, 'GET', '/api/cash/transactions/ids?onlyUnallocated=1');
        self::assertResponseIsSuccessful();
        self::assertSame([$id], array_column($this->decode($client)['items'], 'id'));
        $item = ['id' => $id, 'value' => $category->getId(), 'expected' => null];
        $this->call($client, 'POST', '/api/cash/transactions/assign', ['field' => 'category', 'items' => [$item]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['changed' => 1, 'previous' => [['id' => $id, 'value' => null]]], $this->decode($client));
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE entity_id=? AND action='UPDATE'", [$id]));
        $this->call($client, 'POST', '/api/cash/transactions/assign', ['field' => 'category', 'items' => [['id' => $id, 'expected' => $category->getId(), 'value' => null]]]);
        self::assertResponseIsSuccessful();
        self::assertNull($this->reload($tx)->getCashflowCategory());
        $this->call($client, 'POST', '/api/cash/transactions/bulk-delete', ['ids' => [$id]]);
        self::assertResponseIsSuccessful();
        $this->call($client, 'POST', '/api/cash/transactions/restore', ['ids' => [$id]]);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->reload($tx)->isDeleted());
    }

    public function testAssignRejectsConflictsAndRollsBackWholeBatch(): void
    {
        $client = static::createClient();
        [$owner,$company,$account] = $this->seedCompany(9271);
        [, $foreign,$other] = $this->seedCompany(9272);
        $category = $this->category($company, 9271);
        $group = $this->category($company, 9272)->setName('Группа');
        $category->setParent($group);
        $bad = $this->category($foreign, 9273);
        $tx = $this->tx($company, $account, 1);
        $second = $this->tx($company, $account, 2);
        $otherTx = $this->tx($foreign, $other, 3);
        $locked = $this->tx($company, $account, 4)->setOccurredAt(new \DateTimeImmutable('today -10 days'));
        $deleted = $this->tx($company, $account, 5)->setOccurredAt(new \DateTimeImmutable('today -10 days'));
        $deleted->markDeleted(null);
        $openDeleted = $this->tx($company, $account, 7);
        $openDeleted->markDeleted(null);
        $otherTx->markDeleted(null);
        $company->setFinanceLockBefore(new \DateTimeImmutable('today -5 days'));
        $split = $this->tx($company, $account, 6);
        $split->replaceSplits(array_map(static fn ($cat) => new CashTransactionSplit($split, $cat, '500.00', CashTransactionSplitSource::MANUAL), [$category, $group]));
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $item = ['id' => $tx->getId(), 'value' => $category->getId(), 'expected' => null];
        foreach ([
            [$item, ['id' => $second->getId(), 'expected' => $category->getId()] + $item],
            [['id' => $otherTx->getId()] + $item],
            [['value' => $bad->getId()] + $item],
            [['value' => $group->getId()] + $item],
            [['id' => $split->getId()] + $item],
            [['id' => $locked->getId()] + $item],
            array_fill(0, 101, $item),
        ] as $items) {
            $this->call($client, 'POST', '/api/cash/transactions/assign', ['field' => 'category', 'items' => $items]);
            self::assertResponseStatusCodeSame(422);
            self::assertNull($this->reload($tx)->getCashflowCategory());
        }
        foreach ([$deleted, $otherTx] as $invalid) {
            $this->call($client, 'POST', '/api/cash/transactions/restore', ['ids' => [$openDeleted->getId(), $invalid->getId()]]);
            self::assertTrue($this->reload($openDeleted)->isDeleted());
            self::assertResponseStatusCodeSame(422);
        }
    }

    public function testSelectionBeyondLimitReturnsOnlyCount(): void
    {
        $client = static::createClient();
        [$owner,$company,$account] = $this->seedCompany(9276);
        for ($i = 1; $i <= 501; ++$i) {
            $this->tx($company, $account, $i);
        }
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $this->call($client, 'GET', '/api/cash/transactions/ids');
        self::assertResponseIsSuccessful();
        self::assertSame(['total' => 501], $this->decode($client));
    }

    public function testAssignHundred(): void
    {
        $client = static::createClient();
        [$owner,$company,$account] = $this->seedCompany(9274);
        $category = $this->category($company, 9274);
        $items = [];
        for ($i = 1; $i <= 100; ++$i) {
            $items[] = ['id' => $this->tx($company, $account, $i)->getId(), 'expected' => null, 'value' => $category->getId()];
        }
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $this->call($client, 'POST', '/api/cash/transactions/assign', ['field' => 'category', 'items' => $items]);
        self::assertResponseIsSuccessful();
        self::assertSame(100, $this->decode($client)['changed']);
        $this->call($client, 'POST', '/api/cash/transactions/bulk-delete', ['ids' => array_column($items, 'id')]);
        self::assertResponseIsSuccessful();
        self::assertSame(100, $this->decode($client)['deleted']);
        $this->call($client, 'POST', '/api/cash/transactions/restore', ['ids' => array_column($items, 'id')]);
        self::assertResponseIsSuccessful();
        self::assertSame(100, $this->decode($client)['restored']);
        self::assertSame(100, (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE company_id=? AND action='RESTORE'", [$company->getId()]));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testAllocationGroupBulkAssignment(bool $system): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9275);
        $project = new \App\Company\Entity\ProjectDirection('19275000-0000-4000-8000-000000000001', $company, 'Общий', $system ? \App\Company\Entity\ProjectDirection::CODE_GENERAL : null);
        $child = (new \App\Company\Entity\ProjectDirection('19275000-0000-4000-8000-000000000002', $company, 'Дочерний'))->setParent($project);
        $center = new \App\Company\Entity\FinancialResponsibilityCenter((string) $company->getId(), 'CENTER', 'Склад');
        foreach ([$project, $center, $child, new \App\Company\Entity\FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center)] as $entity) {
            $this->em()->persist($entity);
        }
        $tx = $this->tx($company, $account, 1);
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $pair = ['project_id' => $project->getId(), 'center_id' => $center->getId()];
        $this->call($client, 'POST', '/api/cash/transactions/assign', ['field' => 'project', 'items' => [['id' => $tx->getId(), 'expected' => null, 'value' => $pair]]]);
        self::assertResponseStatusCodeSame($system ? 200 : 422);
        self::assertSame($system ? $project->getId() : null, $this->reload($tx)->getProjectDirection()?->getId());
    }

    public function testAssignPairAndCounterpartyAreReversible(): void
    {
        $client = static::createClient();
        [$owner,$company,$account] = $this->seedCompany(9275);
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        $project = new \App\Company\Entity\ProjectDirection('19275000-0000-4000-8000-000000000001', $company, 'Проект');
        $center = new \App\Company\Entity\FinancialResponsibilityCenter((string) $company->getId(), 'CENTER', 'Склад');
        foreach ([$project, $center, $party, new \App\Company\Entity\FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center)] as $entity) {
            $this->em()->persist($entity);
        }
        $parent = new \App\Company\Entity\ProjectDirection('19275000-0000-4000-8000-000000000002', $company, 'Группа');
        $project->setParent($parent);
        $this->em()->persist($parent);
        $this->em()->persist(new \App\Company\Entity\FinancialResponsibilityCenterProject((string) $company->getId(), $parent, $center));
        $tx = $this->tx($company, $account, 1);
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $page = $client->request('GET', '/finance/cash-transactions/');
        $props = json_decode((string) $page->filter('[data-island="cash-transactions"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([['project_id' => $project->getId(), 'center_id' => $center->getId(), 'label' => 'Проект · Склад']], $props['projectPairs']);
        $auditCount = 0;
        foreach (['counterparty' => $party->getId(), 'project' => ['project_id' => $project->getId(), 'center_id' => $center->getId()]] as $field => $value) {
            foreach ([[null, $value], [$value, null]] as [$expected,$next]) {
                $this->call($client, 'POST', '/api/cash/transactions/assign', ['field' => $field, 'items' => [['id' => $tx->getId(), 'expected' => $expected, 'value' => $next]]]);
                self::assertResponseIsSuccessful();
                self::assertSame($expected, $this->decode($client)['previous'][0]['value']);
                self::assertSame(++$auditCount, (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE entity_id=? AND action='UPDATE'", [$tx->getId()]));
                $fresh = $this->reload($tx);
                if ('project' === $field) {
                    $diff = json_decode((string) $this->em()->getConnection()->fetchOne("SELECT diff FROM audit_log WHERE entity_id=? AND action='UPDATE' ORDER BY created_at DESC, id DESC LIMIT 1", [$tx->getId()]), true, 512, \JSON_THROW_ON_ERROR);
                    self::assertSame([$expected['project_id'] ?? null, $next['project_id'] ?? null], $diff['projectDirection'] ?? null);
                    self::assertSame([$expected['center_id'] ?? null, $next['center_id'] ?? null], $diff['responsibilityCenterId'] ?? null);
                    self::assertSame($next['project_id'] ?? null, $fresh->getProjectDirection()?->getId());
                    self::assertSame($next['center_id'] ?? null, $fresh->getResponsibilityCenterId());
                } else {
                    self::assertSame($next, $fresh->getCounterparty()?->getId());
                }
            }
        }
    }

    public function testBulkDeleteIsAllOrNothing(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9205);
        $a = $this->tx($company, $account, 1);
        $b = $this->tx($company, $account, 2);
        $c = $this->tx($company, $account, 3);
        [, $foreignCompany, $foreignAccount] = $this->seedCompany(9206);
        $foreign = $this->tx($foreignCompany, $foreignAccount, 1);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $this->call($client, 'POST', '/api/cash/transactions/bulk-delete', ['ids' => [(string) $c->getId(), (string) $foreign->getId()]]);
        self::assertResponseStatusCodeSame(422);
        $this->em()->clear();
        self::assertFalse($this->reload($c)->isDeleted(), 'Чужой id в пачке — не удаляется ничего.');

        $this->call($client, 'POST', '/api/cash/transactions/bulk-delete', ['ids' => [(string) $a->getId(), (string) $b->getId()]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['deleted' => 2], $this->decode($client));
        $this->em()->clear();
        self::assertTrue($this->reload($a)->isDeleted());
        self::assertTrue($this->reload($b)->isDeleted());
        self::assertFalse($this->reload($foreign)->isDeleted());

        foreach ([[], array_fill(0, 201, (string) $c->getId()), ['не-uuid']] as $ids) {
            $this->call($client, 'POST', '/api/cash/transactions/bulk-delete', ['ids' => $ids]);
            self::assertResponseStatusCodeSame(422);
            self::assertSame('validation_failed', $this->decode($client)['error']['code']);
        }
    }

    public function testBulkDeleteRefusesAlreadyDeletedAndLockedRows(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9212);
        $live = $this->tx($company, $account, 1);
        $deleted = $this->tx($company, $account, 2);
        $deleted->markDeleted((string) $owner->getId());
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $this->call($client, 'POST', '/api/cash/transactions/bulk-delete', ['ids' => [(string) $live->getId(), (string) $deleted->getId()]]);
        self::assertResponseStatusCodeSame(422);
        $this->em()->clear();
        self::assertFalse($this->reload($live)->isDeleted(), 'Устаревший выбор (уже удалённая) — не удаляется ничего.');
    }

    public function testBulkDeleteRefusesRowsOfClosedPeriod(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9213);
        $live = $this->tx($company, $account, 1);
        $company->setFinanceLockBefore(new \DateTimeImmutable('today'));
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $this->call($client, 'POST', '/api/cash/transactions/bulk-delete', ['ids' => [(string) $live->getId()]]);
        self::assertResponseStatusCodeSame(422);
        $this->em()->clear();
        self::assertFalse($this->reload($live)->isDeleted(), 'Закрытый период — не удаляется.');
    }

    public function testSuggestionAcceptDismissAndRepeat(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9207);
        $category = $this->category($company, 9207);
        $first = $this->tx($company, $account, 1);
        $second = $this->tx($company, $account, 2);
        $accept = $this->suggestion($company, $first, $category, 1);
        $dismiss = $this->suggestion($company, $second, $category, 2);
        [, $foreignCompany, $foreignAccount] = $this->seedCompany(9208);
        $foreignCategory = $this->category($foreignCompany, 9208);
        $foreign = $this->suggestion($foreignCompany, $this->tx($foreignCompany, $foreignAccount, 1), $foreignCategory, 3);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $this->call($client, 'POST', '/api/cash/ai-suggestions/'.$accept->getId().'/accept');
        self::assertResponseIsSuccessful();
        self::assertSame(['outcome' => 'accepted'], $this->decode($client));
        $this->em()->clear();
        self::assertSame((string) $category->getId(), $this->reload($first)->getCashflowCategory()?->getId());

        $this->call($client, 'POST', '/api/cash/ai-suggestions/'.$accept->getId().'/accept');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('cash_category_suggestion_state', $this->decode($client)['error']['code']);

        $this->call($client, 'POST', '/api/cash/ai-suggestions/'.$dismiss->getId().'/dismiss');
        self::assertResponseStatusCodeSame(204);
        $this->em()->clear();
        self::assertSame(CashCategorySuggestionStatus::DISMISSED, $this->em()->find(CashCategorySuggestion::class, $dismiss->getId())?->getStatus());
        self::assertNull($this->reload($second)->getCashflowCategory());

        $this->call($client, 'POST', '/api/cash/ai-suggestions/'.$foreign->getId().'/accept');
        self::assertResponseStatusCodeSame(404);
        self::assertSame('cash_category_suggestion_not_found', $this->decode($client)['error']['code']);
    }

    public function testApplyReportsSkippedCategoryAndDoesNotConfirmEmptyPlan(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9220);
        $category = $this->category($company, 9220);
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        $rule = new CashTransactionAutoRule('59220000-0000-4000-8000-0000000000aa', $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category, $party);
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'HOSTKEY'));
        $this->em()->persist($party);
        $this->em()->persist($rule);
        $tx = $this->tx($company, $account, 1, direction: CashDirection::INFLOW)->setDescription('Сторно HOSTKEY')->setAmount('1990.00');
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $url = '/api/cash/transactions/'.$tx->getId().'/auto-rule';
        $client->request('GET', $url);
        $preview = $this->decode($client);
        self::assertIsString($preview['message']);
        $this->call($client, 'POST', $url, ['rule_id' => $rule->getId(), 'confirmation' => $preview['confirmation']]);
        self::assertResponseIsSuccessful();
        $result = $this->decode($client);
        self::assertTrue($result['ok']);
        self::assertTrue($result['changed']);
        self::assertSame($preview['message'], $result['message']);
        $this->em()->clear();
        self::assertNull($this->reload($tx)->getCashflowCategory());
        self::assertSame($party->getId(), $this->reload($tx)->getCounterparty()?->getId());

        $client->request('GET', $url);
        self::assertNull($this->decode($client)['confirmation']);
    }

    public function testAutoRulePreviewExplainsBothWinnersAndRejectsChangedSecondWinner(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9221);
        $category = $this->category($company, 9221);
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        $newParty = CounterpartyBuilder::aCounterparty()->withIndex(2)->withId('59221000-0000-4000-8000-000000000022')->withCompany($company)->build();
        $categoryRule = new CashTransactionAutoRule('59221000-0000-4000-8000-0000000000aa', $company, 'Услуги хостинга', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $category);
        $partyRule = new CashTransactionAutoRule('59221000-0000-4000-8000-0000000000bb', $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $category, $party);
        foreach ([$categoryRule, $partyRule] as $rule) {
            $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'HOSTKEY'));
            $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::AMOUNT, operator: CashTransactionAutoRuleConditionOperator::EQUAL, value: '1 990,00'));
            $this->em()->persist($rule);
        }
        foreach ([$party, $newParty] as $counterparty) {
            $this->em()->persist($counterparty);
        }
        $tx = $this->tx($company, $account, 1)->setDescription('HOSTKEY')->setAmount('1990.00');
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $url = '/api/cash/transactions/'.$tx->getId().'/auto-rule';
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $preview = $this->decode($client);
        self::assertSame(['cashflowCategory', 'counterparty'], array_column($preview['changes'], 'field'));
        self::assertSame([$categoryRule->getId(), $partyRule->getId()], array_column($preview['changes'], 'rule_id'));
        self::assertSame([1, 1], array_column($preview['changes'], 'revision'));
        self::assertSame([$category->getId(), $party->getId()], array_column($preview['changes'], 'to_id'));
        self::assertSame(['DESCRIPTION', 'AMOUNT'], array_column($preview['matching_rules'][0]['conditions'], 'field'));
        self::assertSame(3, $preview['matching_rules'][0]['specificity']);
        $fields = array_column($preview['fields'], null, 'field');
        self::assertSame('change', $fields['cashflowCategory']['status']);
        self::assertSame([$partyRule->getId()], $fields['cashflowCategory']['other_rule_ids']);
        self::assertSame($partyRule->getId(), $fields['counterparty']['rule_id']);
        self::assertSame('Не задано', $fields['cashflowCategory']['from']);
        self::assertSame([['field' => 'cashflowCategory', 'id' => $category->getId(), 'label' => $category->getName()]], $preview['matching_rules'][0]['targets']);

        self::assertIsString($preview['confirmation']);
        $colleague = UserBuilder::aUser()->withIndex(9223)->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole('59221000-0000-4000-8000-000000000033', 'Финансист', ['finance' => 'write'], $company);
        foreach ([$colleague, $role, CompanyMemberBuilder::aMember()->withCompany($company)->withUser($colleague)->withAccessRole($role)->build()] as $row) {
            $this->em()->persist($row);
        }
        $this->em()->flush();
        $this->login($client, $colleague, $company);
        $this->call($client, 'POST', $url, ['rule_id' => $categoryRule->getId(), 'confirmation' => $preview['confirmation']]);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->decode($client)['stale']);
        $this->login($client, $owner, $company);

        // Меняется второе правило. Первое правило по-прежнему выигрывает для статьи.
        $this->em()->getConnection()->executeStatement(
            'UPDATE cash_transaction_auto_rule SET counterparty_id = ?, revision = revision + 1 WHERE id = ?',
            [$newParty->getId(), $partyRule->getId()],
        );
        $this->call($client, 'POST', $url, ['rule_id' => $categoryRule->getId(), 'confirmation' => $preview['confirmation']]);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->decode($client)['stale']);
        $this->em()->clear();
        self::assertNull($this->reload($tx)->getCashflowCategory());
        self::assertNull($this->reload($tx)->getCounterparty());

        $client->request('GET', $url);
        $confirmation = $this->decode($client)['confirmation'];
        $this->call($client, 'POST', $url, ['rule_id' => $categoryRule->getId(), 'confirmation' => $confirmation]);
        self::assertTrue($this->decode($client)['changed']);
        $this->call($client, 'POST', $url, ['rule_id' => $categoryRule->getId(), 'confirmation' => $confirmation]);
        self::assertFalse($this->decode($client)['changed']);
        self::assertTrue($this->decode($client)['stale']);
        $this->em()->clear();
        self::assertSame($category->getId(), $this->reload($tx)->getCashflowCategory()?->getId());
        self::assertSame($newParty->getId(), $this->reload($tx)->getCounterparty()?->getId());
        $this->em()->getConnection()->executeStatement(
            'UPDATE cash_transaction_auto_rule SET name = ?, revision = revision + 1 WHERE id = ?',
            ['Другое название', $categoryRule->getId()],
        );
        $client->request('GET', $url);
        $history = $this->decode($client)['assignment'] ?? null;
        self::assertIsArray($history);
        self::assertSame('rule', $history['source']);
        self::assertSame($owner->getId(), $history['actor_id']);
        self::assertSame($categoryRule->getId(), $history['rule_id']);
        self::assertSame(1, $history['revision']);
        self::assertSame('Услуги хостинга', $history['definition']['name']);
        self::assertSame($category->getId(), $history['definition']['targets'][0]['id']);
        self::assertNull($this->decode($client)['confirmation']);
    }

    public function testApplyReturnsStaleWhenOperationIsDeletedAfterPreview(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9222);
        $category = $this->category($company, 9222);
        $rule = new CashTransactionAutoRule('59222000-0000-4000-8000-0000000000aa', $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $category);
        $this->em()->persist($rule);
        $tx = $this->tx($company, $account, 1);
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $url = '/api/cash/transactions/'.$tx->getId().'/auto-rule';
        $client->request('GET', $url);
        $token = $this->decode($client)['confirmation'];
        self::assertIsString($token);
        $this->em()->getConnection()->executeStatement('UPDATE cash_transaction SET deleted_at = NOW() WHERE id = ?', [$tx->getId()]);

        $this->call($client, 'POST', $url, ['rule_id' => $rule->getId(), 'confirmation' => $token]);
        self::assertResponseIsSuccessful();
        $result = $this->decode($client);
        self::assertTrue($result['stale'] ?? false);
        self::assertFalse($result['changed']);
    }

    public function testRuleSuggestionDecisionRequiresWriteAccessAndValidPayload(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9217);
        $category = $this->category($company, 9217);
        $rule = new CashTransactionAutoRule('59217000-0000-4000-8000-0000000000aa', $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $rule->setMode(CashTransactionAutoRuleMode::SUGGEST);
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'HOSTKEY'));
        $transaction = $this->tx($company, $account, 1)->setDescription('HOSTKEY');
        $ai = $this->suggestion($company, $transaction, $category, 1);
        $reader = UserBuilder::aUser()->withIndex(9297)->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole('59217000-0000-4000-8000-0000000000bb', 'Только просмотр', ['finance' => 'read'], $company);
        foreach ([$rule, $reader, $role, CompanyMemberBuilder::aMember()->withCompany($company)->withUser($reader)->withAccessRole($role)->build()] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $previewPath = '/api/cash/transactions/'.$transaction->getId().'/auto-rule';
        $decisionPath = $previewPath.'/suggestions/'.$rule->getId();

        $this->login($client, $reader, $company);
        $client->request('GET', $previewPath);
        self::assertResponseIsSuccessful();
        $preview = $this->decode($client);
        self::assertSame('none', $preview['status']);
        self::assertSame($ai->getId(), $preview['ai_suggestion']['id']);
        self::assertSame($category->getId(), $preview['suggestions'][0]['category_id']);
        self::assertNull($preview['suggestions'][0]['confirmation']);
        $this->call($client, 'POST', $decisionPath, ['revision' => 1, 'accept' => true, 'confirmation' => str_repeat('c', 64)]);
        self::assertResponseStatusCodeSame(403);

        $this->login($client, $owner, $company);
        $this->call($client, 'POST', $decisionPath, ['revision' => 1, 'accept' => true, 'confirmation' => 'invalid']);
        self::assertResponseStatusCodeSame(422);
        $client->request('GET', $previewPath);
        self::assertResponseIsSuccessful();
        $offered = $this->decode($client)['suggestions'][0];
        $this->call($client, 'POST', $decisionPath, ['revision' => $offered['revision'], 'accept' => true, 'confirmation' => $offered['confirmation']]);
        self::assertResponseIsSuccessful();
        self::assertSame('accepted', $this->decode($client)['outcome']);
        self::assertSame($category->getId(), $this->reload($transaction)->getCashflowCategory()?->getId());
        $client->request('GET', $previewPath);
        self::assertResponseIsSuccessful();
        self::assertNull($this->decode($client)['ai_suggestion']);
    }

    public function testAutoRulePreviewAndApply(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9209);
        $category = $this->category($company, 9209);
        $rule = new CashTransactionAutoRule('59209000-0000-4000-8000-0000000000aa', $company, 'Правило аренды', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'аренд'));
        $this->em()->persist($rule);
        $matching = $this->tx($company, $account, 1);
        $matching->setDescription('Оплата аренды');
        $matching->setCardPayment(['merchant' => 'HOSTKEY', 'mcc' => '7372', 'terminalId' => null, 'kind' => 'PURCHASE']);
        $other = $this->tx($company, $account, 2);
        $other->setDescription('Комиссия банка');
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->request('GET', '/api/cash/transactions/'.$other->getId().'/auto-rule');
        self::assertResponseIsSuccessful();
        self::assertSame('none', $this->decode($client)['status']);

        $client->request('GET', '/api/cash/transactions/'.$matching->getId().'/auto-rule');
        self::assertResponseIsSuccessful();
        $preview = $this->decode($client);
        self::assertSame('found', $preview['status']);
        self::assertSame('HOSTKEY', $preview['card_payment']['merchant']);
        self::assertSame('7372', $preview['card_payment']['mcc']);
        self::assertSame('unresolved', $preview['card_payment']['recognition']);
        self::assertSame(['id' => '59209000-0000-4000-8000-0000000000aa', 'name' => 'Правило аренды', 'operation_type' => 'ANY'], $preview['rule']);
        self::assertSame([], $preview['conflicts']);

        $this->call($client, 'POST', '/api/cash/transactions/'.$matching->getId().'/auto-rule', ['rule_id' => '59209000-0000-4000-8000-0000000000aa', 'confirmation' => $preview['confirmation']]);
        self::assertResponseIsSuccessful();
        $result = $this->decode($client);
        self::assertTrue($result['ok']);
        self::assertTrue($result['changed']);
        $this->em()->clear();
        self::assertSame((string) $category->getId(), $this->reload($matching)->getCashflowCategory()?->getId());
    }

    public function testCreateFromCreatesDocumentAndHidesForeign(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9210);
        $plCategory = (new PLCategory('59210000-0000-4000-8000-0000000000bb', $company))->setName('Выбытия')->setFlow(PLFlow::EXPENSE);
        $this->em()->persist($plCategory);
        $category = $this->category($company, 9210)->setAllowPlDocument(true)->setPlCategory($plCategory);
        $tx = $this->tx($company, $account, 1);
        $tx->setCashflowCategory($category);
        $tx->replaceSplits([new CashTransactionSplit($tx, $category, $tx->getAmount(), CashTransactionSplitSource::MANUAL)]);
        [, $foreignCompany, $foreignAccount] = $this->seedCompany(9211);
        $foreign = $this->tx($foreignCompany, $foreignAccount, 1);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $this->call($client, 'POST', '/api/cash/transactions/'.$tx->getId().'/create-from', ['confirmed' => true]);
        self::assertResponseIsSuccessful();
        $documents = $this->em()->getConnection()->fetchFirstColumn('SELECT id FROM documents WHERE cash_transaction_id = :id', ['id' => $tx->getId()]);
        self::assertCount(1, $documents);
        self::assertSame(['success' => true, 'flash' => 'Документ ОПиУ создан.', 'document_id' => $documents[0]], $this->decode($client));

        $this->call($client, 'POST', '/api/cash/transactions/'.$foreign->getId().'/create-from', ['confirmed' => true]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('cash_transaction_not_found', $this->decode($client)['error']['code']);
    }

    public function testMemberWithoutFinanceAccessCannotDelete(): void
    {
        $client = static::createClient();
        [, $company, $account] = $this->seedCompany(9212);
        $tx = $this->tx($company, $account, 1);
        $member = UserBuilder::aUser()->withIndex(9213)->withRoles(['ROLE_COMPANY_USER'])->build();
        $this->em()->persist($member);
        $this->em()->persist(CompanyMemberBuilder::aMember()->withCompany($company)->withUser($member)->withRole(CompanyMember::ROLE_OPERATOR)->withAccessRole(null)->build());
        $this->em()->flush();
        $this->login($client, $member, $company);

        $this->call($client, 'DELETE', '/api/cash/transactions/'.$tx->getId());

        self::assertResponseStatusCodeSame(403);
        self::assertSame('access_denied', $this->decode($client)['error']['code']);
        $this->em()->clear();
        self::assertFalse($this->reload($tx)->isDeleted());
    }

    public function testReadOnlyMemberSeesListButCannotChange(): void
    {
        $client = static::createClient();
        [, $company, $account] = $this->seedCompany(9214);
        $tx = $this->tx($company, $account, 1);
        $reader = UserBuilder::aUser()->withIndex(9215)->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole('59214000-0000-4000-8000-0000000000cc', 'Только просмотр', ['finance' => 'read'], $company);
        foreach ([$reader, $role, CompanyMemberBuilder::aMember()->withCompany($company)->withUser($reader)->withAccessRole($role)->build()] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $reader, $company);

        $client->request('GET', '/api/cash/transactions');
        self::assertResponseIsSuccessful();

        $id = (string) $tx->getId();
        foreach ([
            ['GET', '/api/cash/transactions/ids', null],
            ['POST', '/api/cash/transactions/assign', ['field' => 'category', 'items' => [['id' => $id, 'expected' => null, 'value' => null]]]],
            ['POST', '/api/cash/transactions/restore', ['ids' => [$id]]],
            ['DELETE', '/api/cash/transactions/'.$id, null],
            ['POST', '/api/cash/transactions/bulk-delete', ['ids' => [$id]]],
            ['POST', '/api/cash/transactions/'.$id.'/auto-rule', ['rule_id' => '59214000-0000-4000-8000-0000000000dd']],
            ['POST', '/api/cash/transactions/'.$id.'/create-from', ['confirmed' => true]],
        ] as [$method, $url, $json]) {
            $this->call($client, $method, $url, $json);
            self::assertResponseStatusCodeSame(403, $method.' '.$url);
        }
        $this->em()->clear();
        self::assertFalse($this->reload($tx)->isDeleted());
    }

    public function testDeleteRefusesRowOfClosedPeriod(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9216);
        $tx = $this->tx($company, $account, 1);
        $company->setFinanceLockBefore(new \DateTimeImmutable('today'));
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $this->call($client, 'DELETE', '/api/cash/transactions/'.$tx->getId());

        self::assertResponseStatusCodeSame(422);
        $this->em()->clear();
        self::assertFalse($this->reload($tx)->isDeleted());
    }

    public function testBulkDeleteLimitIsValidatedAsInput(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9217);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $ids = array_map(static fn (int $n): string => sprintf('69217000-0000-4000-8000-%012d', $n), range(1, 101));
        $this->call($client, 'POST', '/api/cash/transactions/bulk-delete', ['ids' => $ids]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation_failed', $this->decode($client)['error']['code']);
    }

    public function testAcceptOfStaleSuggestionSaysSoAndKeepsCategory(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9218);
        $suggested = $this->category($company, 9218);
        $manual = new CashflowCategory('59218000-0000-4000-8000-0000000000ee', $company);
        $manual->setName('Связь');
        $manual->setOperationType(PaymentPlanType::OUTFLOW);
        $this->em()->persist($manual);
        $tx = $this->tx($company, $account, 1);
        $tx->setCashflowCategory($manual);
        $suggestion = $this->suggestion($company, $tx, $suggested, 1);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $this->call($client, 'POST', '/api/cash/ai-suggestions/'.$suggestion->getId().'/accept');

        self::assertResponseIsSuccessful();
        self::assertSame(['outcome' => 'stale'], $this->decode($client));
        $this->em()->clear();
        self::assertSame('59218000-0000-4000-8000-0000000000ee', $this->reload($tx)->getCashflowCategory()?->getId());
    }

    public function testCreateFromRefusesDeletedTransaction(): void
    {
        $client = static::createClient();
        [$owner, $company, $account] = $this->seedCompany(9219);
        $plCategory = (new PLCategory('59219000-0000-4000-8000-0000000000bb', $company))->setName('Выбытия')->setFlow(PLFlow::EXPENSE);
        $this->em()->persist($plCategory);
        $category = $this->category($company, 9219)->setAllowPlDocument(true)->setPlCategory($plCategory);
        $tx = $this->tx($company, $account, 1);
        $tx->setCashflowCategory($category);
        $tx->replaceSplits([new CashTransactionSplit($tx, $category, $tx->getAmount(), CashTransactionSplitSource::MANUAL)]);
        $this->em()->flush();
        $this->login($client, $owner, $company);
        // Удалили в другой вкладке, пока здесь было открыто подтверждение.
        $this->em()->getConnection()->executeStatement('UPDATE cash_transaction SET deleted_at = NOW() WHERE id = :id', ['id' => $tx->getId()]);

        $this->call($client, 'POST', '/api/cash/transactions/'.$tx->getId().'/create-from', ['confirmed' => true]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents WHERE cash_transaction_id = :id', ['id' => $tx->getId()]));
    }

    /**
     * @return array{0: User, 1: Company, 2: MoneyAccount}
     */
    private function seedCompany(int $index): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(sprintf('3%04d000-0000-4000-8000-000000000001', $index))->forCompany($company)->build();
        foreach ([$owner, $company, $account] as $entity) {
            $this->em()->persist($entity);
        }

        return [$owner, $company, $account];
    }

    private function category(Company $company, int $index): CashflowCategory
    {
        $category = new CashflowCategory(sprintf('5%04d000-0000-4000-8000-000000000001', $index), $company);
        $category->setName('Аренда');
        $category->setOperationType(PaymentPlanType::OUTFLOW);
        $this->em()->persist($category);

        return $category;
    }

    private function tx(Company $company, MoneyAccount $account, int $n, bool $transfer = false, CashDirection $direction = CashDirection::OUTFLOW): CashTransaction
    {
        $builder = CashTransactionBuilder::aCashTransaction()
            ->withId(sprintf('6%s-0000-4000-8000-%012d', substr((string) $company->getId(), -7), $n))
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->withAmount('1000.00')
            ->withDirection($direction)
            ->withOccurredAt(new \DateTimeImmutable('today -3 days'));
        $tx = ($transfer ? $builder->asTransfer() : $builder)->build();
        $this->em()->persist($tx);

        return $tx;
    }

    private function suggestion(Company $company, CashTransaction $tx, CashflowCategory $category, int $n): CashCategorySuggestion
    {
        $suggestion = new CashCategorySuggestion((string) $company->getId(), (string) $tx->getId(), sprintf('7%s-0000-4000-8000-%012d', substr((string) $company->getId(), -7), $n), new \DateTimeImmutable('-1 hour'));
        $suggestion->suggest((string) $category->getId(), 0.91, 'accepted', 'stub/categorize', 'categorize_transactions/v1', new \DateTimeImmutable());
        $this->em()->persist($suggestion);

        return $suggestion;
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }

    /**
     * @param array<string, mixed>|null $json
     */
    private function call(KernelBrowser $client, string $method, string $url, ?array $json = null): void
    {
        $server = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')];
        if (null !== $json) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $client->request($method, $url, server: $server, content: null === $json ? null : json_encode($json, \JSON_THROW_ON_ERROR));
    }

    private function reload(CashTransaction $tx): CashTransaction
    {
        $fresh = $this->em()->find(CashTransaction::class, $tx->getId());
        self::assertInstanceOf(CashTransaction::class, $fresh);

        return $fresh;
    }

    private function deletedBy(CashTransaction $tx): ?string
    {
        $value = $this->em()->getConnection()->fetchOne('SELECT deleted_by FROM cash_transaction WHERE id = :id', ['id' => $tx->getId()]);

        return false === $value ? null : (string) $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(KernelBrowser $client): array
    {
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
