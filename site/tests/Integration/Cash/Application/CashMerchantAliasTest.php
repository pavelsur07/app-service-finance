<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Cash\Application\AutoRule\ChangeCashMerchantAliasAction;
use App\Cash\Application\Service\AutoRule\CashAutoRuleMatcher;
use App\Cash\Application\Service\AutoRule\CashMerchantAliases;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleComparisonVersion;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Infrastructure\Repository\CashMerchantAliasRepository;
use App\Company\Facade\CounterpartyFacade;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;

final class CashMerchantAliasTest extends IntegrationTestCase
{
    public function testMerchantRuleUsesUniqueAliasAndKeepsExplicitCounterparty(): void
    {
        $user = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($user)->build();
        $otherCompany = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($user)->build();
        $first = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('ООО Хостинг')->build();
        $second = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('ООО Сервер')->build();
        $foreign = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($otherCompany)->withName('Другая компания')->build();
        foreach ([$user, $company, $otherCompany, $first, $second, $foreign] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $companyId = (string) $company->getId();
        $aliases = self::getContainer()->get(CashMerchantAliases::class);
        $changeAlias = new ChangeCashMerchantAliasAction(
            $this->connection,
            new CashMerchantAliasRepository($this->connection),
            self::getContainer()->get(CounterpartyFacade::class),
            $aliases,
        );
        $matcher = self::getContainer()->get(CashAutoRuleMatcher::class);
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Хостинг', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $category);
        $rule->setComparisonVersion(CashTransactionAutoRuleComparisonVersion::NORMALIZED);
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::MERCHANT_COUNTERPARTY,
            operator: CashTransactionAutoRuleConditionOperator::EQUAL,
            counterparty: $first,
        ));
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withDirection(CashDirection::OUTFLOW)->build();
        $transaction->setCardPayment(['merchant' => 'HOSTKEY', 'mcc' => null, 'terminalId' => null, 'kind' => 'PURCHASE']);

        $changeAlias((string) $otherCompany->getId(), 'HOSTKEY', (string) $foreign->getId(), true);
        self::assertFalse($matcher->matches($rule, $transaction));
        $changeAlias($companyId, '«Hostkey»', (string) $first->getId(), true);
        $changeAlias($companyId, 'Hostkey', (string) $first->getId(), true);
        self::assertSame($rule, $matcher->match($transaction, [$rule])->winners['cashflowCategory']);
        self::assertNull($transaction->getCounterparty());

        $fingerprint = $aliases->fingerprint($companyId);
        $first->setManualDisplayName('Хостинг для отчёта');
        $this->em->flush();
        $aliases->reset();
        self::assertSame('Хостинг для отчёта', $aliases->candidates($companyId, 'HOSTKEY')[(string) $first->getId()]);
        self::assertSame($fingerprint, $aliases->fingerprint($companyId));

        $changeAlias($companyId, 'Hostkey', (string) $second->getId(), true);
        self::assertNotSame($fingerprint, $aliases->fingerprint($companyId));
        self::assertCount(2, $aliases->candidates($companyId, 'HOSTKEY'));
        self::assertSame('ambiguous', $matcher->merchantEvidence($transaction)['recognition'] ?? null);
        self::assertFalse($matcher->matches($rule, $transaction));
        $transaction->setCounterparty($first);
        self::assertTrue($matcher->matches($rule, $transaction));
        $transaction->setCounterparty($second);
        self::assertFalse($matcher->matches($rule, $transaction));

        $changeAlias($companyId, 'HOSTKEY', (string) $second->getId(), false);
        $transaction->setCounterparty(null);
        $transaction->setDirection(CashDirection::INFLOW)->setCardPayment(['merchant' => 'HOSTKEY', 'mcc' => null, 'terminalId' => null, 'kind' => 'REFUND']);
        self::assertFalse($matcher->matches($rule, $transaction));
        $rule->setOperationType(CashTransactionAutoRuleOperationType::ANY);
        self::assertFalse($matcher->matches($rule, $transaction));
    }
}
