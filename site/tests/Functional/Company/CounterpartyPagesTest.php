<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Company\Security\AccessLevel;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Support\Finance\FinanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/** Страницы-оболочки острова `counterparties`. */
final class CounterpartyPagesTest extends WebTestCaseBase
{
    use FinanceApi;

    public function testPagesMountTheIslandByAccess(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $own = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->build();
        $foreign = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($this->newCompany())->build();
        $this->em()->persist($own);
        $this->em()->persist($foreign);
        $this->em()->flush();
        $edit = '/counterparties/'.$own->getId().'/edit';
        $pages = ['/counterparties/' => 'index', '/counterparties/new' => 'new', $edit => 'edit', '/counterparties/display-names/normalize' => 'normalize'];

        foreach ($pages as $url => $page) {
            self::assertSame([$page, true, 'edit' === $page ? $own->getId() : null], $this->island($client->request('GET', $url)), $url);
        }
        $client->request('GET', '/counterparties/'.$foreign->getId().'/edit');
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', '/counterparties/new');
        self::assertResponseStatusCodeSame(405);

        $this->loginMember($client, $company, AccessLevel::READ);
        foreach (['/counterparties/', '/counterparties/new', $edit] as $url) {
            self::assertFalse($this->island($client->request('GET', $url))[1], $url);
        }
        $client->request('GET', '/counterparties/display-names/normalize');
        self::assertResponseStatusCodeSame(403);

        $this->loginMember($client, $company, AccessLevel::NONE);
        foreach (array_keys($pages) as $url) {
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    /** @return array{?string, bool, ?string} */
    private function island(\Symfony\Component\DomCrawler\Crawler $crawler): array
    {
        self::assertResponseIsSuccessful();
        $island = $crawler->filter('[data-island="counterparties"]');
        $props = json_decode((string) $island->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);

        return [$island->attr('data-page'), $props['canWrite'], $props['id']];
    }
}
