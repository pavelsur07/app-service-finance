<?php

declare(strict_types=1);

namespace App\Tests\Functional\Deals;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Company\Facade\CompanyModules;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Deals\Entity\Deal;
use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealStatus;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Deals\DealBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * GET /api/deals: страница реестра сделок для React-острова.
 */
final class DealListApiTest extends WebTestCaseBase
{
    private const URL = '/api/deals';

    public function testRowCarriesReadyValuesAndForeignDealsAreHidden(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9501);
        [, $foreign] = $this->seedCompany(9502);
        $deal = $this->deal($company, 1, '2026-11-05', DealStatus::CONFIRMED, DealChannel::WHOLESALE, 'Поставка');
        $deal->setTotalAmount('1000.10');
        $deal->setTotalDirectCost('1200.35');
        $this->deal($foreign, 2, '2026-11-06');
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $body = $this->getJson($client, self::URL);

        self::assertSame([
            'items' => [[
                'id' => $deal->getId(),
                'number' => 'DEAL-1',
                'title' => 'Поставка',
                'recognized_at' => '2026-11-05',
                'channel' => 'wholesale',
                'status' => 'confirmed',
                'total_amount' => '1000.10',
                'total_direct_cost' => '1200.35',
                'margin' => '-200.25', 'type' => 'sale', 'itemCount' => 0, 'counterparty' => null,
            ]],
            'total' => 1,
            'page' => 1,
            'limit' => 20, 'totals' => ['amount' => '1000.10', 'directCost' => '1200.35', 'margin' => '-200.25'], 'statusCounts' => ['draft' => 0, 'confirmed' => 1, 'cancelled' => 0],
        ], $body);
    }

    public function testSearchAndTotals(): void
    {
        $client = static::createClient();
        [$owner,$company] = $this->seedCompany(9501);
        foreach ([DealStatus::DRAFT, DealStatus::CONFIRMED, DealStatus::CANCELLED] as $i => $status) {
            $this->deal($company, $i + 1, '2026-11-05', $status, DealChannel::SHOP, 'Ёлка')->setTotalAmount((string) ($i + 1));
        }
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $body = $this->getJson($client, self::URL.'?'.http_build_query(['q' => 'елк', 'sort' => 'margin', 'dir' => 'asc', 'limit' => 1]));
        self::assertSame('DEAL-1', $body['items'][0]['number']);
        self::assertSame('3.00', $body['totals']['amount']);
        self::assertSame(1, $this->getJson($client, self::URL.'?q=deal-2')['total']);
        self::assertSame(1, $this->getJson($client, self::URL.'?status=draft')['statusCounts']['confirmed']);
    }

    public function testPartySearchAndAmountOrderUseConstantQueryCount(): void
    {
        $client = static::createClient();
        [$owner,$company] = $this->seedCompany(9501);
        for ($i = 1; $i <= 5; ++$i) {
            $party = \App\Tests\Builders\Company\CounterpartyBuilder::aCounterparty()->withIndex(9501 + $i)->withId(\Ramsey\Uuid\Uuid::uuid7()->toString())->withCompany($company)->withName('Берёзка '.$i)->build();
            $this->em()->persist($party);
            $deal = $this->deal($company, $i, '2026-11-05');
            $deal->setCounterparty($party);
            $deal->setTotalAmount((string) $i);
        }
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $measure = function (int $limit) use ($client): int {
            $client->enableProfiler();
            $data = $this->getJson($client, self::URL.'?'.http_build_query(['q' => 'березка', 'limit' => $limit, 'sort' => 'amount', 'dir' => 'desc']));
            self::assertCount($limit, $data['items']);
            self::assertSame('Берёзка 5', $data['items'][0]['counterparty']['name']);
            $profile = $client->getProfile();
            self::assertInstanceOf(\Symfony\Component\HttpKernel\Profiler\Profile::class, $profile);
            $collector = $profile->getCollector('db');
            self::assertInstanceOf(\Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector::class, $collector);

            return $collector->getQueryCount();
        };
        self::assertLessThanOrEqual($measure(1), $measure(5));
    }

    public function testFiltersAreCombinedAndBoundariesAreInclusive(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9503);
        $this->deal($company, 6, '2026-10-31');
        $this->deal($company, 1, '2026-11-01');
        $this->deal($company, 2, '2026-11-30');
        $this->deal($company, 3, '2026-12-01');
        $this->deal($company, 4, '2026-11-15', DealStatus::CONFIRMED);
        $this->deal($company, 5, '2026-11-15', DealStatus::DRAFT, DealChannel::RETAIL);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $body = $this->getJson($client, self::URL.'?dateFrom=2026-11-01&dateTo=2026-11-30&status=draft&channel=shop');
        self::assertSame(['DEAL-2', 'DEAL-1'], array_column($body['items'], 'number'));

        // Пустые значения — «без фильтра», как после отправки прежней формы.
        $body = $this->getJson($client, self::URL.'?dateFrom=&dateTo=&status=&channel=');
        self::assertSame(6, $body['total']);
    }

    public function testPagesDoNotOverlapAndPageBeyondEndIsEmpty(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9504);
        // Дата и время создания одинаковы: порядок между страницами держит id.
        for ($i = 1; $i <= 21; ++$i) {
            $this->deal($company, $i, '2026-11-05');
        }
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $first = $this->getJson($client, self::URL);
        $second = $this->getJson($client, self::URL.'?page=2');
        $beyond = $this->getJson($client, self::URL.'?page=9');

        self::assertCount(20, $first['items']);
        self::assertCount(1, $second['items']);
        self::assertCount(21, array_unique([...array_column($first['items'], 'id'), ...array_column($second['items'], 'id')]));
        self::assertSame([], $beyond['items']);
        self::assertSame(21, $beyond['total']);
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidQueryIsRejectedWithFieldName(string $query, string $field): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9505);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->request('GET', self::URL.'?'.$query);

        self::assertResponseStatusCodeSame(422);
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('validation_failed', $body['error']['code']);
        self::assertArrayHasKey($field, $body['error']['fields']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidQueries(): iterable
    {
        yield 'дата' => ['dateFrom=2026-13-40', 'dateFrom'];
        yield 'статус' => ['status=unknown', 'status'];
        yield 'канал' => ['channel=unknown', 'channel'];
        yield 'страница' => ['page=0', 'page'];
        yield 'страница за пределом int в смещении' => ['page=1000000000000000000', 'page'];
        yield 'размер страницы' => ['limit=201', 'limit'];
    }

    public function testDisabledModuleIsDenied(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9506);
        $this->em()->flush();
        static::getContainer()->get(CompanyModules::class)->replace((string) $company->getId(), ['deals'], (string) $owner->getId());
        $this->login($client, $owner, $company);

        $client->request('GET', self::URL);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('access_denied', json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['error']['code']);
    }

    public function testReadOnlyMemberSeesListWithoutCreateButton(): void
    {
        $client = static::createClient();
        [, $company] = $this->seedCompany(9508);
        $member = UserBuilder::aUser()->withIndex(9509)->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole('77777777-7777-4777-8777-777777779508', 'Чтение сделок', [Module::DEALS->value => AccessLevel::READ->value], $company);
        $this->em()->persist($member);
        $this->em()->persist($role);
        $this->em()->persist(CompanyMemberBuilder::aMember()
            ->withCompany($company)
            ->withUser($member)
            ->withRole(CompanyMember::ROLE_OPERATOR)
            ->withStatus(CompanyMember::STATUS_ACTIVE)
            ->withAccessRole($role)
            ->build());
        $this->em()->flush();
        $this->login($client, $member, $company);

        self::assertSame(0, $this->getJson($client, self::URL)['total']);
        $props = $client->request('GET', '/deals')->filter('[data-island="deals-list"]')->attr('data-props');
        self::assertFalse(json_decode((string) $props, true, 512, \JSON_THROW_ON_ERROR)['canWrite']);
    }

    public function testPageIsIslandShellWithOptions(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9507);
        $this->deal($company, 1, '2026-11-05');
        $this->em()->flush();
        $this->login($client, $owner, $company);

        // Неверный фильтр в адресе показывает остров (422 API и «Сбросить фильтры»), страница открывается.
        $crawler = $client->request('GET', '/deals?status=unknown');

        self::assertResponseIsSuccessful();
        $island = $crawler->filter('[data-island="deals-list"]');
        self::assertCount(1, $island);
        self::assertStringNotContainsString('DEAL-1', (string) $client->getResponse()->getContent(), 'Список рисует остров, не Twig.');
        $props = json_decode((string) $island->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertTrue($props['canWrite']);
        self::assertSame(array_column(DealStatus::cases(), 'value'), array_column($props['statuses'], 'id'));
        self::assertSame(['id' => 'draft', 'label' => 'Черновик'], $props['statuses'][0]);
        self::assertSame(array_column(DealChannel::cases(), 'value'), array_column($props['channels'], 'id'));
        self::assertSame(['id' => 'shop', 'label' => 'Магазин'], $props['channels'][0]);
    }

    /** @return array{0: User, 1: Company} */
    private function seedCompany(int $index): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);

        return [$owner, $company];
    }

    private function deal(
        Company $company,
        int $number,
        string $date,
        DealStatus $status = DealStatus::DRAFT,
        DealChannel $channel = DealChannel::SHOP,
        ?string $title = null,
    ): Deal {
        $deal = DealBuilder::aDeal()
            ->withId(sprintf('4950%04d-0000-4000-8000-000000000001', $number))
            ->forCompany($company)
            ->withNumber('DEAL-'.$number)
            ->withRecognizedAt(new \DateTimeImmutable($date))
            ->withStatus($status)
            ->withChannel($channel)
            ->withTitle($title)
            ->build();
        $this->em()->persist($deal);

        return $deal;
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }

    /** @return array<string, mixed> */
    private function getJson(KernelBrowser $client, string $url): array
    {
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
