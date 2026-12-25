<?php

declare(strict_types=1);

namespace App\Tests\Functional\Deals;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Deals\Enum\DealStatus;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Deals\DealBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Отказы сделок и ошибки их форм показываются по-русски.
 */
final class DealErrorsInRussianTest extends WebTestCaseBase
{
    #[DataProvider('refusedActions')]
    public function testRefusedActionExplainsReason(DealStatus $status, string $action, string $expected): void
    {
        $client = static::createClient();
        $dealId = $this->openCompanyWithDeal($client, 9531, $status);

        $client->request('POST', sprintf('/deals/%s/%s', $dealId, $action), ['_token' => $this->csrfToken($client, 'deal_'.$action.$dealId)]);

        self::assertResponseStatusCodeSame(409);
        self::assertSelectorTextContains('.alert-danger p', $expected);
    }

    /** @return iterable<string, array{DealStatus, string, string}> */
    public static function refusedActions(): iterable
    {
        yield 'повторное подтверждение' => [DealStatus::CONFIRMED, 'confirm', 'Сделка уже подтверждена.'];
        yield 'подтверждение отменённой' => [DealStatus::CANCELLED, 'confirm', 'Отменённую или закрытую сделку нельзя подтвердить.'];
        yield 'повторная отмена' => [DealStatus::CANCELLED, 'cancel', 'Сделка уже отменена или закрыта.'];
    }

    #[DataProvider('protectedActions')]
    public function testStaleTokenIsExplainedInRussian(string $path): void
    {
        $client = static::createClient();
        $dealId = $this->openCompanyWithDeal($client, 9535);

        $client->request('POST', sprintf('/deals/%s/%s', $dealId, $path), ['_token' => 'stale']);

        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('.alert-danger p', 'Страница устарела.');
    }

    /** @return iterable<string, array{string}> */
    public static function protectedActions(): iterable
    {
        yield 'подтверждение' => ['confirm'];
        yield 'отмена' => ['cancel'];
        yield 'удаление позиции' => ['items/00000000-0000-4000-8000-000000000000/remove'];
        yield 'удаление расхода' => ['charges/00000000-0000-4000-8000-000000000000/remove'];
    }

    public function testUnknownDealIsReportedInRussian(): void
    {
        $client = static::createClient();
        $this->openCompanyWithDeal($client, 9532);

        $client->request('GET', '/deals/00000000-0000-4000-8000-000000000000');

        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('.alert-danger p', 'Сделка не найдена.');
    }

    public function testItemFormErrorsAreInRussian(): void
    {
        $client = static::createClient();
        $dealId = $this->openCompanyWithDeal($client, 9533);

        $form = $client->request('GET', '/deals/'.$dealId)->selectButton('Добавить позицию')->form();
        $form['deal_item[name]'] = '';
        $form['deal_item[qty]'] = '-1';
        $form['deal_item[price]'] = 'abc';
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        $pane = $client->getCrawler()->filter('#deal-tab-items')->text();
        self::assertStringContainsString('Укажите наименование.', $pane);
        self::assertStringContainsString('Количество должно быть больше нуля.', $pane);
        self::assertStringContainsString('Введите число.', $pane);
        self::assertStringNotContainsString('This value', $pane);
        self::assertStringNotContainsString('Please', $pane);
    }

    public function testSidebarHasNoCreateDealLink(): void
    {
        $client = static::createClient();
        $this->openCompanyWithDeal($client, 9534);

        $crawler = $client->request('GET', '/deals/new');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a.dropdown-item[href="/deals/new"]'));
        self::assertSame('Реестр сделок', trim($crawler->filter('a.dropdown-item.active[href="/deals"]')->text()));
    }

    private function openCompanyWithDeal(KernelBrowser $client, int $index, DealStatus $status = DealStatus::DRAFT): string
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $deal = DealBuilder::aDeal()->forCompany($company)->withStatus($status)->build();
        foreach ([$owner, $company, $deal] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $owner, $company);

        return (string) $deal->getId();
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }
}
