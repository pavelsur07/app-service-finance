<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Security\AccessLevel;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Finance\FinanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

/** Оболочки острова «Категории ОПиУ»: страница, параметры адреса, права. */
final class PLCategoryPagesTest extends WebTestCaseBase
{
    use FinanceApi;

    /** @param array<string, string> $expected */
    #[DataProvider('pages')]
    public function testShellPassesAddressToIsland(string $url, string $page, array $expected): void
    {
        $client = static::createClient();
        $company = $this->login($client);

        $island = $client->request('GET', $url)->filter('[data-island="pl-categories"]');
        self::assertResponseIsSuccessful();
        self::assertSame($page, $island->attr('data-page'));
        $props = json_decode((string) $island->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertNotEmpty($props['csrfToken']);
        unset($props['csrfToken']);
        $all = $expected + ['companyId' => $company->getId(), 'id' => null, 'parent' => '', 'source' => '', 'sourceCompanyId' => '', 'canWrite' => true];
        ksort($all);
        ksort($props);
        self::assertSame($all, $props);
    }

    /** @return iterable<string, array{string, string, array<string, string>}> */
    public static function pages(): iterable
    {
        yield 'list' => ['/pl-categories/', 'index', []];
        yield 'new' => ['/pl-categories/new', 'new', []];
        yield 'child' => ['/pl-categories/new?parent="><script>', 'new', ['parent' => '"><script>']];
        yield 'import' => ['/pl-categories/import', 'import', []];
        yield 'template' => ['/pl-categories/import?source=template', 'import', ['source' => 'template']];
        yield 'company' => ['/pl-categories/import?sourceCompanyId=abc', 'import', ['sourceCompanyId' => 'abc']];
        yield 'mapping' => ['/pl-categories/import/template-mapping', 'template-mapping', []];
    }

    public function testEditPageOpensOnlyOwnCategory(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $own = PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid7()->toString())->forCompany($company)->build();
        $foreign = PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid7()->toString())->forCompany($this->newCompany())->build();
        $this->em()->persist($own);
        $this->em()->persist($foreign);
        $this->em()->flush();

        $crawler = $client->request('GET', '/pl-categories/'.$own->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString((string) $own->getId(), (string) $crawler->filter('[data-page="edit"]')->attr('data-props'));
        foreach ([$foreign->getId(), Uuid::uuid7()->toString(), 'garbage'] as $id) {
            $client->request('GET', '/pl-categories/'.$id.'/edit');
            self::assertResponseStatusCodeSame(404);
        }

        $this->loginMember($client, $company, AccessLevel::READ);
        $crawler = $client->request('GET', '/pl-categories/'.$own->getId().'/edit');
        self::assertStringContainsString('"canWrite":false', (string) $crawler->filter('[data-page="edit"]')->attr('data-props'));
    }
}
