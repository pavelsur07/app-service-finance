<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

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

final class CashMerchantAliasControllerTest extends WebTestCaseBase
{
    public function testPreviewLinkAndUnlinkWithoutWritingTheTransaction(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $merchant = CounterpartyBuilder::aCounterparty()->withCompany($company)->withName('Хостинг')->build();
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
        foreach ([$user, $company, $merchant, $category, $transaction->getMoneyAccount(), $transaction, $rule] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $edit = $client->request('GET', '/cash-transaction-auto-rules/'.$rule->getId().'/edit');
        $rulePreview = $client->submit($edit->selectButton('Проверить')->form());
        $staleRuleConfirmation = $rulePreview->selectButton('Подтвердить и включить')->form();

        $url = '/cash-transaction-auto-rules/merchant-aliases';
        $page = $client->request('GET', $url.'?transaction='.$transaction->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-merchant-aliases]');
        self::assertSame('HOSTKEY', $page->filter('input[name="form[merchant]"]')->attr('value'));

        $values = $page->selectButton('Проверить влияние')->form()->getPhpValues();
        $values['form']['counterparty'] = $merchant->getId();
        $checked = $client->request('POST', $url, $values);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-merchant-impact]', 'Хостинг по продавцу');
        self::assertSelectorNotExists('[data-merchant-unlink]');

        $client->submit($checked->selectButton('Привязать')->form());
        self::assertResponseRedirects($url);
        $linked = $client->followRedirect();
        self::assertSelectorTextContains('[data-merchant-aliases]', 'HOSTKEY');

        $client->submit($staleRuleConfirmation);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Повторите проверку.');
        $linked = $client->request('GET', $url);

        $checkedRemoval = $client->submit($linked->selectButton('Проверить снятие')->form());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-merchant-impact]', 'Хостинг по продавцу');
        self::assertSelectorExists('[data-merchant-unlink]');

        $client->request('POST', $url, [
            '_token' => 'invalid',
            'unlinkIntent' => 'unlink',
            'merchant' => 'HOSTKEY',
            'counterparty' => $merchant->getId(),
        ]);
        self::assertResponseStatusCodeSame(403);
        $linked = $client->request('GET', $url.'?page=20');
        self::assertResponseIsSuccessful();
        $client->submit($linked->selectButton('Снять привязку')->form());
        self::assertResponseRedirects($url);
        $client->followRedirect();
        self::assertSelectorNotExists('[data-merchant-unlink]');

        $saved = $this->em()->find(CashTransaction::class, $transaction->getId());
        self::assertInstanceOf(CashTransaction::class, $saved);
        self::assertNull($saved->getCounterparty());
        self::assertNull($saved->getCashflowCategory());
    }
}
