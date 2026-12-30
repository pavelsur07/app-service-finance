<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Facade\CashFacade;
use App\Tests\Support\Cash\ControlStatement;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** «Разнести операции» — shell React-острова `cash-assignment`. */
final class CashAssignmentPageTest extends WebTestCaseBase
{
    public function testPagePassesOnlyAssignableCategoriesOfOwnCompany(): void
    {
        $client = static::createClient();
        $own = $this->statement(9401);
        $foreign = $this->statement(9402);
        $own->categories['rent']->setStatus(CashflowCategoryStatus::DISABLED);
        $unallocated = new CashflowCategory(Uuid::uuid4()->toString(), $own->company);
        $unallocated->setName('Не распределено')->setSystemCode(CashflowCategory::SYSTEM_UNALLOCATED);
        $this->em()->persist($unallocated);
        $this->em()->flush();
        $this->login($client, $own);

        $props = $this->props($client, '/finance/cash-transactions/assign');

        self::assertSame($own->company->getId(), $props['companyId']);
        self::assertTrue($props['canWrite']);
        self::assertNotSame('', $props['csrfToken']);
        self::assertSame([], $props['recentCategoryIds']);
        self::assertSame([(string) $own->account->getId()], array_column($props['accounts'], 'id'));
        self::assertEqualsCanonicalizing(
            array_map(static fn (string $code): string => (string) $own->categories[$code]->getId(), ['ozon', 'ads', 'bank', 'cloud', 'interest']),
            array_column($props['categories'], 'id'),
        );
        self::assertNotContains((string) $foreign->categories['ads']->getId(), array_column($props['categories'], 'id'));
    }

    public function testImportLogListsOnlyOwnImports(): void
    {
        $client = static::createClient();
        $own = $this->statement(9404);
        $foreign = $this->statement(9405);
        $own->import();
        $foreign->import();
        $this->login($client, $own);

        $client->request('GET', '/api/cash/import/logs');

        self::assertResponseIsSuccessful();
        $logs = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($logs);
        self::assertSame([$own->importId], array_column($logs['items'], 'id'));
    }

    public function testRecentCategoriesComeFromOwnConfirmedBatches(): void
    {
        $client = static::createClient();
        $own = $this->statement(9403);
        $own->import();
        $this->login($client, $own);
        $props = $this->props($client, '/finance/cash-transactions/assign');
        $category = (string) $own->categories['ads']->getId();
        $server = ['HTTP_X_CSRF_TOKEN' => $props['csrfToken']];

        $client->jsonRequest('POST', '/api/cash/assignment-batches', ['category_id' => $category, 'ids' => [$own->id('03')]], $server);
        self::assertResponseIsSuccessful();
        $plan = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($plan);
        self::assertSame([], $this->props($client, '/finance/cash-transactions/assign')['recentCategoryIds'], 'Неподтверждённый план — не назначение.');

        $client->jsonRequest('POST', '/api/cash/assignment-batches/'.$plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => [$own->id('03')]], $server);
        self::assertResponseIsSuccessful();
        self::assertSame([$category], $this->props($client, '/finance/cash-transactions/assign')['recentCategoryIds']);
    }

    /** @return array<string, mixed> */
    private function props(KernelBrowser $client, string $url): array
    {
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#sidebar-menu.d-lg-flex #navbar-money.show a.active[href="/finance/cash-transactions/"]'));
        $props = json_decode((string) $crawler->filter('[data-island="cash-assignment"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($props);

        return $props;
    }

    private function statement(int $index): ControlStatement
    {
        return ControlStatement::seed($this->em(), static::getContainer()->get(CashFacade::class), $index);
    }

    private function login(KernelBrowser $client, ControlStatement $statement): void
    {
        $client->loginUser($statement->owner);
        $this->setClientSessionValue($client, 'active_company_id', $statement->company->getId());
    }
}
