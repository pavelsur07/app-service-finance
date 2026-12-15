<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Application\Service\AutoRule;

use App\Cash\Application\Service\AutoRule\CashAutoRuleMatcher;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleComparisonVersion;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Company\Entity\ProjectDirection;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class CashAutoRuleMatcherTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, bool}> */
    public static function paymentPurposes(): iterable
    {
        yield 'substring' => ['CONTAINS', 'ПО ДОГОВОРУ АРЕНДЫ', true];
        yield 'excluded' => ['NOT_CONTAINS', 'Обеспечительный платеж', false];
        yield 'not excluded' => ['NOT_CONTAINS', 'по договору аренды', true];
        yield 'exact folded' => ['EQUAL', 'ОБЕСПЕЧИТЕЛЬНЫЙ ПЛАТЕЖ', true];
        yield 'not exact' => ['EQUAL', 'Это обеспечительный платёж', false];
        foreach (['CONTAINS', 'NOT_CONTAINS', 'EQUAL'] as $operator) {
            yield 'empty '.$operator => [$operator, null, false];
            yield 'blank '.$operator => [$operator, '   ', false];
        }
    }

    #[DataProvider('paymentPurposes')]
    public function testPaymentPurpose(string $operator, ?string $purpose, bool $expected): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Аренда', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY);
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DESCRIPTION,
            operator: CashTransactionAutoRuleConditionOperator::from($operator),
            value: 'CONTAINS' === $operator ? 'договору' : 'обеспечительный платёж',
        ));
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->build();
        $transaction->setDescription($purpose);

        self::assertSame($expected, (new CashAutoRuleMatcher())->matches($rule, $transaction));
    }

    #[TestWith([CashTransactionAutoRuleComparisonVersion::LEGACY])]
    #[TestWith([CashTransactionAutoRuleComparisonVersion::NORMALIZED])]
    public function testSharesPurposeWithinAnEvaluationAndReadsItAgainOnTheNextOne(CashTransactionAutoRuleComparisonVersion $version): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $transaction = $this->getMockBuilder(CashTransaction::class)
            ->setConstructorArgs([Uuid::uuid7()->toString(), $company, $account, CashDirection::OUTFLOW, '100.00', 'RUB', new \DateTimeImmutable()])
            ->onlyMethods(['getDescription'])
            ->getMock();
        $transaction->expects(self::exactly(2))->method('getDescription')->willReturnOnConsecutiveCalls('Оплата аренды', 'Оплата услуг');
        $rules = [];
        foreach (['оплата', 'аренды'] as $term) {
            $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, $term, CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY);
            $rule->setComparisonVersion($version);
            $rule->addCondition(new CashTransactionAutoRuleCondition(
                field: CashTransactionAutoRuleConditionField::DESCRIPTION,
                operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
                value: $term,
            ));
            $rules[] = $rule;
        }
        $matcher = new CashAutoRuleMatcher();
        self::assertCount(2, $matcher->match($transaction, $rules)->matchingRules);
        self::assertSame([$rules[0]], $matcher->match($transaction, $rules)->matchingRules);
    }

    public function testRequiredAlternativeAndExclusionGroups(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Реклама', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW);
        foreach ([
            ['Яндекс', CashTransactionAutoRuleConditionGroup::REQUIRED],
            ['Директ', CashTransactionAutoRuleConditionGroup::ALTERNATIVE],
            ['реклам', CashTransactionAutoRuleConditionGroup::ALTERNATIVE],
            ['возврат', CashTransactionAutoRuleConditionGroup::EXCLUSION],
        ] as [$text, $group]) {
            $rule->addCondition(new CashTransactionAutoRuleCondition(
                field: CashTransactionAutoRuleConditionField::DESCRIPTION,
                operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
                value: $text,
                group: $group,
            ));
        }
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withDirection(CashDirection::OUTFLOW)->build();
        $matcher = new CashAutoRuleMatcher();
        foreach ([
            ['Яндекс / Директ', true],
            ['Яндекс / реклама', true],
            ['Яндекс / Директ и реклама', true],
            ['Яндекс / возврат за рекламу', false],
            ['Яндекс / оплата', false],
            ['Другой продавец / реклама', false],
            [null, false],
        ] as [$description, $matches]) {
            $transaction->setDescription($description);
            self::assertSame($matches, $matcher->matches($rule, $transaction), (string) $description);
        }
        $transaction->setDescription('Яндекс / возврат за рекламу');
        self::assertTrue($matcher->matches($rule, $transaction, ignorePurposeExclusions: true));
        $transaction->setDescription('Яндекс / возврат');
        self::assertFalse($matcher->matches($rule, $transaction, ignorePurposeExclusions: true));

        $singleAlternative = $rule->editableDraft();
        $singleAlternative->removeCondition($singleAlternative->getConditions()->toArray()[2]);
        self::assertSame($rule->specificity(), $singleAlternative->specificity());
    }

    public function testRequiredConditionRepeatedAsAnAlternativeDoesNotBreakATie(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $firstCategory = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($company)->build();
        $secondCategory = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($company)->build();
        $first = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Первое', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $firstCategory);
        $second = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Второе', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $secondCategory);
        $required = new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DESCRIPTION,
            operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
            value: 'Яндекс',
        );
        $first->addCondition($required)
            ->addCondition((clone $required)->setGroup(CashTransactionAutoRuleConditionGroup::ALTERNATIVE))
            ->addCondition((clone $required)->setGroup(CashTransactionAutoRuleConditionGroup::ALTERNATIVE)->setValue('Директ'));
        $second->addCondition(clone $required);
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withDirection(CashDirection::OUTFLOW)->build();
        $transaction->setDescription('Яндекс Директ');

        $match = (new CashAutoRuleMatcher())->match($transaction, [$first, $second]);

        self::assertArrayNotHasKey('cashflowCategory', $match->winners);
        self::assertCount(2, $match->conflicts['cashflowCategory']);
    }

    public function testApprovedDraftKeepsGroupAndComparisonVersion(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Реклама', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY);
        foreach (['Яндекс', 'Директ'] as $text) {
            $rule->addCondition(new CashTransactionAutoRuleCondition(
                field: CashTransactionAutoRuleConditionField::DESCRIPTION,
                operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
                value: $text,
            ));
        }
        $draft = $rule->editableDraft();
        $first = $draft->getConditions()->toArray()[0];
        $draft->removeCondition($first)->addCondition($first);
        self::assertSame($rule->definitionHash(), $draft->definitionHash());

        $first->setGroup(CashTransactionAutoRuleConditionGroup::ALTERNATIVE);
        self::assertNotSame($rule->definitionHash(), $draft->definitionHash());
        $groupedHash = $draft->definitionHash();
        $draft->setComparisonVersion(CashTransactionAutoRuleComparisonVersion::NORMALIZED);
        self::assertNotSame($groupedHash, $draft->definitionHash());
        $rule->approveDraft($draft, Uuid::uuid7()->toString());
        self::assertSame($draft->definitionHash(), $rule->definitionHash());
    }

    /** @return iterable<string, array{string, ?string, ?string, bool}> */
    public static function normalizedPurposes(): iterable
    {
        yield 'normalizes punctuation and spaces' => ['EQUAL', "  «ЁЛКА»—\nДирект  ", 'елка директ', true];
        yield 'keeps identifiers' => ['EQUAL', 'Договор АБ-12/34', 'договор АБ 12 34', false];
        yield 'any phrase' => ['ANY_PHRASE', 'Оплата для Яндекс-Директ', "интернет реклама\nяндекс директ", true];
        yield 'phrase word boundaries' => ['ANY_PHRASE', 'Супердирект', 'директ', false];
        yield 'all words in any order' => ['ALL_WORDS', 'Директ, ЯНДЕКС', 'яндекс директ', true];
        yield 'absent phrase' => ['NONE_PHRASES', 'Директ Яндекс', "возврат\nплатёж отменён", true];
        yield 'one excluded phrase' => ['NONE_PHRASES', 'Платёж отменён', "возврат\nплатеж отменен", false];
        yield 'word after punctuation with no space' => ['NONE_PHRASES', 'Счёт №15,возврат', 'возврат', false];
        yield 'word after date' => ['ANY_PHRASE', '01.12.2026.Возврат', 'возврат', true];
        yield 'decimal separator stays significant' => ['EQUAL', '1,5', '1 5', false];
        yield 'blank is not negative evidence' => ['NONE_PHRASES', "\u{00A0}\n", 'возврат', false];
        yield 'blank list matches nothing' => ['ANY_PHRASE', 'Директ', "\u{00A0}\n", false];
        yield 'start' => ['STARTS_WITH', '«Яндекс» / Директ', 'яндекс', true];
        yield 'end' => ['ENDS_WITH', 'Директ / Яндекс', 'яндекс', true];
        yield 'empty' => ['EMPTY', "\u{00A0}\n", null, true];
        yield 'not empty' => ['NOT_EMPTY', 'Директ', null, true];
    }

    #[DataProvider('normalizedPurposes')]
    public function testNormalizedPurposeOperators(string $operator, ?string $purpose, ?string $value, bool $expected): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Реклама', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY);
        $rule->setComparisonVersion(CashTransactionAutoRuleComparisonVersion::NORMALIZED);
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DESCRIPTION,
            operator: CashTransactionAutoRuleConditionOperator::from($operator),
            value: $value,
        ));
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->build();
        $transaction->setDescription($purpose);

        self::assertSame($expected, (new CashAutoRuleMatcher())->matches($rule, $transaction));
        self::assertSame($purpose, $transaction->getDescription());
    }

    public function testMissingCounterpartyDoesNotSatisfyNegativeText(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Услуги', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW);
        $rule->setComparisonVersion(CashTransactionAutoRuleComparisonVersion::NORMALIZED);
        $condition = new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::COUNTERPARTY_NAME,
            operator: CashTransactionAutoRuleConditionOperator::NONE_PHRASES,
            value: 'банк',
        );
        $rule->addCondition($condition);
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withDirection(CashDirection::OUTFLOW)->build();
        $matcher = new CashAutoRuleMatcher();

        self::assertFalse($matcher->matches($rule, $transaction));
        $condition->setOperator(CashTransactionAutoRuleConditionOperator::EMPTY);
        self::assertTrue($matcher->matches($rule, $transaction));
    }

    public function testSnapshotOrderDoesNotChangeWinnersOrFieldConflicts(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $first = new CashTransactionAutoRule('11111111-1111-4111-8111-111111111111', $company, 'First', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $second = new CashTransactionAutoRule('22222222-2222-4222-8222-222222222222', $company, 'Second', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $first->setProjectDirection(new ProjectDirection(Uuid::uuid4()->toString(), $company, 'First project'));
        $second->setProjectDirection(new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Second project'));
        $matcher = new CashAutoRuleMatcher();

        $forward = $matcher->match($transaction, [$first, $second]);
        $reverse = $matcher->match($transaction, [$second, $first]);

        self::assertEquals($forward, $reverse);
        self::assertSame($first, $forward->winners['cashflowCategory']);
        self::assertArrayNotHasKey('projectDirection', $forward->winners);
        self::assertSame([$first, $second], $forward->conflicts['projectDirection']);
        self::assertSame([$first, $second], $forward->conflictingRules);
        self::assertNull($transaction->getCashflowCategory());
        self::assertNull($transaction->getProjectDirection());
    }

    public function testSnapshotRejectsForeignRuleAndSkipsDeletedTransaction(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $foreignCompany = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $foreignCompany, 'Foreign', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY);
        $matcher = new CashAutoRuleMatcher();
        self::assertFalse($matcher->matches($rule, $transaction));
        self::assertSame([], $matcher->match($transaction, [$rule])->matchingRules);
        $rule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $company, 'Local', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY);
        $transaction->markDeleted(null);
        self::assertSame([], $matcher->match($transaction, [$rule])->matchingRules);
    }
}
