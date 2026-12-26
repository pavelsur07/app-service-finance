<?php

declare(strict_types=1);

namespace App\Tests\Functional\Deals;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Deals\Entity\ChargeType;
use App\Deals\Entity\Deal;
use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealItemKind;
use App\Deals\Enum\DealType;
use App\Deals\Exception\InvalidDealState;
use App\Deals\Service\DealManager;
use App\Deals\Service\Request\AddDealChargeRequest;
use App\Deals\Service\Request\AddDealItemRequest;
use App\Deals\Service\Request\CreateDealRequest;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Deals\ChargeTypeBuilder;
use App\Tests\Builders\Deals\DealBuilder;
use App\Tests\Support\Db\DbReset;
use App\Tests\Support\Kernel\WebTestCaseBase;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Параллельные и повторные запросы не портят суммы и состояние сделки, неверный ввод — не ошибка сервера.
 */
final class DealReliabilityTest extends WebTestCaseBase
{
    private User $owner;
    private Company $company;
    private Deal $deal;
    private ChargeType $chargeType;
    private KernelBrowser $client;

    public function testChargeAddedByAnotherRequestStaysInTotal(): void
    {
        $this->open(9561);
        self::assertCount(0, $this->deal->getCharges());
        $this->em()->getConnection()->insert('deal_charges', [
            'id' => Uuid::uuid7()->toString(),
            'deal_id' => $this->deal->getId(),
            'charge_type_id' => $this->chargeType->getId(),
            'recognized_at' => '2026-12-01',
            'amount' => '100.00',
        ]);

        $this->manager()->addCharge(new AddDealChargeRequest(new \DateTimeImmutable('2026-12-02'), '50.00', (string) $this->chargeType->getId()), $this->deal, $this->owner, $this->company);

        self::assertSame('150.00', $this->reloadDeal()->getTotalDirectCost());
    }

    public function testDealConfirmedByAnotherRequestRejectsItem(): void
    {
        $this->open(9562);
        $this->em()->getConnection()->update('deals', ['status' => 'confirmed'], ['id' => $this->deal->getId()]);

        try {
            $this->manager()->addItem(new AddDealItemRequest(name: 'Товар', kind: DealItemKind::GOOD, qty: '1', price: '10'), $this->deal, $this->owner, $this->company);
            self::fail('Подтверждённая сделка приняла позицию.');
        } catch (InvalidDealState) {
        }

        self::assertSame(0, $this->rows('deal_items'));
    }

    /** Другая сессия держит FOR KEY SHARE: обычный UPDATE он пропускает, FOR UPDATE ждёт — значит, строка берётся до чтения. */
    #[SkipDatabaseRollback]
    public function testChangeWaitsForDealRowLock(): void
    {
        try {
            $this->open(9569);

            $this->assertWaitsFor(
                static fn (Connection $other, string $dealId) => $other->executeQuery('SELECT id FROM deals WHERE id = ? FOR KEY SHARE', [$dealId]),
                fn () => $this->manager()->confirmDeal($this->deal, $this->owner, $this->company),
            );

            self::assertTrue($this->reloadDeal()->isDraft());
        } finally {
            // Вторая сессия видит только записанное, поэтому данные теста убираем сами.
            (new DbReset())->reset($this->em());
        }
    }

    public function testSameCreateFormWaitsForFirstRequest(): void
    {
        $this->open(9570);
        $id = Uuid::uuid7()->toString();

        $this->assertWaitsFor(
            static fn (Connection $other) => $other->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['deal:'.$id]),
            fn () => $this->manager()->createDeal(new CreateDealRequest(DealType::SALE, DealChannel::SHOP, new \DateTimeImmutable('2026-12-01'), id: $id), $this->owner, $this->company),
        );

        self::assertNull($this->em()->getRepository(Deal::class)->find($id));
    }

    #[DataProvider('roundedAmounts')]
    public function testItemAmountIsRoundedToKopeck(string $qty, string $price, string $expected): void
    {
        $this->open(9563);

        $card = $this->add('items', ['qty' => $qty, 'price' => $price]);

        self::assertSame([$expected, $expected], [$card['total_amount'], $card['items'][0]['amount']]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function roundedAmounts(): iterable
    {
        yield 'вверх' => ['0.35', '0.33', '0.12'];
        yield 'ровно половина — вверх' => ['0.50', '0.25', '0.13'];
        yield 'вниз' => ['0.31', '0.33', '0.10'];
    }

    #[DataProvider('lines')]
    public function testRepeatedRequestAddsOneRow(string $path, string $table): void
    {
        $this->open(9564);
        $body = ['requestId' => Uuid::uuid7()->toString()];

        self::assertSame($this->add($path, $body), $this->add($path, $body));

        self::assertSame(1, $this->rows($table));
    }

    #[DataProvider('lines')]
    public function testSameKeyWithOtherDataIsRejected(string $path, string $table): void
    {
        $this->open(9565);
        $body = ['requestId' => Uuid::uuid7()->toString()];
        $this->add($path, $body);

        $error = $this->refused($path, [...$body, 'items' === $path ? 'price' : 'amount' => '77'], 422);

        self::assertStringContainsString('Эта форма уже отправлена', $error['message']);
        self::assertSame(1, $this->rows($table));
    }

    /** @return iterable<string, array{string, string}> */
    public static function lines(): iterable
    {
        yield 'позиция' => ['items', 'deal_items'];
        yield 'расход' => ['charges', 'deal_charges'];
        yield 'корректировка' => ['adjustments', 'deal_adjustments'];
    }

    public function testRepeatAfterConfirmationReturnsSameResult(): void
    {
        $this->open(9571);
        $body = ['requestId' => Uuid::uuid7()->toString()];
        $this->add('charges', $body);
        $this->em()->getConnection()->update('deals', ['status' => 'confirmed'], ['id' => $this->deal->getId()]);

        self::assertCount(1, $this->add('charges', $body)['charges']);
    }

    private function sendCreate(string $id, string $title = 'Поставка'): void
    {
        $this->client->jsonRequest('POST', '/api/deals', ['requestId' => $id, 'title' => $title, 'type' => 'sale', 'channel' => 'shop', 'recognizedAt' => '2026-12-25'], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'deals_api')]);
    }

    #[DataProvider('unusableKeys')]
    public function testApiRejectsUnusableKey(string $key): void
    {
        $this->open(9572);
        $this->sendCreate($key);
        self::assertResponseStatusCodeSame(422);
    }

    /** @return iterable<string, array{string}> */
    public static function unusableKeys(): iterable
    {
        yield 'пустой' => [''];
        yield 'не UUID' => ['123'];
    }

    public function testKeyTakenByAnotherCompanyIsRefused(): void
    {
        $client = $this->open(9573);
        $foreign = DealBuilder::aDeal()->withId('44444444-4444-4444-8444-444444449573')
            ->forCompany($other = CompanyBuilder::aCompany()->withIndex(9574)->withOwner($this->owner)->build())->build();
        $this->em()->persist($other);
        $this->em()->persist($foreign);
        $this->em()->flush();

        $client->request('GET', '/deals/'.$foreign->getId().'/edit');
        self::assertResponseStatusCodeSame(404);
        $this->sendCreate((string) $foreign->getId());
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Такая запись уже есть', json_decode((string) $client->getResponse()->getContent(), true)['error']['message']);
    }

    public function testRepeatedCreateFormMakesOneDeal(): void
    {
        $client = $this->open(9566);
        $client->request('GET', '/deals/'.$this->deal->getId().'/edit');
        self::assertSelectorExists('[data-island="deal-form"]');
        $id = Uuid::uuid7()->toString();
        foreach ([1, 2] as $_) {
            $this->sendCreate($id);
            self::assertResponseIsSuccessful();
            self::assertSame($id, json_decode((string) $client->getResponse()->getContent(), true)['id']);
        }
        self::assertSame(2, $this->em()->getRepository(Deal::class)->count(['company' => $this->company->getId()]));
        $this->sendCreate($id, 'Другая поставка');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Эта форма уже отправлена', json_decode((string) $client->getResponse()->getContent(), true)['error']['message']);
    }

    /** @param array<string, string> $values */
    #[DataProvider('invalidLines')]
    public function testInvalidLineIsExplained(string $path, array $values, string $field, string $expected): void
    {
        $this->open(9567);

        $error = $this->refused($path, $values, 422);

        self::assertSame('validation_failed', $error['code']);
        self::assertSame($expected, $error['fields'][$field] ?? null);
    }

    /** @return iterable<string, array{string, array<string, string>, string, string}> */
    public static function invalidLines(): iterable
    {
        foreach (['расход' => 'charges', 'корректировка' => 'adjustments'] as $label => $path) {
            yield $label.' без суммы' => [$path, ['amount' => ''], 'amount', 'Укажите сумму.'];
            yield $label.' с нулём' => [$path, ['amount' => '0'], 'amount', 'Сумма должна быть больше нуля.'];
            yield $label.' с огромной суммой' => [$path, ['amount' => '1000000000000'], 'amount', 'Сумма — число до 12 цифр, не больше двух знаков после запятой.'];
            yield $label.' без даты' => [$path, ['recognizedAt' => ''], 'recognizedAt', 'Укажите дату признания.'];
            yield $label.' с неверной датой' => [$path, ['recognizedAt' => '2026-02-30'], 'recognizedAt', 'Укажите корректную дату.'];
            yield $label.' с длинным комментарием' => [$path, ['comment' => str_repeat('я', 256)], 'comment', 'Комментарий — не длиннее 255 символов.'];
            yield $label.' без ключа' => [$path, ['requestId' => ''], 'requestId', 'Страница устарела. Обновите её и попробуйте ещё раз.'];
        }
        yield 'корректировка без типа' => ['adjustments', ['type' => ''], 'type', 'Выберите тип корректировки.'];
        yield 'расход без типа' => ['charges', ['chargeTypeId' => ''], 'chargeTypeId', 'Выберите тип расходов.'];
        yield 'позиция без названия' => ['items', ['name' => ' '], 'name', 'Укажите наименование.'];
        yield 'позиция с длинным названием' => ['items', ['name' => str_repeat('я', 256)], 'name', 'Наименование — не длиннее 255 символов.'];
        yield 'позиция с длинной единицей' => ['items', ['unit' => str_repeat('я', 33)], 'unit', 'Единица измерения — не длиннее 32 символов.'];
        yield 'позиция с отрицательным количеством' => ['items', ['qty' => '-1'], 'qty', 'Количество — число до 7 цифр, не больше двух знаков после запятой.'];
        yield 'позиция с огромной ценой' => ['items', ['price' => '100000000'], 'price', 'Цена — число до 8 цифр, не больше двух знаков после запятой.'];
    }

    public function testCreateFormExplainsMissingFields(): void
    {
        $client = $this->open(9568);
        $client->jsonRequest('POST', '/api/deals', ['requestId' => Uuid::uuid7()->toString()], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'deals_api')]);
        $errors = json_decode((string) $client->getResponse()->getContent(), true)['error']['fields'];
        self::assertResponseStatusCodeSame(422);
        foreach (['Выберите тип сделки.', 'Выберите канал.', 'Укажите дату признания.'] as $message) {
            self::assertContains($message, $errors);
        }
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, mixed>
     */
    private function add(string $path, array $values = []): array
    {
        $this->send($path, $values);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, mixed>
     */
    private function refused(string $path, array $values, int $status): array
    {
        $this->send($path, $values);
        self::assertResponseStatusCodeSame($status);

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['error'];
    }

    /** @param array<string, string> $values */
    private function send(string $path, array $values): void
    {
        $defaults = match ($path) {
            'items' => ['name' => 'Товар', 'kind' => 'good', 'qty' => '2', 'price' => '15'],
            'charges' => ['chargeTypeId' => (string) $this->chargeType->getId(), 'recognizedAt' => '2026-12-01', 'amount' => '50'],
            default => ['type' => 'discount', 'recognizedAt' => '2026-12-01', 'amount' => '50'],
        };
        $this->client->jsonRequest(
            'POST',
            sprintf('/api/deals/%s/%s', $this->deal->getId(), $path),
            [...$defaults, 'requestId' => Uuid::uuid7()->toString(), ...$values],
            ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'deals_api')],
        );
    }

    private function open(int $index): KernelBrowser
    {
        $this->client = $client = static::createClient();
        $this->owner = UserBuilder::aUser()->withIndex($index)->build();
        $this->company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($this->owner)->build();
        $this->deal = DealBuilder::aDeal()->withId('44444444-4444-4444-8444-444444449560')->forCompany($this->company)->build();
        $this->chargeType = ChargeTypeBuilder::aChargeType()->withId(Uuid::uuid7()->toString())->forCompany($this->company)->build();
        foreach ([$this->owner, $this->company, $this->deal, $this->chargeType] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($this->owner);
        $this->setClientSessionValue($client, 'active_company_id', $this->company->getId());

        return $client;
    }

    /**
     * @param callable(Connection, string): mixed $hold
     * @param callable(): mixed                   $act
     */
    private function assertWaitsFor(callable $hold, callable $act): void
    {
        $main = $this->em()->getConnection();
        $other = DriverManager::getConnection($main->getParams());
        $other->beginTransaction();
        $main->executeStatement("SET lock_timeout = '200ms'");
        try {
            $hold($other, (string) $this->deal->getId());
            $act();
            self::fail('Запрос не дождался параллельного.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        } finally {
            $other->rollBack();
            $other->close();
            $main->executeStatement('SET lock_timeout = 0');
        }
    }

    private function manager(): DealManager
    {
        return static::getContainer()->get(DealManager::class);
    }

    private function reloadDeal(): Deal
    {
        $this->em()->clear();

        return $this->em()->getRepository(Deal::class)->find($this->deal->getId()) ?? self::fail('Сделка исчезла.');
    }

    private function rows(string $table): int
    {
        return (int) $this->em()->getConnection()->fetchOne(sprintf('SELECT count(*) FROM %s WHERE deal_id = ?', $table), [$this->deal->getId()]);
    }
}
