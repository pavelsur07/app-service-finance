<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api\AutoRule;

use App\Cash\Application\AutoRule\ChangeCashMerchantAliasAction;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/** GET /api/cash/auto-rules/merchant-aliases: привязки продавцов, 25 на страницу. */
final class CashMerchantAliasListApiTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    private const URL = '/api/cash/auto-rules/merchant-aliases';

    public function testAliasesPagesMerchantOfTransactionAndCompanyScope(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $hosting = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Хостинг')->build();
        $reseller = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Реселлер')->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid7()->toString())->forCompany($company)->build();
        $transaction->setCardPayment(['merchant' => 'HOSTKEY', 'mcc' => '7372', 'terminalId' => null, 'kind' => 'PURCHASE']);
        $otherUser = UserBuilder::aUser()->withIndex(2)->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(2)->withOwner($otherUser)->build();
        $otherParty = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($otherCompany)->withName('Чужой')->build();
        $otherAccount = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($otherCompany)->build();
        $otherTransaction = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid7()->toString())->forCompany($otherCompany)->withMoneyAccount($otherAccount)->build();
        foreach ([$user, $company, $hosting, $reseller, $transaction->getMoneyAccount(), $transaction, $otherUser, $otherCompany, $otherParty, $otherAccount, $otherTransaction] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $link = self::getContainer()->get(ChangeCashMerchantAliasAction::class);
        $companyId = (string) $company->getId();
        $link($companyId, 'HOSTKEY', (string) $hosting->getId(), true);
        $link($companyId, 'Hostkey', (string) $reseller->getId(), true);
        for ($i = 0; $i < 25; ++$i) {
            $link($companyId, sprintf('Магазин %02d', $i), (string) $hosting->getId(), true);
        }
        $link((string) $otherCompany->getId(), 'ЧУЖОЙ ПРОДАВЕЦ', (string) $otherParty->getId(), true);
        $this->login($client, $user, $company);

        $body = $this->getJson($client, self::URL.'?transaction='.$transaction->getId());

        self::assertSame('HOSTKEY', $body['merchant']);
        self::assertTrue($body['can_write']);
        self::assertSame([27, 1, 25], [$body['total'], $body['page'], $body['limit']]);
        self::assertCount(25, $body['items']);
        $all = [...$body['items'], ...$this->getJson($client, self::URL.'?page=2')['items']];
        self::assertCount(27, $all);
        self::assertNotContains('ЧУЖОЙ ПРОДАВЕЦ', array_column($all, 'merchant'));
        $hostkey = array_values(array_filter($all, static fn (array $row): bool => 'hostkey' === mb_strtolower($row['merchant'])));
        self::assertCount(2, $hostkey);
        self::assertEqualsCanonicalizing(['Хостинг', 'Реселлер'], array_column($hostkey, 'counterparty_label'));
        self::assertSame([2, 2], array_column($hostkey, 'active_count'));
        self::assertSame([true, true], array_column($hostkey, 'ambiguous'));
        self::assertSame(['Неоднозначно', 'Неоднозначно'], array_column($hostkey, 'recognition'));
        $single = array_values(array_filter($all, static fn (array $row): bool => 'Магазин 00' === $row['merchant']))[0];
        self::assertSame(['active_count' => 1, 'recognition' => 'Одна действующая привязка', 'ambiguous' => false], array_intersect_key($single, ['active_count' => 1, 'recognition' => 1, 'ambiguous' => 1]));
        self::assertSame('', $this->getJson($client, self::URL)['merchant']);
        self::assertSame(2, $this->getJson($client, self::URL.'?page=99')['page']);

        self::assertSame(['code' => 'not_found', 'message' => 'Операция не найдена.'], $this->error($client, self::URL.'?transaction='.$otherTransaction->getId(), 404));
        self::assertSame(['code' => 'not_found', 'message' => 'Операция не найдена.'], $this->error($client, self::URL.'?transaction=bad', 404));

        $this->login($client, $this->member($company, 14050, ''), $company);
        self::assertSame('access_denied', $this->error($client, self::URL, 403)['code']);
        $this->login($client, $this->member($company, 14051, 'read'), $company);
        self::assertFalse($this->getJson($client, self::URL)['can_write']);
    }
}
