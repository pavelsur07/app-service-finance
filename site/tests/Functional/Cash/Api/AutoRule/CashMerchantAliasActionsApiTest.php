<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api\AutoRule;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleComparisonVersion;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/** Привязки продавцов в JSON API: влияние, привязка, снятие и устаревание подписи формы правила. */
final class CashMerchantAliasActionsApiTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    private const URL = '/api/cash/auto-rules/merchant-aliases';

    public function testPreviewLinkUnlinkAndStaleRuleConfirmation(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $merchant = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Хостинг')->build();
        $reseller = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Реселлер')->build();
        $archived = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Архивный')->asArchived()->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->withName('Хостинг')->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withDirection(CashDirection::OUTFLOW)->withOccurredAt(new \DateTimeImmutable('today -1 day'))->build();
        $transaction->setCardPayment(['merchant' => 'HOSTKEY', 'mcc' => '7372', 'terminalId' => null, 'kind' => 'PURCHASE']);
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Хостинг по продавцу', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $category);
        $rule->setComparisonVersion(CashTransactionAutoRuleComparisonVersion::NORMALIZED);
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::MERCHANT_COUNTERPARTY,
            operator: CashTransactionAutoRuleConditionOperator::EQUAL,
            counterparty: $merchant,
        ));
        foreach ([$user, $company, $merchant, $reseller, $archived, $category, $transaction->getMoneyAccount(), $transaction, $rule] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $user, $company);

        $values = $this->getJson($client, '/api/cash/auto-rules/form?id='.$rule->getId())['values'];
        $checked = $this->send($client, 'POST', '/api/cash/auto-rules/preview', ['rule_id' => $rule->getId(), 'values' => $values]);
        self::assertResponseIsSuccessful();

        $body = ['merchant' => 'HOSTKEY', 'counterparty_id' => $merchant->getId()];
        $impact = $this->send($client, 'POST', self::URL.'/preview', $body);
        self::assertResponseIsSuccessful();
        self::assertSame([1, false], [$impact['candidate_count'], $impact['ambiguous']]);
        self::assertSame(1, $impact['preview']['scanned']);
        self::assertNull($impact['preview']['diagnostics']);
        $outcomes = array_column($impact['preview']['outcomes'], 'count', 'key');
        self::assertSame(1, $outcomes['newCategory'], 'Правило по распознанному продавцу назначит статью.');
        self::assertSame((string) $transaction->getId(), array_column($impact['preview']['outcomes'], 'examples', 'key')['newCategory'][0]['id']);

        self::assertSame('Укажите название продавца и действующего контрагента.', $this->send($client, 'POST', self::URL.'/preview', ['merchant' => 'HOSTKEY', 'counterparty_id' => $archived->getId()])['error']['message']);
        self::assertResponseStatusCodeSame(422);
        $invalid = $this->send($client, 'POST', self::URL.'/link', ['merchant' => '', 'counterparty_id' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation_failed', $invalid['error']['code']);
        self::assertSame('Выберите контрагента.', $invalid['error']['fields']['counterpartyId']);
        self::assertArrayHasKey('merchant', $invalid['error']['fields']);
        self::assertSame('Выберите действующего контрагента этой компании.', $this->send($client, 'POST', self::URL.'/link', ['merchant' => 'HOSTKEY', 'counterparty_id' => $archived->getId()])['error']['message']);
        self::assertResponseStatusCodeSame(422);

        self::assertSame(['message' => 'Название привязано.'], $this->send($client, 'POST', self::URL.'/link', $body));
        self::assertSame(['HOSTKEY'], array_column($this->getJson($client, self::URL)['items'], 'merchant'));
        $stale = $this->send($client, 'POST', '/api/cash/auto-rules/save', ['rule_id' => $rule->getId(), 'draft_id' => $checked['draft_id'], 'confirmation' => $checked['confirmation'], 'values' => $values]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('confirmation_failed', $stale['error']['code']);
        self::assertStringContainsString('Повторите проверку.', $stale['error']['message']);

        $this->send($client, 'POST', self::URL.'/link', ['merchant' => 'Hostkey', 'counterparty_id' => $reseller->getId()]);
        $ambiguous = $this->send($client, 'POST', self::URL.'/preview', $body);
        self::assertSame([2, true], [$ambiguous['candidate_count'], $ambiguous['ambiguous']]);
        $removal = $this->send($client, 'POST', self::URL.'/preview', ['merchant' => 'Hostkey', 'counterparty_id' => $reseller->getId(), 'unlink' => true]);
        self::assertSame([1, false], [$removal['candidate_count'], $removal['ambiguous']]);

        self::assertSame(['message' => 'Привязка снята.'], $this->send($client, 'POST', self::URL.'/unlink', ['merchant' => 'Hostkey', 'counterparty_id' => $reseller->getId()]));
        foreach (['первый раз', 'повтор'] as $attempt) {
            self::assertSame(['message' => 'Привязка снята.'], $this->send($client, 'POST', self::URL.'/unlink', $body), $attempt);
        }
        self::assertSame(0, $this->getJson($client, self::URL)['total']);

        $this->send($client, 'POST', self::URL.'/link', $body, token: false);
        self::assertResponseStatusCodeSame(403);
        $this->login($client, $this->member($company, 14201, 'read'), $company);
        foreach (['/preview', '/link', '/unlink'] as $action) {
            $this->send($client, 'POST', self::URL.$action, $body);
            self::assertResponseStatusCodeSame(403, $action);
        }
        self::assertSame(0, $this->getJson($client, self::URL)['total']);

        $this->em()->clear();
        $saved = $this->em()->find(CashTransaction::class, $transaction->getId());
        self::assertInstanceOf(CashTransaction::class, $saved);
        self::assertNull($saved->getCounterparty());
        self::assertNull($saved->getCashflowCategory());
    }
}
