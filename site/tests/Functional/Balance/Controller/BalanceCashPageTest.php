<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Company\Security\AccessLevel;
use App\Tests\Support\Balance\BalanceCashApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/** Страница «Проводки ДДС»: остров, прежние ссылки и права; данные проверяют тесты `/api/balance/cash*`. */
final class BalanceCashPageTest extends WebTestCaseBase
{
    use BalanceCashApi;

    public function testRendersTheIslandForEveryFormerAddress(): void
    {
        [$client, $company] = $this->cashStarted(false);
        foreach (['', '?source='.Uuid::uuid7()->toString(), '?through=2026-08-31', '?mode=advanced&edit=category:in:x', '?tab=rules'] as $query) {
            $page = $client->request('GET', '/balance/cash'.$query);
            self::assertResponseIsSuccessful();
        }
        self::assertSelectorTextContains('[data-balance-root] h1', 'Проводки ДДС');
        $props = json_decode((string) $page->filter('[data-island="balance-cash"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['2026-08-01', 'RUB', 2, false], [$props['startDate'], $props['currency'], $props['digits'], $props['initialized']]);
        self::assertNotSame('', $props['csrfToken']);
        $state = $this->ok($client, 'GET', self::CASH)['state'];
        self::assertSame([$props['today'], $props['startDate'], $props['currency'], $props['initialized']], [$state['today'], $state['startDate'], $state['currency'], $state['initialized']]);
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT cash_settings FROM balance_books WHERE company_id=?', [$company->getId()]));
    }

    public function testRefusesWrongAddressFormerFormsAndPeopleWithoutManage(): void
    {
        [$client, $company] = $this->cashStarted();
        $client->request('GET', '/balance/cash?source=wrong');
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', '/balance/cash', ['action' => 'enable']);
        self::assertResponseStatusCodeSame(405);
        $this->loginGranted($client, $company, true, true);
        $client->request('GET', '/balance/cash');
        self::assertResponseStatusCodeSame(403);
        $this->loginMember($client, $company, AccessLevel::READ);
        $client->request('GET', '/balance/cash');
        self::assertResponseStatusCodeSame(403);
    }

    public function testWithoutBookLeadsToSetup(): void
    {
        $client = static::createClient();
        $this->login($client);
        $client->request('GET', '/balance/cash');
        self::assertResponseRedirects('/balance/setup');
    }

    public function testCashOperationCardLinksToItsReview(): void
    {
        [$client, $company] = $this->cashStarted();
        $payment = $this->payment($this->moneyAccount($company), '10', '2026-08-03', $this->category($company, 'Поставщики'));
        $client->request('GET', '/finance/cash-transactions/'.$payment->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/balance/cash?source='.$payment->getId().'"]');
    }
}
