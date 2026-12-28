<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplaceEconomics;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Company\Security\SystemCompanyRoles;
use App\Marketplace\Enum\MarketplaceType;
use App\MarketplaceEconomics\Application\Action\RefreshEconomicsDayAction;
use App\MarketplaceEconomics\Infrastructure\Http\SelfBuyoutApiCsrfListener;
use App\MarketplaceOperations\Application\DTO\DayOperations;
use App\MarketplaceOperations\Application\DTO\OperationInput;
use App\MarketplaceOperations\Enum\OperationKind;
use App\MarketplaceOperations\Facade\MarketplaceOperationsFacadeInterface;
use App\Shared\Domain\ValueObject\Money;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\DBAL\Connection;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class SelfBuyoutApiTest extends WebTestCaseBase
{
    private const URL = '/api/marketplace-economics/self-buyouts';
    private const PERIOD = ['from' => '2026-11-01', 'to' => '2026-11-30'];

    public function testSaveListDeleteRequireCsrfAndStayInCompany(): void
    {
        $client = static::createClient();
        [$company, $listingId] = $this->login($client);
        $foreign = $this->foreignCompany();
        $foreignListing = $this->listing($foreign, 'FOREIGN', 'ART-F');
        $foreignMark = Uuid::uuid7()->toString();
        $this->db()->insert('me_self_buyout', ['id' => $foreignMark, 'company_id' => $foreign->getId(), 'listing_id' => $foreignListing, 'buyout_date' => '2026-11-10',
            'quantity' => 1, 'agent_fee_minor' => 0, 'goods_returned' => 'true', 'updated_at' => '2026-11-11 10:00:00']);
        // день витрины уже посчитан и перенёс одну штуку
        $this->db()->insert('me_day', ['company_id' => $company->getId(), 'channel' => 'ozon', 'connection_ref' => 'cabinet-1', 'operation_date' => '2026-11-10',
            'rules_version' => RefreshEconomicsDayAction::RULES_VERSION, 'canon_minor' => 0, 'unallocated_minor' => 0, 'cost_price_minor' => 0, 'without_cost_price' => 0,
            'line_count' => 0, 'currency' => 'RUB', 'refreshed_at' => '2026-11-14 10:00:00']);
        $this->db()->insert('me_day_line', ['id' => Uuid::uuid7()->toString(), 'company_id' => $company->getId(), 'channel' => 'ozon', 'connection_ref' => 'cabinet-1',
            'operation_date' => '2026-11-10', 'listing_id' => $listingId, 'measure' => 'self_buyout', 'level' => 'external', 'amount_minor' => -10000, 'quantity' => 1,
            'allocation_key' => 'self_buyout']);
        $item = ['listing_id' => $listingId, 'date' => '2026-11-10', 'quantity' => 2, 'agent_fee' => '150.50'];

        $client->jsonRequest('POST', self::URL, ['items' => [$item]]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('invalid_csrf', $this->json($client)['error']['code']);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SelfBuyoutApiCsrfListener::TOKEN_ID)];
        $client->jsonRequest('POST', self::URL, ['items' => [$item]], $headers);
        self::assertResponseIsSuccessful();
        self::assertSame(['saved' => 1], $this->json($client));

        $list = $this->list($client);
        self::assertSame(1, $list['total']);
        $mark = $list['items'][0];
        self::assertSame(['2026-11-10', 2, 1, '150.50', true, true, true, 'SB-1', 'ART-1'],
            [$mark['date'], $mark['quantity'], $mark['matched_quantity'], $mark['agent_fee'], $mark['goods_returned'], $mark['pending'], $mark['day_counted'], $mark['listing']['sku'], $mark['listing']['supplier_sku']]);

        $client->jsonRequest('POST', self::URL, ['items' => [['listing_id' => $foreignListing] + $item]], $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_self_buyout', $this->json($client)['error']['code']);
        $client->jsonRequest('POST', self::URL, ['items' => [['quantity' => 0] + $item]], $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation_failed', $this->json($client)['error']['code']);
        foreach ([[null], ['x']] as $items) {
            $client->jsonRequest('POST', self::URL, ['items' => $items], $headers);
            self::assertResponseStatusCodeSame(422, 'элемент пакета не объект — 422, а не 500');
        }
        $client->jsonRequest('POST', self::URL, ['items' => [['agent_fee' => '100000000'] + $item]], $headers);
        self::assertResponseStatusCodeSame(422, 'вознаграждение больше 99 999 999,99 ₽');
        $client->request('GET', self::URL, ['from' => '2026-11-30', 'to' => '2026-11-01']);
        self::assertResponseStatusCodeSame(422);

        $client->request('DELETE', self::URL.'/'.$foreignMark, [], [], $headers);
        self::assertResponseStatusCodeSame(404);
        $client->request('DELETE', self::URL.'/'.str_repeat('-', 36), [], [], $headers);
        self::assertResponseStatusCodeSame(404, 'не UUID — не найдено, а не 500');
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM me_self_buyout WHERE id = ?', [$foreignMark]));
        $client->request('DELETE', self::URL.'/'.$mark['id']);
        self::assertResponseStatusCodeSame(403);
        $client->request('DELETE', self::URL.'/'.$mark['id'], [], [], $headers);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->list($client)['total']);
    }

    public function testListShowsReturnedCostPriceAndItsTotalMatchesReport(): void
    {
        $client = static::createClient();
        [$company, $listingId] = $this->login($client);
        $withoutCost = $this->listing($company, 'SB-2', 'ART-2');
        $this->db()->insert('me_day', ['company_id' => $company->getId(), 'channel' => 'ozon', 'connection_ref' => 'cabinet-1', 'operation_date' => '2026-11-10',
            'rules_version' => RefreshEconomicsDayAction::RULES_VERSION, 'canon_minor' => 350000, 'unallocated_minor' => 0, 'cost_price_minor' => -90000, 'without_cost_price' => 1,
            'line_count' => 9, 'currency' => 'RUB', 'refreshed_at' => '2026-11-14 10:00:00']);
        foreach ([
            [$listingId, 'sale', 'revenue', 300000, 3, null], [$listingId, 'cost_price', 'cost_price', -90000, 3, null], [$listingId, 'cost_price_return', 'cost_price', 30000, 1, null],
            [$listingId, 'sale', 'revenue', -200000, -2, 'self_buyout'], [$listingId, 'cost_price', 'cost_price', 60000, -2, 'self_buyout'], [$listingId, 'self_buyout', 'external', -200000, 2, 'self_buyout'],
            [$withoutCost, 'sale', 'revenue', 50000, 1, null], [$withoutCost, 'sale', 'revenue', -50000, -1, 'self_buyout'], [$withoutCost, 'self_buyout', 'external', -50000, 1, 'self_buyout'],
        ] as [$listing, $measure, $level, $amount, $qty, $key]) {
            $this->db()->insert('me_day_line', ['id' => Uuid::uuid7()->toString(), 'company_id' => $company->getId(), 'channel' => 'ozon', 'connection_ref' => 'cabinet-1',
                'operation_date' => '2026-11-10', 'listing_id' => $listing, 'measure' => $measure, 'level' => $level, 'amount_minor' => $amount, 'quantity' => $qty, 'allocation_key' => $key]);
        }
        foreach ([[$listingId, 2, '2026-11-10'], [$withoutCost, 1, '2026-11-10'], [$listingId, 1, '2026-11-09']] as [$listing, $qty, $date]) {
            $this->db()->insert('me_self_buyout', ['id' => Uuid::uuid7()->toString(), 'company_id' => $company->getId(), 'listing_id' => $listing, 'buyout_date' => $date,
                'quantity' => $qty, 'agent_fee_minor' => 0, 'goods_returned' => 'true', 'updated_at' => '2026-11-11 10:00:00']);
        }

        $page = $this->list($client);
        $rows = [];
        foreach ($page['items'] as $row) {
            $rows[$row['date'].'|'.$row['listing_id']] = [$row['revenue'], $row['cost_price_unit'], $row['cost_price_return'], $row['cost_price_missing']];
        }
        self::assertSame(['2000.00', '300.00', '600.00', false], $rows['2026-11-10|'.$listingId]);
        self::assertSame(['500.00', null, null, true], $rows['2026-11-10|'.$withoutCost], 'себестоимость не задана — признак, а не ноль');
        self::assertSame([null, null, null, false], $rows['2026-11-09|'.$listingId], 'день не посчитан — показывать нечего');
        $totals = ['quantity' => 3, 'revenue' => '2500.00', 'cost_price_return' => '600.00', 'without_cost_price' => 1, 'pending' => false];
        self::assertSame($totals, $page['totals']);
        $client->request('GET', self::URL, self::PERIOD + ['limit' => 1, 'page' => 2]);
        $second = $this->json($client);
        self::assertSame($totals, $second['totals'], 'итог — за период, а не за страницу');

        // отметка на другой странице или удалена — о пересчёте всё равно предупреждаем
        $this->db()->executeStatement("UPDATE me_day SET rules_version = 'stale' WHERE company_id = ?", [$company->getId()]);
        $client->request('GET', self::URL, self::PERIOD + ['limit' => 1, 'page' => 3]);
        $last = $this->json($client);
        self::assertSame([[['2026-11-09', false]], true], [array_map(static fn (array $row): array => [$row['date'], $row['pending']], $last['items']), $last['totals']['pending']]);
        $this->db()->executeStatement('DELETE FROM me_self_buyout WHERE company_id = ?', [$company->getId()]);
        $client->request('GET', self::URL, self::PERIOD);
        $empty = $this->json($client);
        self::assertSame([[], true], [$empty['items'], $empty['totals']['pending']]);
        $this->db()->executeStatement('UPDATE me_day SET rules_version = ? WHERE company_id = ?', [RefreshEconomicsDayAction::RULES_VERSION, $company->getId()]);

        // сверка: вкладка и «Экономика SKU» за тот же период
        $client->request('GET', '/api/marketplace-economics/sku', self::PERIOD + ['self_buyouts' => '1']);
        self::assertResponseIsSuccessful();
        $report = $this->json($client)['total'];
        self::assertSame(['-900.00', '300.00', $page['totals']['cost_price_return'], '0.00'],
            [$report['cost_price_sold'], $report['cost_price_returns'], $report['cost_price_self_buyout'], $report['cost_price']]);
        self::assertSame(90, $report['cost_price_sold_pct']);
        $client->request('GET', '/api/marketplace-economics/sku', self::PERIOD + ['self_buyouts' => '0']);
        $report = $this->json($client)['total'];
        self::assertSame(['-900.00', '300.00', '0.00', '-600.00'],
            [$report['cost_price_sold'], $report['cost_price_returns'], $report['cost_price_self_buyout'], $report['cost_price']], 'как в отчёте МП — без возврата за самовыкупы');
        self::assertSame(25.71, $report['cost_price_sold_pct']);
        $crawler = $client->request('GET', '/marketplace/economics/dynamics', self::PERIOD + ['step' => 'month']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Возврат себестоимости: самовыкупы, ₽', $crawler->filter('thead')->text());
        self::assertMatchesRegularExpression('/600,00/u', $crawler->filter('tr.me-totals')->text());

        $client->request('GET', '/marketplace/economics/dynamics', self::PERIOD + ['step' => 'month', 'format' => 'xlsx']);
        self::assertResponseIsSuccessful();
        $path = (string) tempnam(sys_get_temp_dir(), 'sb-dyn-');
        file_put_contents($path, (string) $client->getInternalResponse()->getContent());
        $reader = new \OpenSpout\Reader\XLSX\Reader();
        $reader->open($path);
        $xlsx = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $xlsx[] = $row->toArray();
            }
        }
        $reader->close();
        self::assertContains(['Себестоимость продаж, ₽', 'Возврат себестоимости: возвраты, ₽', 'Возврат себестоимости: самовыкупы, ₽'], array_map(static fn (array $row): array => \array_slice($row, -3), $xlsx));
        self::assertEquals([-900, 300, 600], \array_slice(end($xlsx) ?: [], -3));

        $this->login($client);
        self::assertSame(['quantity' => 0, 'revenue' => '0.00', 'cost_price_return' => '0.00', 'without_cost_price' => 0, 'pending' => false], $this->list($client)['totals'], 'чужая компания итог не видит');
    }

    public function testReadOnlyMemberSeesMarksButCannotChangeThem(): void
    {
        $client = static::createClient();
        [$company, $listingId] = $this->login($client);
        $member = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Read Marketplace', [Module::MARKETPLACE->value => AccessLevel::READ->value, Module::SELF_BUYOUTS->value => AccessLevel::READ->value], $company);
        $this->em()->persist($member);
        $this->em()->persist($role);
        $this->em()->persist(CompanyMemberBuilder::aMember()->withId(Uuid::uuid4()->toString())->withCompany($company)->withUser($member)->withAccessRole($role)->build());
        $this->em()->flush();
        $client->loginUser($member);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SelfBuyoutApiCsrfListener::TOKEN_ID)];

        self::assertFalse($this->pageProps($client)['canWrite'], 'без права записи остров прячет кнопки');
        self::assertSame(0, $this->list($client)['total']);
        $client->request('GET', self::URL.'/listings', ['q' => 'sb-1']);
        self::assertResponseIsSuccessful();
        $client->jsonRequest('POST', self::URL, ['items' => [['listing_id' => $listingId, 'date' => '2026-11-10', 'quantity' => 1]]], $headers);
        self::assertResponseStatusCodeSame(403);
        $client->request('DELETE', self::URL.'/'.Uuid::uuid7()->toString(), [], [], $headers);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', self::URL.'/import', [], ['file' => $this->xlsx([['Дата', 'Артикул', 'Штук']])], $headers);
        self::assertResponseStatusCodeSame(403);
    }

    public function testMemberWithoutSelfBuyoutRightSeesOnlyMarketplaceView(): void
    {
        $client = static::createClient();
        [$company, $listingId] = $this->login($client);
        // в витрине: продано 3 штуки по 1 000 ₽, одна — самовыкуп (строка переноса с ключом self_buyout)
        $this->db()->insert('me_day', ['company_id' => $company->getId(), 'channel' => 'ozon', 'connection_ref' => 'cabinet-1', 'operation_date' => '2026-11-10',
            'rules_version' => RefreshEconomicsDayAction::RULES_VERSION, 'canon_minor' => 300000, 'unallocated_minor' => 0, 'cost_price_minor' => 0, 'without_cost_price' => 0,
            'line_count' => 2, 'currency' => 'RUB', 'refreshed_at' => '2026-11-14 10:00:00']);
        foreach ([[300000, 3, null], [-100000, -1, 'self_buyout']] as [$amount, $qty, $key]) {
            $this->db()->insert('me_day_line', ['id' => Uuid::uuid7()->toString(), 'company_id' => $company->getId(), 'channel' => 'ozon', 'connection_ref' => 'cabinet-1',
                'operation_date' => '2026-11-10', 'listing_id' => $listingId, 'measure' => 'sale', 'level' => 'revenue', 'amount_minor' => $amount, 'quantity' => $qty, 'allocation_key' => $key]);
        }
        $member = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Marketplace manager', [Module::MARKETPLACE->value => AccessLevel::WRITE->value], $company);
        $this->em()->persist($member);
        $this->em()->persist($role);
        $this->em()->persist(CompanyMemberBuilder::aMember()->withId(Uuid::uuid4()->toString())->withCompany($company)->withUser($member)->withAccessRole($role)->build());
        $this->em()->flush();

        $revenue = function () use ($client): string {
            $client->request('GET', '/api/marketplace-economics/sku', self::PERIOD + ['self_buyouts' => '1']);
            self::assertResponseIsSuccessful();

            return $this->json($client)['total']['revenue'];
        };
        self::assertSame('2000.00', $revenue(), 'владелец: управленческий вид — самовыкуп вынесен из продаж');

        $client->loginUser($member);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SelfBuyoutApiCsrfListener::TOKEN_ID)];
        self::assertSame('3000.00', $revenue(), 'без права «Самовыкупы» — только вид «как в отчёте МП», даже с self_buyouts=1');
        foreach (['' => 'totals', '/widgets' => 'current'] as $suffix => $key) {
            $client->request('GET', '/api/marketplace-analytics/unit-extended'.$suffix, [
                'periodFrom' => '2026-11-01', 'periodTo' => '2026-11-30', 'self_buyouts' => '1',
            ]);
            self::assertResponseIsSuccessful();
            self::assertArrayNotHasKey('buyoutQty', $this->json($client)[$key]);
        }
        $client->request('GET', '/api/marketplace-economics/sku/export', self::PERIOD + ['self_buyouts' => '1']);
        self::assertResponseIsSuccessful();
        $export = (string) tempnam(sys_get_temp_dir(), 'sb-exp-');
        file_put_contents($export, (string) $client->getInternalResponse()->getContent());
        $reader = new \OpenSpout\Reader\XLSX\Reader();
        $reader->open($export);
        $cells = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $cells = [...$cells, ...$row->toArray()];
            }
            break;
        }
        $reader->close();
        self::assertSame([], array_filter($cells, static fn (mixed $cell): bool => \is_string($cell) && str_starts_with($cell, 'Самовыкуп')), 'экспорт без права — без колонок самовыкупов');
        $client->request('GET', '/marketplace/economics/self-buyouts');
        self::assertResponseStatusCodeSame(403);
        foreach (['', '/history', '/template', '/listings', '/sales', '/hints'] as $path) {
            $client->request('GET', self::URL.$path, self::PERIOD);
            self::assertResponseStatusCodeSame(403, 'GET '.$path);
        }
        $client->jsonRequest('POST', self::URL, ['items' => [['listing_id' => $listingId, 'date' => '2026-11-10', 'quantity' => 1]]], $headers);
        self::assertResponseStatusCodeSame(403);
        $crawler = $client->request('GET', '/marketplace/economics/dynamics', ['self_buyouts' => '1']);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href="/marketplace/economics/self-buyouts"]'), 'вкладки нет');
        self::assertCount(0, $crawler->filter('input[name="self_buyouts"][type="checkbox"]'), 'переключателя вида нет');
        $crawler = $client->request('GET', '/marketplace/economics');
        $props = json_decode((string) $crawler->filter('[data-island="marketplace-economics-sku"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertFalse($props['selfBuyoutsAllowed']);
    }

    public function testSystemMarketplaceManagerWritesAndSalesManagerOnlyReadsMarks(): void
    {
        $client = static::createClient();
        [$company, $listingId] = $this->login($client);
        $member = function (string $roleId) use ($client, $company): array {
            $user = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->withRoles(['ROLE_COMPANY_USER'])->build();
            $this->em()->persist($user);
            $this->em()->persist(CompanyMemberBuilder::aMember()->withId(Uuid::uuid4()->toString())->withCompany($company)->withUser($user)
                ->withAccessRole($this->em()->getReference(CompanyRole::class, $roleId))->build());
            $this->em()->flush();
            $client->loginUser($user);
            $this->setClientSessionValue($client, 'active_company_id', $company->getId());

            return ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SelfBuyoutApiCsrfListener::TOKEN_ID)];
        };
        $item = ['items' => [['listing_id' => $listingId, 'date' => '2026-11-10', 'quantity' => 1]]];

        $headers = $member(SystemCompanyRoles::MARKETPLACE_ID);
        $client->jsonRequest('POST', self::URL, $item, $headers);
        self::assertResponseIsSuccessful('«Менеджер маркетплейсов» пишет отметки');

        $headers = $member(SystemCompanyRoles::SALES_ID);
        $client->request('GET', self::URL, self::PERIOD);
        self::assertResponseIsSuccessful('«Менеджер по продажам» видит отметки');
        $client->jsonRequest('POST', self::URL, $item, $headers);
        self::assertResponseStatusCodeSame(403);
    }

    public function testChangesAreJournaledWithAuthorOnlyWhenValueChanges(): void
    {
        $client = static::createClient();
        [$company, $listingId] = $this->login($client);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SelfBuyoutApiCsrfListener::TOKEN_ID)];
        $item = ['listing_id' => $listingId, 'date' => '2026-11-10', 'quantity' => 2, 'agent_fee' => '150.50'];
        foreach ([$item, $item, ['quantity' => 3] + $item] as $payload) {
            $client->jsonRequest('POST', self::URL, ['items' => [$payload]], $headers);
            self::assertResponseIsSuccessful();
        }
        $id = $this->list($client)['items'][0]['id'];
        $client->request('DELETE', self::URL.'/'.$id, [], [], $headers);
        self::assertResponseStatusCodeSame(204);

        $client->request('GET', self::URL.'/history', ['limit' => 10]);
        self::assertResponseIsSuccessful();
        $history = $this->json($client);
        // повтор того же значения журнал не пишет: создание, изменение, удаление
        self::assertSame(3, $history['total']);
        [$deleted, $updated, $created] = $history['items'];
        $owner = (string) $company->getUser()?->getEmail();
        self::assertSame(['delete', $owner, 'SB-1', '2026-11-10', ['before' => 3, 'after' => null], ['before' => '150.50', 'after' => null]],
            [$deleted['action'], $deleted['actor'], $deleted['listing']['sku'], $deleted['date'], $deleted['quantity'], $deleted['agent_fee']]);
        self::assertSame(['update', ['before' => 2, 'after' => 3], null, null], [$updated['action'], $updated['quantity'], $updated['agent_fee'], $updated['goods_returned']]);
        self::assertSame(['create', ['before' => null, 'after' => 2], ['before' => null, 'after' => true]], [$created['action'], $created['quantity'], $created['goods_returned']]);
        self::assertSame([$listingId, $listingId, $listingId], array_column($history['items'], 'listing_id'));
        self::assertSame(3, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE company_id = ? AND entity_id = ?', [$company->getId(), $id]));

        // журнал чужой компании не виден
        [$other] = $this->login($client);
        $client->request('GET', self::URL.'/history');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->json($client)['total'], 'компания '.$other->getId().' не видит журнал другой компании');
    }

    public function testEditWithoutGoodsReturnedMakesOldMarkReturned(): void
    {
        $client = static::createClient();
        [, $listingId] = $this->login($client);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SelfBuyoutApiCsrfListener::TOKEN_ID)];
        $item = ['listing_id' => $listingId, 'date' => '2026-11-10', 'quantity' => 1];
        foreach ([$item + ['goods_returned' => false], $item + ['agent_fee' => '10.00']] as $payload) {
            $client->jsonRequest('POST', self::URL, ['items' => [$payload]], $headers);
            self::assertResponseIsSuccessful();
        }

        self::assertTrue($this->list($client)['items'][0]['goods_returned']);
        $client->request('GET', self::URL.'/history', ['limit' => 10]);
        self::assertSame(['before' => false, 'after' => true], $this->json($client)['items'][0]['goods_returned'], 'смена видна в журнале');
    }

    public function testTemplateIsReadByImportAndListsCompanyGoods(): void
    {
        $client = static::createClient();
        [$company] = $this->login($client);
        $foreign = $this->foreignCompany();
        $this->listing($foreign, 'FOREIGN', 'ART-F');
        $this->listing($company, '=HYPERLINK("http://x","y")', 'ART-Z');

        $client->request('GET', self::URL.'/template');
        self::assertResponseIsSuccessful();
        $path = (string) tempnam(sys_get_temp_dir(), 'sb-tpl-');
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $client->getResponse());
        file_put_contents($path, (string) $client->getInternalResponse()->getContent());

        // первый лист — заголовки импорта без строк: загрузка пустого шаблона не даёт отметок
        self::assertSame([], static::getContainer()->get(\App\MarketplaceEconomics\Infrastructure\Xlsx\SelfBuyoutXlsxReader::class)->read($path));
        $sheets = [];
        $reader = new \OpenSpout\Reader\XLSX\Reader();
        $reader->open($path);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();
        self::assertSame(['Самовыкупы', 'Товары', 'Как заполнить'], array_keys($sheets));
        self::assertNotContains('Товар вернулся', $sheets['Самовыкупы'][0]);
        $goods = array_column(\array_slice($sheets['Товары'], 1), null, 2);
        self::assertSame(['Ozon', 'SB-1', 'ART-1', 'Товар SB-1'], \array_slice($goods['ART-1'], 0, 4));
        self::assertSame('=HYPERLINK("http://x","y")', $goods['ART-Z'][1], 'текст маркетплейса — строкой, не формулой');
        self::assertCount(3, $sheets['Товары'], 'только товары своей компании');
    }

    public function testListingSearchAndImportPreviewWithoutWriting(): void
    {
        $client = static::createClient();
        [$company] = $this->login($client);
        $ozon = $this->listing($company, 'OZ-2', 'ART-2');
        $long = $this->listing($company, '123456789012345', 'ART-L');
        $wb = $this->listing($company, 'WB-2', 'ART-2', MarketplaceType::WILDBERRIES);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SelfBuyoutApiCsrfListener::TOKEN_ID)];

        $client->request('GET', self::URL.'/listings', ['q' => 'art-2']);
        self::assertSame([$ozon, $wb], array_column($this->json($client)['items'], 'id'));

        $future = (new \DateTimeImmutable('+10 days'))->format('d.m.Y');
        $file = $this->xlsx([
            ['Свой столбец', 'Артикул', 'Дата', 'Штук', 'Маркетплейс', 'Вознаграждение, ₽', 'Товар вернулся'],
            ['x', 'art-1', new \DateTimeImmutable('2026-11-10'), 3, '', '1 500,50', 'нет'],
            ['', 'ART-2', '11.11.2026', 1, 'WB', '', ''],
            ['', 'ART-2', '11.11.2026', 1, '', '', ''],
            ['', 'NOPE', '11.11.2026', 1, '', '', ''],
            ['', 'SB-1', $future, 1, '', '', ''],
            ['', '', '', '', '', '', ''],
            ['', 'SB-1', '10.11.2026', 2, 'Ozon', '', ''],
            ['', 'SB-1', '12.11.2026', 1, '', '100000000', ''],
            ['', 123456789012345, '12.11.2026', 1, '', '', ''],
        ]);
        $client->request('POST', self::URL.'/import', [], ['file' => $file], $headers);
        self::assertResponseIsSuccessful();
        $preview = $this->json($client);
        self::assertSame([3, 5], [$preview['valid'], $preview['invalid']]);
        $rows = $preview['rows'];
        self::assertSame([2, 'SB-1', '2026-11-10', 3, '1500.50', null],
            [$rows[0]['row'], $rows[0]['listing']['sku'], $rows[0]['date'], $rows[0]['quantity'], $rows[0]['agent_fee'], $rows[0]['error']]);
        self::assertArrayNotHasKey('goods_returned', $rows[0], 'старая колонка «Товар вернулся» не читается: возврат подразумевается');
        self::assertSame([$wb, null], [$rows[1]['listing']['id'], $rows[1]['error']]);
        self::assertStringContainsString('есть у 2 товаров', (string) $rows[2]['error']);
        self::assertStringContainsString('не найден', (string) $rows[3]['error']);
        self::assertStringContainsString('в будущем', (string) $rows[4]['error']);
        self::assertSame(8, $rows[5]['row'], 'пустая строка пропущена, номер — как в Excel');
        self::assertStringContainsString('Повтор строки 2', (string) $rows[5]['error']);
        self::assertStringContainsString('Вознаграждение', (string) $rows[6]['error'], 'сумма больше 99 999 999,99 ₽ — ошибка строки, а не отказ всего пакета');
        self::assertSame([$long, null], [$rows[7]['listing']['id'] ?? null, $rows[7]['error']], 'длинный числовой артикул из ячейки — без экспоненты');
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM me_self_buyout WHERE company_id = ?', [$company->getId()]), 'предпросмотр не пишет');

        $client->request('POST', self::URL.'/import', [], ['file' => $this->xlsx([['Артикул', 'Штук']])], $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('«Дата»', $this->json($client)['error']['message']);
        $client->request('POST', self::URL.'/import', [], ['file' => $this->xlsx([['Дата', 'Артикул', 'Штук']], 'marks.csv')], $headers);
        self::assertResponseStatusCodeSame(422);
    }

    public function testSalePriceIsOfferedSavedAndExplainedInList(): void
    {
        $client = static::createClient();
        [$company, $listingId] = $this->login($client);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SelfBuyoutApiCsrfListener::TOKEN_ID)];
        $op = static fn (OperationKind $kind, int $minor, string $ref, ?int $qty = null): OperationInput => new OperationInput($kind, 'ozon:field:test', Money::fromMinor($minor, 'RUB'), [$ref], $listingId, $qty);
        $this->db()->transactional(static fn () => static::getContainer()->get(MarketplaceOperationsFacadeInterface::class)->replaceDay(new DayOperations(
            (string) $company->getId(), 'ozon', 'cabinet-1', new \DateTimeImmutable('2026-11-10'), 'test',
            [$op(OperationKind::SALE, 500000, 'r2', 1), $op(OperationKind::SALE, 39000, 'r1', 1), $op(OperationKind::SPP, 13750, 'r1'), $op(OperationKind::COINVESTMENT, 250, 'r1')],
        )));
        $sales = function (string $listing) use ($client): array {
            $client->request('GET', self::URL.'/sales', ['listing_id' => $listing, 'date' => '2026-11-10']);
            self::assertResponseIsSuccessful();

            return $this->json($client)['items'];
        };
        self::assertSame([['price' => '390.00', 'buyer_price' => '250.00', 'quantity' => 1], ['price' => '5000.00', 'buyer_price' => '5000.00', 'quantity' => 1]], $sales($listingId));
        $client->request('GET', self::URL.'/sales', ['listing_id' => 'x', 'date' => '2026-11-10']);
        self::assertResponseStatusCodeSame(422);

        $item = ['listing_id' => $listingId, 'date' => '2026-11-10', 'quantity' => 1];
        $save = function (array $item, int $status = 200) use ($client, $headers): void {
            $client->jsonRequest('POST', self::URL, ['items' => [$item]], $headers);
            self::assertResponseStatusCodeSame($status);
        };
        $save($item);
        $row = $this->list($client)['items'][0];
        self::assertSame([null, 2, true], [$row['sale_price'], $row['sold_quantity'], $row['averaged']], 'цены разные, а в отметке цены нет');

        $save($item + ['sale_price' => '390.00', 'id' => $row['id']]);
        $priced = $this->list($client)['items'];
        self::assertCount(1, $priced);
        self::assertSame([$row['id'], '390.00', 1, false], [$priced[0]['id'], $priced[0]['sale_price'], $priced[0]['matched_quantity'], $priced[0]['averaged']]);

        $save($item + ['sale_price' => '391', 'id' => $row['id']]);
        $missing = $this->list($client)['items'][0];
        self::assertSame(['391.00', 0, 2], [$missing['sale_price'], $missing['matched_quantity'], $missing['sold_quantity']], 'такой продажи нет — ничего не учтено');
        foreach (['0', '0.00', '-1', '1,5'] as $bad) {
            $save($item + ['sale_price' => $bad], 422);
        }

        $client->request('GET', self::URL.'/history', ['limit' => 10]);
        self::assertSame([['before' => '390.00', 'after' => '391.00'], ['before' => null, 'after' => '390.00'], null], array_column($this->json($client)['items'], 'sale_price'));

        // чужая компания продаж не видит
        $this->login($client);
        self::assertSame([], $sales($listingId));
    }

    public function testHintsOfferCheapUnmarkedSalesOnly(): void
    {
        $client = static::createClient();
        [$company, $listingId] = $this->login($client);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SelfBuyoutApiCsrfListener::TOKEN_ID)];
        $day = function (string $date, int ...$prices) use ($company, $listingId): void {
            $ops = [];
            foreach ($prices as $i => $price) {
                $ops[] = new OperationInput(OperationKind::SALE, 'ozon:field:test', Money::fromMinor($price, 'RUB'), [$date.'-'.$i], $listingId, 1);
            }
            $this->db()->transactional(static fn () => static::getContainer()->get(MarketplaceOperationsFacadeInterface::class)->replaceDay(new DayOperations(
                (string) $company->getId(), 'ozon', 'cabinet-1', new \DateTimeImmutable($date), 'test', $ops,
            )));
        };
        $hints = function (array $period = self::PERIOD) use ($client): array {
            $client->request('GET', self::URL.'/hints', $period);
            self::assertResponseIsSuccessful();

            self::assertSame(\count($this->json($client)['items']), $this->json($client)['total']);

            return array_map(static fn (array $hint): array => [$hint['date'], $hint['listing']['id'], $hint['price'], $hint['usual_price'], $hint['quantity']], $this->json($client)['items']);
        };
        $day('2026-11-10', 39000, 500000);
        self::assertSame([], $hints(), 'двух продаж мало, чтобы судить об обычной цене');

        // 1 000 ₽ — ровно 20 % обычной цены: не подсказка
        $day('2026-11-11', 500000, 500000, 100000);
        $day('2026-11-12', 39000, 39000, 500000, 500000);
        $first = ['2026-11-12', $listingId, '390.00', '5000.00', 2];
        $second = ['2026-11-10', $listingId, '390.00', '5000.00', 1];
        self::assertSame([$first, $second], $hints());
        self::assertSame([$first], $hints(['from' => '2026-11-12', 'to' => '2026-11-12']), 'обычная цена — и по продажам до периода');

        $save = function (array $item) use ($client, $listingId, $headers): void {
            $client->jsonRequest('POST', self::URL, ['items' => [['listing_id' => $listingId, 'quantity' => 1] + $item]], $headers);
            self::assertResponseIsSuccessful();
        };
        $save(['date' => '2026-11-12', 'sale_price' => '5000']);
        self::assertSame([$first, $second], $hints(), 'отмечена другая цена дня');
        $save(['date' => '2026-11-12', 'sale_price' => '390']);
        self::assertSame([$second], $hints());
        $markId = $this->db()->fetchOne('SELECT id FROM me_self_buyout WHERE company_id = ? AND sale_price_minor = 39000', [$company->getId()]);
        $client->request('DELETE', self::URL.'/'.$markId, [], [], $headers);
        self::assertResponseIsSuccessful();
        self::assertSame([$first, $second], $hints(), 'отметку удалили — подсказка вернулась');
        $save(['date' => '2026-11-12', 'sale_price' => '390']);
        $save(['date' => '2026-11-10']);
        self::assertSame([], $hints(), 'отметка без цены тоже закрывает день');

        // цена за штуку — как в расчёте: неделящаяся сумма и списание штук со знаком
        $day('2026-11-09', 500000, 500000, 500000, 500000, 500000);
        $op = static fn (int $minor, int $qty, string $ref): OperationInput => new OperationInput(OperationKind::SALE, 'ozon:field:test', Money::fromMinor($minor, 'RUB'), [$ref], $listingId, $qty);
        $this->db()->transactional(static fn () => static::getContainer()->get(MarketplaceOperationsFacadeInterface::class)->replaceDay(new DayOperations(
            (string) $company->getId(), 'ozon', 'cabinet-1', new \DateTimeImmutable('2026-11-13'), 'test', [$op(100000, 3, 'u1'), $op(10001, -2, 'u2')],
        )));
        $perUnit = $hints(['from' => '2026-11-13', 'to' => '2026-11-13']);
        self::assertSame([['50.01', 2], ['333.33', 3]], array_map(static fn (array $hint): array => [$hint[2], $hint[4]], $perUnit));
        $client->request('GET', self::URL.'/sales', ['listing_id' => $listingId, 'date' => '2026-11-13']);
        self::assertSame(['50.01', '333.33'], array_column($this->json($client)['items'], 'price'), 'цену подсказки расчёт найдёт среди продаж');

        $client->request('GET', self::URL.'/hints', ['from' => '2026-11-12', 'to' => '2026-11-10']);
        self::assertResponseStatusCodeSame(422);
        [$stranger] = $this->login($client);
        self::assertSame([], $hints(), 'чужая компания подсказок не видит');
        // API отсекает чужие товары ещё раз по листингам, поэтому сам запрос проверяем отдельно
        $cheap = static fn (string $companyId): array => static::getContainer()->get(MarketplaceOperationsFacadeInterface::class)
            ->cheapSales($companyId, new \DateTimeImmutable('2026-11-10'), new \DateTimeImmutable('2026-11-13'), 60, 20, 3);
        self::assertNotSame([], $cheap((string) $company->getId()));
        self::assertSame([], $cheap((string) $stranger->getId()));
    }

    public function testImportReadsSalePriceAndRejectsMixedRows(): void
    {
        $client = static::createClient();
        $this->login($client);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SelfBuyoutApiCsrfListener::TOKEN_ID)];
        $client->request('POST', self::URL.'/import', [], ['file' => $this->xlsx([
            ['Дата', 'Артикул', 'Штук', 'Цена продажи, ₽'],
            ['10.11.2026', 'SB-1', 1, 390],
            ['10.11.2026', 'SB-1', 1, '5 000,50'],
            ['10.11.2026', 'SB-1', 1, '390,00'],
            ['10.11.2026', 'SB-1', 1, ''],
            ['11.11.2026', 'SB-1', 1, 0],
            ['12.11.2026', 'SB-1', 1, ''],
        ])], $headers);
        self::assertResponseIsSuccessful();
        $rows = $this->json($client)['rows'];
        self::assertSame(['390.00', '5000.50', '390.00', null, '0.00', null], array_column($rows, 'sale_price'));
        self::assertSame([null, null], [$rows[0]['error'], $rows[1]['error']], 'разные цены одного дня — разные отметки');
        self::assertStringContainsString('Повтор строки 2', (string) $rows[2]['error']);
        self::assertStringContainsString('В строке 2 этот товар за эту дату с ценой продажи', (string) $rows[3]['error']);
        self::assertStringContainsString('больше нуля', (string) $rows[4]['error']);
        self::assertNull($rows[5]['error']);
    }

    public function testPurposeIsImportedSavedListedAndJournaled(): void
    {
        $client = static::createClient();
        [, $listingId] = $this->login($client);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SelfBuyoutApiCsrfListener::TOKEN_ID)];
        $client->request('POST', self::URL.'/import', [], ['file' => $this->xlsx([
            ['Дата', 'Артикул', 'Штук', 'Цель'],
            ['10.11.2026', 'SB-1', 1, 'Возврат товара'],
            ['10.11.2026', 'SB-1', 1, ' продвижение '],
            ['10.11.2026', 'SB-1', 1, ''],
            ['11.11.2026', 'SB-1', 1, 'подарок'],
            ['12.11.2026', 'SB-1', 1, ''],
        ])], $headers);
        self::assertResponseIsSuccessful();
        $rows = $this->json($client)['rows'];
        self::assertSame(['goods_return', 'promotion', null, null, null], array_column($rows, 'purpose'));
        self::assertSame([null, null, null], [$rows[0]['error'], $rows[1]['error'], $rows[4]['error']], 'разные цели одного дня — разные отметки');
        self::assertStringContainsString('Повтор строки 3', (string) $rows[2]['error'], 'пустая цель — продвижение');
        self::assertStringContainsString('Цель «подарок» неизвестна', (string) $rows[3]['error']);

        $item = ['listing_id' => $listingId, 'date' => '2026-11-10', 'quantity' => 1];
        $client->jsonRequest('POST', self::URL, ['items' => [['purpose' => 'gift'] + $item]], $headers);
        self::assertResponseStatusCodeSame(422);
        $client->jsonRequest('POST', self::URL, ['items' => [['purpose' => 'goods_return'] + $item, ['purpose' => null] + $item]], $headers);
        self::assertResponseIsSuccessful();
        $marks = array_column($this->list($client)['items'], 'id', 'purpose');
        self::assertSame(['goods_return', 'promotion'], array_keys($marks));

        $client->request('GET', self::URL.'/history');
        $history = array_column($this->json($client)['items'], 'purpose');
        self::assertEqualsCanonicalizing([['before' => null, 'after' => 'goods_return'], ['before' => null, 'after' => 'promotion']], $history);
    }

    public function testPageGivesIslandRoutesTokenAndWriteAccess(): void
    {
        $client = static::createClient();
        [$company] = $this->login($client);

        $props = $this->pageProps($client);
        self::assertSame([$company->getId(), true, self::URL], [$props['companyId'], $props['canWrite'], $props['routes']['list']]);
        self::assertSame('/marketplace-analytics/unit-extended', $props['routes']['legacyReport']);
        self::assertNotSame('', $props['csrfToken']);
        self::assertSame((new \DateTimeImmutable('today'))->format('Y-m-d'), $props['today']);
        // вкладка есть и у Twig-страниц раздела, вид самовыкупов — переключатель «Динамики»
        $crawler = $client->request('GET', '/marketplace/economics/dynamics', ['self_buyouts' => '0']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href="/marketplace/economics/self-buyouts"]'));
        self::assertCount(1, $crawler->filter('input[name="self_buyouts"][value="0"][checked]'));
    }

    /** @return array<string, mixed> */
    private function pageProps(KernelBrowser $client): array
    {
        $crawler = $client->request('GET', '/marketplace/economics/self-buyouts');
        self::assertResponseIsSuccessful();

        return json_decode((string) $crawler->filter('[data-island="marketplace-economics-self-buyouts"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return array{0: Company, 1: string} */
    private function login(KernelBrowser $client): array
    {
        $user = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(random_int(10000, 99999))->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();
        $listingId = $this->listing($company, 'SB-1', 'ART-1');
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return [$company, $listingId];
    }

    private function foreignCompany(): Company
    {
        $user = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(random_int(10000, 99999))->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();

        return $company;
    }

    private function listing(Company $company, string $sku, string $supplierSku, MarketplaceType $marketplace = MarketplaceType::OZON): string
    {
        $listing = MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplace($marketplace)->withMarketplaceSku($sku)
            ->withSupplierSku($supplierSku)->withName('Товар '.$sku)->build();
        $this->em()->persist($listing);
        $this->em()->flush();

        return (string) $listing->getId();
    }

    /** @param list<list<mixed>> $rows */
    private function xlsx(array $rows, string $name = 'marks.xlsx'): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sb-');
        $writer = new Writer();
        $writer->openToFile($path);
        foreach ($rows as $row) {
            $writer->addRow(new Row(array_map(static fn (mixed $v): Cell => Cell::fromValue($v), $row)));
        }
        $writer->close();

        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /** @return array<string, mixed> */
    private function list(KernelBrowser $client): array
    {
        $client->request('GET', self::URL, self::PERIOD);
        self::assertResponseIsSuccessful();

        return $this->json($client);
    }

    /** @return array<string, mixed> */
    private function json(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function db(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
