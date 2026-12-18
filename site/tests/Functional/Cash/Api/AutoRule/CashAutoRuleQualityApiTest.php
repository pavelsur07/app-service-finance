<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api\AutoRule;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/** Качество версии правила, качество компании и операции покрытия. */
final class CashAutoRuleQualityApiTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    private const RULE = '66666666-6666-6666-6666-6666666a6601';

    public function testRevisionQualityCountsTabsAndOperations(): void
    {
        $client = static::createClient();
        [$user, $company, $tx] = $this->fixtures();
        $this->login($client, $user, $company);
        $url = '/api/cash/auto-rules/'.self::RULE.'/quality/1/%s?from=2026-01-01&to=2026-01-31';

        $body = $this->getJson($client, sprintf($url, 'assigned'));

        self::assertSame(['id' => self::RULE, 'name' => 'Реклама', 'revision' => 1], $body['rule']);
        self::assertSame('assigned', $body['metric']['value']);
        self::assertSame(['from' => '2026-01-01', 'to' => '2026-01-31'], $body['period']);
        self::assertNull($body['period_note']);
        self::assertSame(['assigned', 'corrected', 'conflicts', 'confirmed', 'unknown', 'matched'], array_column($body['tabs'], 'value'));
        self::assertSame(['assigned' => 1, 'corrected' => 0, 'conflicts' => 0, 'confirmed' => 0, 'unknown' => 0, 'matched' => 1], array_column($body['tabs'], 'count', 'value'));
        // UUID в верхнем регистре: правило то же, счётчики не теряются (аудит хранит id строкой).
        $upper = $this->getJson($client, str_replace(self::RULE, strtoupper(self::RULE), sprintf($url, 'assigned')));
        self::assertSame(array_column($body['tabs'], 'count', 'value'), array_column($upper['tabs'], 'count', 'value'));
        self::assertSame([true, false, false, false, false, false], array_column($body['tabs'], 'current'));
        self::assertSame(0, $body['checked']);
        self::assertNull($body['verified_accuracy']);
        self::assertTrue($body['can_write']);
        self::assertSame(1, $body['operations']['total']);
        self::assertSame(['id' => (string) $tx->getId(), 'occurred_at' => '2026-01-04', 'description' => 'Оплата рекламы'], array_intersect_key($body['operations']['items'][0], ['id' => 1, 'occurred_at' => 1, 'description' => 1]));

        self::assertSame(0, $this->getJson($client, sprintf($url, 'corrected'))['operations']['total']);
        self::assertSame('Конфликты учитываются с 09.03.2026.', $this->getJson($client, sprintf($url, 'conflicts'))['period_note']);
        self::assertSame(['code' => 'not_found', 'message' => 'Не найдено.'], $this->error($client, sprintf(str_replace('/1/', '/2/', $url), 'assigned'), 404));
        self::assertSame(['code' => 'invalid_filter', 'message' => 'Начальная дата периода позже конечной.'], $this->error($client, '/api/cash/auto-rules/'.self::RULE.'/quality/1/assigned?from=2026-02-01&to=2026-01-01', 422));

        $otherOwner = UserBuilder::aUser()->withIndex(14011)->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(14011)->withOwner($otherOwner)->build();
        $otherCategory = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($otherCompany)->build();
        $otherRule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $otherCompany, 'Чужое', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $otherCategory);
        foreach ([$otherOwner, $otherCompany, $otherCategory, $otherRule] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->error($client, '/api/cash/auto-rules/'.$otherRule->getId().'/quality/1/assigned', 404);
    }

    public function testCompanyQualityAndCoverageOperations(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();
        $this->login($client, $user, $company);

        $body = $this->getJson($client, '/api/cash/auto-rules/quality?from=2026-01-01&to=2026-01-31');

        self::assertSame(['from' => '2026-01-01', 'to' => '2026-01-31'], $body['period']);
        self::assertCount(1, $body['coverage']);
        $row = $body['coverage'][0];
        self::assertSame(['RUB', 'OUTFLOW', 1], [$row['currency'], $row['direction'], $row['eligible']]);
        self::assertIsString($row['direction_label']);
        self::assertSame(['has_data', 'observed_since', 'observed', 'no_match', 'category_conflict'], array_keys($body['evaluation']));

        $operations = $this->getJson($client, '/api/cash/auto-rules/quality/operations/eligible?from=2026-01-01&to=2026-01-31&currency=RUB&direction=OUTFLOW');
        self::assertSame(['value' => 'eligible'], array_intersect_key($operations['metric'], ['value' => 1]));
        self::assertSame(['RUB', 'OUTFLOW'], [$operations['currency'], $operations['direction']]);
        self::assertSame(['Оплата рекламы'], array_column($operations['operations']['items'], 'description'));

        self::assertSame(['code' => 'invalid_filter', 'message' => 'Укажите валюту и направление из отчёта.'], $this->error($client, '/api/cash/auto-rules/quality/operations/eligible?from=2026-01-01&to=2026-01-31&currency=rub&direction=SIDEWAYS', 422));
        self::assertSame(['code' => 'invalid_filter', 'message' => 'Укажите дату в формате ГГГГ-ММ-ДД.'], $this->error($client, '/api/cash/auto-rules/quality?from=31.01.2026', 422));
    }

    public function testQualityRequiresFinanceRead(): void
    {
        $client = static::createClient();
        [, $company] = $this->fixtures();
        $this->login($client, $this->member($company, 14030, ''), $company);

        foreach ([
            '/api/cash/auto-rules/'.self::RULE.'/quality/1/assigned',
            '/api/cash/auto-rules/quality',
            '/api/cash/auto-rules/quality/operations/eligible?currency=RUB&direction=OUTFLOW',
        ] as $url) {
            self::assertSame('access_denied', $this->error($client, $url, 403)['code'], $url);
        }

        $this->login($client, $this->member($company, 14031, 'read'), $company);
        self::assertFalse($this->getJson($client, '/api/cash/auto-rules/'.self::RULE.'/quality/1/assigned')['can_write']);
    }

    /** @return array{0: User, 1: Company, 2: CashTransaction} */
    private function fixtures(): array
    {
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Маркетинг')->build();
        $rule = new CashTransactionAutoRule(self::RULE, $company, 'Реклама', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->build();
        $tx = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid7()->toString())->forCompany($company)->withMoneyAccount($account)
            ->withDirection(CashDirection::OUTFLOW)->withCurrency('RUB')->withOccurredAt(new \DateTimeImmutable('2026-01-04'))->build();
        $tx->setDescription('Оплата рекламы');
        foreach ([$user, $company, $category, $rule, $account, $tx] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->persist(new AuditLog((string) $company->getId(), CashTransaction::class, (string) $tx->getId(), AuditLogAction::UPDATE, [
            'autoRules' => ['cashflowCategory' => ['id' => self::RULE, 'revision' => 1]],
            'changes' => ['cashflowCategory' => ['before' => null, 'after' => 'маркетинг']],
        ], createdAt: new \DateTimeImmutable('2026-01-04')));
        $this->em()->flush();
        $this->em()->getConnection()->insert('cash_auto_rule_observation', ['company_id' => $company->getId(), 'started_at' => '2026-03-09 14:45:00']);

        return [$user, $company, $tx];
    }
}
