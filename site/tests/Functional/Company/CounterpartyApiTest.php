<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Company\Application\ArchiveCounterpartyAction;
use App\Company\Application\CreateCounterpartyAction;
use App\Company\Application\DTO\CounterpartyFormData;
use App\Company\Application\SaveCounterpartyAction;
use App\Company\Domain\Service\CounterpartyNameNormalizer;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Company\Enum\CounterpartyType;
use App\Company\Exception\CounterpartyNotFoundException;
use App\Company\Repository\CounterpartyRepository;
use App\Company\Security\AccessLevel;
use App\Tests\Support\Finance\FinanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class CounterpartyApiTest extends WebTestCaseBase
{
    use FinanceApi;

    private const string URL = '/api/counterparties';

    public function testListFiltersCountsAndSuggests(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->counterparty($company, 'ООО "АЛЬФА"', '7701000001');
        $this->counterparty($company, 'ООО "Бета"', '7701000002')->archive();
        $manual = $this->counterparty($company, 'ИП Иванов', type: CounterpartyType::INDIVIDUAL_ENTREPRENEUR);
        $manual->setManualDisplayName('Иванов, аренда');
        $this->counterparty($this->newCompany(), 'ООО "Чужая"', '7701000003');
        $this->em()->flush();

        $list = $this->ok($client, 'GET', self::URL);
        self::assertSame([2, 0, 1, 50], [$list['total'], $list['archivedCount'], $list['page'], $list['limit']]);
        $rows = array_column($list['items'], null, 'name');
        self::assertSame(['Иванов, аренда', true, null, 'INDIVIDUAL_ENTREPRENEUR'], [$rows['ИП Иванов']['shownName'], $rows['ИП Иванов']['manualName'], $rows['ИП Иванов']['suggestion'], $rows['ИП Иванов']['type']]);
        self::assertNotNull(array_values(array_diff_key($rows, ['ИП Иванов' => 1]))[0]['suggestion']);

        $list = $this->ok($client, 'GET', self::URL.'?show_archived=1&type=LEGAL_ENTITY');
        self::assertSame([2, 1], [$list['total'], $list['archivedCount']]);
        self::assertSame([1, '7701000001'], [($found = $this->ok($client, 'GET', self::URL.'?q=77010&show_archived=0'))['total'], $found['items'][0]['inn']]);
        self::assertSame(1, $this->ok($client, 'GET', self::URL.'?q='.rawurlencode('иванов'))['total']);
        self::assertSame([], $this->ok($client, 'GET', self::URL.'?q=nothing')['items']);
    }

    public function testPagesAreStableAndClampToTheLast(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        for ($i = 1; $i <= 5; ++$i) {
            $this->counterparty($company, 'ООО Один');
        }
        $this->em()->flush();

        $ids = [];
        foreach ([1, 2, 3] as $page) {
            $ids = [...$ids, ...array_column($this->ok($client, 'GET', self::URL.'?limit=2&page='.$page)['items'], 'id')];
        }
        self::assertCount(5, array_unique($ids));
        $last = $this->ok($client, 'GET', self::URL.'?limit=2&page=9');
        self::assertSame([3, 5, [$ids[4]]], [$last['page'], $last['total'], array_column($last['items'], 'id')]);
    }

    #[DataProvider('badQueries')]
    public function testBadQueryIsRefused(string $query): void
    {
        $client = static::createClient();
        $this->login($client);
        $this->fails($client, 422, 'validation_failed', 'GET', self::URL.'?'.$query);
    }

    /** @return iterable<string, array{string}> */
    public static function badQueries(): iterable
    {
        yield 'zero page' => ['page=0'];
        yield 'text page' => ['page=abc'];
        yield 'array page' => ['page[]=1'];
        yield 'zero limit' => ['limit=0'];
        yield 'huge limit' => ['limit=201'];
        yield 'unknown type' => ['type=OTHER'];
        yield 'array search' => ['q[]=x'];
    }

    public function testCreateIsRepeatableByIdAndRefusesOtherData(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $body = $this->body(['id' => $id = Uuid::uuid7()->toString(), 'name' => "\u{200B}ООО Новая\u{A0}", 'inn' => "\u{202C}7701000001 ", 'kpp' => '770101001']);

        self::assertSame(['id' => $id], $this->ok($client, 'POST', self::URL, $body));
        self::assertSame(['id' => $id], $this->ok($client, 'POST', self::URL, $body));
        self::assertStringContainsString('уже создан', $this->fails($client, 409, 'counterparty_already_saved', 'POST', self::URL, ['kpp' => null] + $body)['message']);
        self::assertSame(1, $this->counterpartyCount($company));

        $card = $this->ok($client, 'GET', self::URL.'/'.$id);
        self::assertSame(['ООО Новая', '7701000001', '770101001', 'LEGAL_ENTITY', false], [$card['name'], $card['inn'], $card['kpp'], $card['type'], $card['archived']]);
    }

    /** Повтор не увидел записанного контрагента при первой проверке: занят его же ИНН или его же ключ. */
    #[DataProvider('races')]
    public function testRepeatThatLostTheRaceIsAccepted(?string $inn): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $container = self::getContainer();
        $registry = $container->get(ManagerRegistry::class);
        $save = $container->get(SaveCounterpartyAction::class);
        $data = new CounterpartyFormData();
        $data->name = 'ООО "Гонка"';
        $data->inn = $inn;
        $id = Uuid::uuid7()->toString();
        $save($company, $data, id: $id);
        $this->em()->clear();
        $company = $this->em()->find(Company::class, $company->getId());
        self::assertInstanceOf(Company::class, $company);

        $late = new class($registry) extends CounterpartyRepository {
            private bool $first = true;

            public function findOneByIdAndCompany(string $id, string $companyId, bool $forUpdate = false): ?Counterparty
            {
                if ($this->first) {
                    $this->first = false;

                    return null;
                }

                return parent::findOneByIdAndCompany($id, $companyId, $forUpdate);
            }
        };
        (new CreateCounterpartyAction($save, $late, new CounterpartyNameNormalizer()))($company, $id, $data);
        self::assertSame(1, $this->counterpartyCount($company));
    }

    /** @return iterable<string, array{?string}> */
    public static function races(): iterable
    {
        yield 'same inn' => ['7701000001'];
        yield 'same key' => [null];
    }

    public function testFieldErrorsLandAtFields(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->counterparty($company, 'ООО Первая', '7701000001');
        $second = $this->counterparty($company, 'ООО Вторая', '7701000002');
        $this->counterparty($this->newCompany(), 'ООО Чужая', '7701000003');
        $this->em()->flush();

        foreach ([
            ['name', ['name' => '   ']],
            ['name', ['name' => "\u{200B}\u{A0}"]],
            ['name', ['name' => str_repeat('я', 256)]],
            ['inn', ['inn' => '123']],
            ['inn', ['inn' => '7701000001']],
            ['kpp', ['kpp' => '12', 'inn' => '7701000009']],
            ['kpp', ['kpp' => '770101001']],
            ['type', ['type' => 'OTHER']],
        ] as [$field, $change]) {
            $error = $this->fails($client, 422, 'validation_failed', 'POST', self::URL, $this->body($change + ['id' => Uuid::uuid7()->toString()]));
            self::assertArrayHasKey($field, $error['fields'] ?? [], (string) json_encode([$change, $error], \JSON_UNESCAPED_UNICODE));
            $this->fails($client, 422, 'validation_failed', 'PUT', self::URL.'/'.$second->getId(), $this->body($change));
        }
        foreach (['id', 'name', 'inn', 'kpp', 'type'] as $missing) {
            $this->fails($client, 422, 'validation_failed', 'POST', self::URL, array_diff_key($this->body(['id' => Uuid::uuid7()->toString()]), [$missing => 1]));
        }
        $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL, $this->body());
        $this->fails($client, 422, 'domain_rule_violated', 'PUT', self::URL.'/'.$second->getId(), $this->body(['id' => Uuid::uuid7()->toString()]));
        self::assertSame(2, $this->counterpartyCount($company));

        // Свой ИНН при правке не занят; ИНН чужой компании не мешает.
        $this->ok($client, 'PUT', self::URL.'/'.$second->getId(), $this->body(['inn' => '7701000002', 'name' => 'ООО Вторая новая']));
        $this->ok($client, 'PUT', self::URL.'/'.$second->getId(), $this->body(['inn' => '7701000003']));
    }

    public function testArchiveAndReturn(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $item = $this->counterparty($company, 'ООО Архив');
        $this->em()->flush();
        $url = self::URL.'/'.$item->getId();

        foreach ([['/archive', true], ['/archive', true], ['/unarchive', false], ['/unarchive', false]] as [$path, $archived]) {
            $this->ok($client, 'POST', $url.$path);
            self::assertSame($archived, $this->ok($client, 'GET', $url)['archived']);
        }
    }

    public function testSuggestedNameIsAppliedAndReset(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $item = $this->counterparty($company, 'ООО "АЛЬФА"');
        $this->em()->flush();
        $url = self::URL.'/'.$item->getId();
        $suggested = $this->ok($client, 'GET', $url)['suggestion'];
        self::assertNotNull($suggested);

        // Повтор — тот же результат.
        self::assertSame(['name' => $suggested], $this->ok($client, 'POST', $url.'/display-name'));
        self::assertSame(['name' => $suggested], $this->ok($client, 'POST', $url.'/display-name'));
        $card = $this->ok($client, 'GET', $url);
        self::assertSame([$suggested, true, null], [$card['shownName'], $card['manualName'], $card['suggestion']]);

        $this->ok($client, 'DELETE', $url.'/display-name');
        $this->ok($client, 'DELETE', $url.'/display-name');
        $card = $this->ok($client, 'GET', $url);
        self::assertSame([$card['name'], false, $suggested], [$card['shownName'], $card['manualName'], $card['suggestion']]);

        $this->ok($client, 'POST', $url.'/archive');
        self::assertStringContainsString('в архиве', $this->fails($client, 422, 'domain_rule_violated', 'POST', $url.'/display-name')['message']);
    }

    public function testNormalizeTouchesOnlyOwnAutoNames(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->counterparty($company, 'ООО "АЛЬФА"');
        $manual = $this->counterparty($company, 'ООО "БЕТА"');
        $manual->setManualDisplayName('Бета вручную');
        $foreign = $this->counterparty($this->newCompany(), 'ООО "ГАММА"');
        $this->em()->flush();
        $url = self::URL.'/display-names/normalize';

        $preview = $this->ok($client, 'GET', $url);
        self::assertSame([1, 1], [$preview['changed'], \count($preview['samples'])]);
        self::assertNotSame($preview['samples'][0]['before'], $preview['samples'][0]['after']);
        self::assertSame(['changed' => 1, 'skippedConcurrent' => 0], $this->ok($client, 'POST', $url));
        self::assertSame(0, $this->ok($client, 'GET', $url)['processed']);
        $auto = $this->ok($client, 'GET', self::URL.'?q='.rawurlencode('альфа'))['items'][0];
        self::assertSame([$preview['samples'][0]['after'], false, null], [$auto['shownName'], $auto['manualName'], $auto['suggestion']]);

        $this->em()->clear();
        self::assertSame('Бета вручную', $this->em()->find(Counterparty::class, $manual->getId())?->getDisplayName());
        self::assertNull($this->em()->find(Counterparty::class, $foreign->getId())?->getDisplayName());
    }

    public function testForeignCsrfAndAccess(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $own = $this->counterparty($company, 'ООО Своя');
        $foreign = $this->counterparty($this->newCompany(), 'ООО "ЧУЖАЯ"');
        $this->em()->flush();
        $writes = static fn (string $id): array => [
            ['PUT', '/'.$id], ['POST', '/'.$id.'/archive'], ['POST', '/'.$id.'/unarchive'], ['POST', '/'.$id.'/display-name'], ['DELETE', '/'.$id.'/display-name'],
        ];

        foreach ([$foreign->getId(), Uuid::uuid7()->toString()] as $id) {
            foreach ([['GET', '/'.$id], ...$writes($id)] as [$method, $path]) {
                $this->fails($client, 404, 'not_found', $method, self::URL.$path, 'PUT' === $method ? $this->body() : null);
            }
        }
        $all = [['POST', ''], ['POST', '/display-names/normalize'], ...$writes($own->getId())];
        foreach ($all as [$method, $path]) {
            $client->jsonRequest($method, self::URL.$path, $this->body());
            self::assertResponseStatusCodeSame(403, $method.$path);
        }

        $this->loginMember($client, $company, AccessLevel::READ);
        $this->ok($client, 'GET', self::URL);
        $this->ok($client, 'GET', self::URL.'/'.$own->getId());
        foreach ([['GET', '/display-names/normalize'], ...$all] as [$method, $path]) {
            $this->fails($client, 403, 'access_denied', $method, self::URL.$path, $this->body());
        }
        // Права финансов достаточно: справочник не относится к администрированию компании.
        $this->loginMember($client, $company, AccessLevel::WRITE);
        $this->ok($client, 'POST', self::URL.'/'.$own->getId().'/archive');
        $this->ok($client, 'GET', self::URL.'/display-names/normalize');
        $this->loginMember($client, $company, AccessLevel::NONE);
        foreach (['', '/'.$own->getId()] as $path) {
            $this->fails($client, 403, 'access_denied', 'GET', self::URL.$path);
        }
        self::assertSame(1, $this->counterpartyCount($company));
    }

    public function testArchiveActionRefusesForeignCompany(): void
    {
        static::createClient();
        $item = $this->counterparty($this->newCompany(), 'ООО Чужая');
        $this->em()->flush();
        $archive = self::getContainer()->get(ArchiveCounterpartyAction::class);

        $this->expectException(CounterpartyNotFoundException::class);
        $archive((string) $this->newCompany()->getId(), $item->getId(), true);
    }

    protected function apiTokenId(): string
    {
        return 'counterparties_api';
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function body(array $change = []): array
    {
        return $change + ['id' => null, 'name' => 'ООО Новая', 'inn' => null, 'kpp' => null, 'type' => 'LEGAL_ENTITY'];
    }

    private function counterparty(Company $company, string $name, ?string $inn = null, CounterpartyType $type = CounterpartyType::LEGAL_ENTITY): Counterparty
    {
        $item = new Counterparty(Uuid::uuid7()->toString(), $company, (new CounterpartyNameNormalizer())->normalize($name), $type);
        $item->assignTaxIds($inn, null);
        $this->em()->persist($item);

        return $item;
    }

    private function counterpartyCount(Company $company): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM counterparty WHERE company_id = ?', [$company->getId()]);
    }
}
