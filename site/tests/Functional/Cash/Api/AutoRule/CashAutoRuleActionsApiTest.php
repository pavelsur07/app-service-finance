<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api\AutoRule;

use App\Cash\Application\Service\AutoRule\CashRuleHistoryCandidates;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Infrastructure\Query\CashTransactionAutoRuleCandidateQuery;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\ServiceGateway\Application\DTO\AiCompanyBudget;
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

/** Действия раздела автоправил в JSON API: отключение, удаление, отклонение кандидата, поиск фразы. */
final class CashAutoRuleActionsApiTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    public function testDisableAndDeleteRepeatAreCompanyScopedAndNeedWriteAndToken(): void
    {
        $client = static::createClient();
        [$user, $company, $rule] = $this->fixtures(1);
        [, , $foreign] = $this->fixtures(2);
        $this->login($client, $user, $company);
        $url = '/api/cash/auto-rules/'.$rule->getId();

        self::assertSame('cash_invalid_csrf', $this->send($client, 'POST', $url.'/disable', token: false)['error']['code']);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reload($rule)->isActive());

        self::assertSame([], $this->send($client, 'POST', $url.'/disable'));
        self::assertResponseStatusCodeSame(204);
        $disabled = $this->reload($rule);
        self::assertFalse($disabled->isActive());
        $this->send($client, 'POST', $url.'/disable');
        self::assertResponseStatusCodeSame(204, 'Повтор отключения — тот же ответ.');
        $repeated = $this->reload($rule);
        self::assertFalse($repeated->isActive());
        self::assertSame($disabled->getRevision(), $repeated->getRevision(), 'Повтор ничего не меняет.');

        self::assertSame('not_found', $this->send($client, 'POST', '/api/cash/auto-rules/'.$foreign->getId().'/disable')['error']['code']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('not_found', $this->send($client, 'DELETE', '/api/cash/auto-rules/'.$foreign->getId())['error']['code']);
        self::assertResponseStatusCodeSame(404);
        self::assertTrue($this->reload($foreign)->isActive());

        $this->login($client, $this->member($company, 14101, 'read'), $company);
        self::assertSame('access_denied', $this->send($client, 'DELETE', $url)['error']['code']);
        self::assertResponseStatusCodeSame(403);
        $this->send($client, 'POST', $url.'/disable');
        self::assertResponseStatusCodeSame(403);

        $this->login($client, $user, $company);
        self::assertSame('cash_invalid_csrf', $this->send($client, 'DELETE', $url, token: false)['error']['code']);
        self::assertNotNull($this->em()->find(CashTransactionAutoRule::class, $rule->getId()));
        self::assertSame([], $this->send($client, 'DELETE', $url));
        self::assertResponseStatusCodeSame(204);
        $this->em()->clear();
        self::assertNull($this->em()->find(CashTransactionAutoRule::class, $rule->getId()));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_transaction_auto_rule_condition WHERE auto_rule_id = ?', [$rule->getId()]));
        self::assertNotNull($this->em()->getRepository(AuditLog::class)->findOneBy(['entityId' => $rule->getId(), 'action' => AuditLogAction::DELETE]));
        $this->send($client, 'DELETE', $url);
        self::assertResponseStatusCodeSame(404);
    }

    public function testCandidateDraftModesAndDismissal(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = $this->account($company);
        $party = CounterpartyBuilder::aCounterparty()->withIndex(1)->withCompany($company)->withName('Поставщик связи')->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->withName('Связь')->build();
        foreach ([$user, $company, $account, $party, $category] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        foreach ([3, 3, 4, 4, 5] as $offset) {
            $operation = $this->operation($company, $account, $category, $today->modify('first day of this month')->modify('-'.$offset.' months')->modify('last day of this month'));
            $operation->setCounterparty($party);
            $this->em()->persist($operation);
            $this->em()->persist($this->manualCategoryAudit($operation, $user, $today));
        }
        $this->em()->flush();
        $companyId = (string) $company->getId();
        $strict = self::getContainer()->get(CashTransactionAutoRuleCandidateQuery::class)->findForCompany($companyId, $today->modify('-180 days'), $today);
        $strictKey = array_find($strict, static fn ($item): bool => $item->value === $party->getId())?->key();
        $verified = self::getContainer()->get(CashRuleHistoryCandidates::class)->report($companyId, $today)->candidates;
        self::assertNotNull($strictKey);
        self::assertCount(1, $verified);
        $verifiedKey = $verified[0]->key();
        $this->login($client, $user, $company);

        $form = $this->getJson($client, '/api/cash/auto-rules/form?candidate='.$strictKey);
        self::assertSame('automatic', $form['values']['mode']);
        self::assertSame('Поставщик связи → Связь', $form['values']['name']);
        self::assertSame((string) $category->getId(), $form['values']['cashflow_category_id']);
        self::assertSame(['COUNTERPARTY', 'EQUAL', $party->getId()], [$form['values']['conditions'][0]['field'], $form['values']['conditions'][0]['operator'], $form['values']['conditions'][0]['counterparty_id']]);
        self::assertSame([['value' => $party->getId(), 'label' => 'Поставщик связи']], $form['counterparties']);
        $form = $this->getJson($client, '/api/cash/auto-rules/form?candidate='.$verifiedKey);
        self::assertSame(['disabled', 2], [$form['values']['mode'], $form['values']['comparison_version']]);

        $dismiss = '/api/cash/auto-rules/candidates/dismiss';
        self::assertSame('cash_invalid_csrf', $this->send($client, 'POST', $dismiss, ['key' => $verifiedKey], token: false)['error']['code']);
        foreach ([str_repeat('b', 64), 'не ключ'] as $key) {
            self::assertSame('not_found', $this->send($client, 'POST', $dismiss, ['key' => $key])['error']['code']);
            self::assertResponseStatusCodeSame(404);
        }
        $dismissals = fn (): int => (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM cash_rule_candidate_dismissal WHERE company_id = ?', [$companyId]);
        self::assertSame(0, $dismissals());
        foreach (['первый раз', 'повтор'] as $attempt) {
            self::assertSame(['message' => 'Кандидат отклонён.'], $this->send($client, 'POST', $dismiss, ['key' => $verifiedKey]), $attempt);
        }
        self::assertSame(1, $dismissals());
        self::assertSame(['code' => 'not_found', 'message' => 'Кандидат уже недоступен. Обновите список предложений.'], $this->error($client, '/api/cash/auto-rules/form?candidate='.$verifiedKey, 404));

        $this->login($client, $this->member($company, 14111, 'read'), $company);
        $this->send($client, 'POST', $dismiss, ['key' => $strictKey]);
        self::assertResponseStatusCodeSame(403);
        $this->login($client, $this->member($company, 14112, ''), $company);
        self::assertSame('access_denied', $this->error($client, '/api/cash/auto-rules/form?candidate='.$strictKey, 403)['code']);
        self::assertSame(1, $dismissals());
    }

    public function testPhraseRequestReturnsNoticeAndRefusals(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $target = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->withName('Лицензия')->build();
        $other = CashflowCategoryBuilder::aCashflowCategory()->withIndex(2)->withCompany($company)->withName('Внедрение')->build();
        $account = $this->account($company);
        $party = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Поставщик')->build();
        foreach ([$user, $company, $target, $other, $account, $party] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        $descriptions = ['Лицензии по счёту', 'Лицензии на год', 'Лицензии и внедрение', 'Внедрение', 'Лицензии аренда', 'Оплата лицензии', 'Лицензии и внедрение', 'Услуги'];
        foreach ([$target, $target, $other, $other, $target, $target, $other, $other] as $i => $category) {
            $operation = $this->operation($company, $account, $category, $today->modify(sprintf('-%d days', $i < 4 ? 2 + $i : 0)));
            $operation->setCounterparty($party)->setDescription($descriptions[$i]);
            $this->em()->persist($operation);
            $this->em()->persist($this->manualCategoryAudit($operation, $user, $today));
        }
        $this->em()->flush();
        $budget = new class {
            public bool $exhausted = false;
        };
        $taskId = Uuid::uuid7()->toString();
        $gateway = $this->createMock(AiTaskFacadeInterface::class);
        $gateway->method('isEnabledForCompany')->willReturn(true);
        $gateway->method('budgetFor')->willReturnCallback(static fn (): AiCompanyBudget => new AiCompanyBudget(100, $budget->exhausted ? 100 : 0, 1000, 10, 7));
        $gateway->method('taskIdFor')->willReturn($taskId);
        $gateway->expects(self::atLeastOnce())->method('requestTask')->willReturn($taskId);
        static::getContainer()->set(AiTaskFacadeInterface::class, $gateway);
        $this->login($client, $user, $company);
        $url = '/api/cash/auto-rules/candidates/phrases';
        $option = $party->getId().'/OUTFLOW/'.$target->getId();
        $searches = fn (): int => (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM cash_rule_phrase_search WHERE company_id = ?', [$company->getId()]);

        self::assertSame('not_found', $this->send($client, 'POST', $url, ['target' => $party->getId().'/SIDEWAYS/'.$target->getId()])['error']['code']);
        self::assertResponseStatusCodeSame(404);
        $budget->exhausted = true;
        self::assertSame(['code' => 'domain_rule_violated', 'message' => 'Поиск фраз недоступен по настройкам или бюджету компании.'], $this->send($client, 'POST', $url, ['target' => $option])['error']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $searches());
        $budget->exhausted = false;
        self::assertSame('Для поиска исключения откройте исправленные операции текущей редакции правила.', $this->send($client, 'POST', $url, ['target' => $option, 'purpose' => 'exclusion'])['error']['message']);
        self::assertResponseStatusCodeSame(422);

        $expected = ['status' => 'pending', 'tone' => 'success', 'message' => 'Поиск в очереди. Результат появится в списке после обработки.'];
        self::assertSame($expected, $this->send($client, 'POST', $url, ['target' => $option]));
        self::assertSame('success', $this->send($client, 'POST', $url, ['target' => $option, 'purpose' => null])['tone'], 'Повтор — тот же поиск, не ошибка.');
        self::assertSame(1, $searches());

        $this->send($client, 'POST', $url, ['target' => $option], token: false);
        self::assertResponseStatusCodeSame(403);
        $this->login($client, $this->member($company, 14121, 'read'), $company);
        $this->send($client, 'POST', $url, ['target' => $option]);
        self::assertResponseStatusCodeSame(403);
    }

    /** @return array{0: User, 1: Company, 2: CashTransactionAutoRule} */
    private function fixtures(int $index): array
    {
        $user = UserBuilder::aUser()->withIndex($index)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withIndex($index)->withCompany($company)->withName('Аренда')->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Правило аренды', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $category);
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'аренд'));
        foreach ([$user, $company, $category, $rule] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        return [$user, $company, $rule];
    }

    private function reload(CashTransactionAutoRule $rule): CashTransactionAutoRule
    {
        $this->em()->clear();
        $fresh = $this->em()->find(CashTransactionAutoRule::class, $rule->getId());
        self::assertInstanceOf(CashTransactionAutoRule::class, $fresh);

        return $fresh;
    }

    private function account(Company $company): MoneyAccount
    {
        return MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->withName('Основной счёт')->forCompany($company)->build();
    }

    private function operation(Company $company, MoneyAccount $account, CashflowCategory $category, \DateTimeImmutable $date): CashTransaction
    {
        $operation = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withCashflowCategory($category)->build();
        $operation->setOccurredAt($date)->setImportSource('bank');

        return $operation;
    }

    private function manualCategoryAudit(CashTransaction $transaction, User $actor, \DateTimeImmutable $createdAt): AuditLog
    {
        return new AuditLog(
            (string) $transaction->getCompany()->getId(),
            CashTransaction::class,
            (string) $transaction->getId(),
            AuditLogAction::UPDATE,
            ['cashflowCategory' => [null, $transaction->getCashflowCategory()?->getId()]],
            $actor->getId(),
            $createdAt,
        );
    }
}
