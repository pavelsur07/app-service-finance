<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api\AutoRule;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Infrastructure\Query\CashRuleCandidateDismissals;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/** GET /api/cash/auto-rules/candidates: четыре блока кандидатов, отклонённые убраны. */
final class CashAutoRuleCandidatesApiTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    private const URL = '/api/cash/auto-rules/candidates';

    public function testStrictCandidatesAreCompanyScopedAndDismissedOnesHidden(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)->withCompany($company)->withName('Комиссия банку')->build();
        $otherUser = UserBuilder::aUser()->withIndex(2)->asCompanyOwner()->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(2)->withOwner($otherUser)->build();
        $otherCategory = CashflowCategoryBuilder::aCashflowCategory()->withIndex(3)->withCompany($otherCompany)->withName('Чужая статья')->build();
        foreach ([$user, $company, $category, $otherUser, $otherCompany, $otherCategory] as $entity) {
            $this->em()->persist($entity);
        }
        $today = new \DateTimeImmutable('today');
        foreach ([[$company, $category, $user, 'Основной счёт'], [$company, $category, $user, 'Второй счёт'], [$otherCompany, $otherCategory, $otherUser, 'Чужой счёт']] as $i => [$owner, $target, $actor, $name]) {
            $account = MoneyAccountBuilder::aMoneyAccount()->withId(sprintf('33333333-3333-3333-3333-%012d', $i + 1))->withName($name)->forCompany($owner)->build();
            $this->em()->persist($account);
            for ($day = 0; $day < 5; ++$day) {
                $tx = CashTransactionBuilder::aCashTransaction()->forCompany($owner)->withMoneyAccount($account)->withCashflowCategory($target)->build();
                $tx->setOccurredAt($today->modify(sprintf('-%d days', $day)))->setImportSource('bank');
                $this->em()->persist($tx);
                $this->em()->persist(new AuditLog((string) $owner->getId(), CashTransaction::class, (string) $tx->getId(), AuditLogAction::UPDATE, [
                    'cashflowCategory' => [null, $target->getId()],
                ], $actor->getId(), new \DateTimeImmutable('-2 hours')));
            }
        }
        $this->em()->flush();
        $this->login($client, $user, $company);

        $body = $this->getJson($client, self::URL);

        self::assertSame(['can_write', 'strict', 'verified', 'phrase', 'ai'], array_keys($body));
        self::assertTrue($body['can_write']);
        $strict = $body['strict'];
        // Кандидаты по счёту, валюте, источнику и т.д. — только своей компании.
        $byLabel = array_column($strict['items'], null, 'value_label');
        self::assertArrayHasKey('Второй счёт', $byLabel);
        $account = $byLabel['Основной счёт'];
        self::assertSame(['Комиссия банку'], array_values(array_unique(array_column($strict['items'], 'category_name'))));
        self::assertSame([5, 5], [$account['sample_count'], $account['distinct_date_count']]);
        self::assertSame('Счёт', $account['field_label']);
        self::assertCount(5, $account['examples']);
        self::assertSame(['id', 'date'], array_keys($account['examples'][0]));
        self::assertFalse($strict['truncated']);
        self::assertSame($today->format('Y-m-d'), $strict['date_to']);
        self::assertSame(['limit', 'truncated', 'max_candidates', 'items'], array_keys($body['verified']));
        self::assertSame(['available', 'notice', 'refinement', 'targets', 'searches', 'review'], array_keys($body['phrase']));
        self::assertNull($body['phrase']['review']);
        self::assertNull($body['phrase']['refinement']);
        self::assertSame(['min_confirmed', 'truncated', 'items'], array_keys($body['ai']));
        self::assertStringNotContainsString('Чужой счёт', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('Чужая статья', (string) $client->getResponse()->getContent());

        $dismissed = $account;
        self::getContainer()->get(CashRuleCandidateDismissals::class)->dismiss((string) $company->getId(), $dismissed['key'], (string) $user->getId());
        $after = $this->getJson($client, self::URL);
        self::assertNotContains($dismissed['key'], array_column($after['strict']['items'], 'key'));
        self::assertCount(\count($strict['items']) - 1, $after['strict']['items']);
    }

    public function testUnknownSearchOrRuleIsNotFoundAndReadNeedsFinanceAccess(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();
        $this->login($client, $user, $company);

        self::assertSame(['code' => 'not_found', 'message' => 'Не найдено.'], $this->error($client, self::URL.'?search='.Uuid::uuid7()->toString(), 404));
        self::assertSame(['code' => 'not_found', 'message' => 'Не найдено.'], $this->error($client, self::URL.'?search=not-a-uuid', 404));
        self::assertSame(['code' => 'not_found', 'message' => 'Не найдено.'], $this->error($client, self::URL.'?rule='.Uuid::uuid4()->toString(), 404));

        $this->login($client, $this->member($company, 14040, ''), $company);
        self::assertSame('access_denied', $this->error($client, self::URL, 403)['code']);
        $this->login($client, $this->member($company, 14041, 'read'), $company);
        self::assertFalse($this->getJson($client, self::URL)['can_write']);
    }
}
