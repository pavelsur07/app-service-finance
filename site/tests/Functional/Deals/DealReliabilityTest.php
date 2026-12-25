<?php

declare(strict_types=1);

namespace App\Tests\Functional\Deals;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Deals\Entity\ChargeType;
use App\Deals\Entity\Deal;
use App\Deals\Entity\DealItem;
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
use Symfony\Component\DomCrawler\Form;

/**
 * Параллельные и повторные запросы не портят суммы и состояние сделки, неверный ввод — не ошибка сервера.
 */
final class DealReliabilityTest extends WebTestCaseBase
{
    private User $owner;
    private Company $company;
    private Deal $deal;
    private ChargeType $chargeType;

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
        $client = $this->open(9563);

        $client->submit($this->filled($client, 'item', ['qty' => $qty, 'price' => $price]));

        self::assertResponseRedirects();
        $deal = $this->reloadDeal();
        self::assertSame($expected, $deal->getTotalAmount());
        self::assertSame($expected, $deal->getItems()->first() instanceof DealItem ? $deal->getItems()->first()->getAmount() : null);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function roundedAmounts(): iterable
    {
        yield 'вверх' => ['0.35', '0.33', '0.12'];
        yield 'ровно половина — вверх' => ['0.50', '0.25', '0.13'];
        yield 'вниз' => ['0.31', '0.33', '0.10'];
    }

    #[DataProvider('lineForms')]
    public function testRepeatedLineFormAddsOneRow(string $name, string $table): void
    {
        $client = $this->open(9564);
        $form = $this->filled($client, $name);

        foreach ([1, 2] as $attempt) {
            $client->submit($form);
            self::assertResponseRedirects(message: 'попытка '.$attempt);
        }

        self::assertSame(1, $this->rows($table));
    }

    #[DataProvider('lineForms')]
    public function testSentFormWithOtherDataIsRejected(string $name, string $table): void
    {
        $client = $this->open(9565);
        $form = $this->filled($client, $name);
        $client->submit($form);
        self::assertResponseRedirects();

        $form[sprintf('deal_%s[%s]', $name, 'item' === $name ? 'price' : 'amount')] = '77';
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger p', 'Эта форма уже отправлена');
        self::assertSame(1, $this->rows($table));
    }

    /** @return iterable<string, array{string, string}> */
    public static function lineForms(): iterable
    {
        yield 'позиция' => ['item', 'deal_items'];
        yield 'расход' => ['charge', 'deal_charges'];
        yield 'корректировка' => ['adjustment', 'deal_adjustments'];
    }

    public function testRepeatAfterConfirmationReturnsSameResult(): void
    {
        $client = $this->open(9571);
        $form = $this->filled($client, 'charge');
        $client->submit($form);
        $this->em()->getConnection()->update('deals', ['status' => 'confirmed'], ['id' => $this->deal->getId()]);

        $client->submit($form);

        self::assertResponseRedirects();
        self::assertSame(1, $this->rows('deal_charges'));
    }

    /** Форма, открытая до появления ключа, и испорченный ключ не заводят в тупик. */
    #[DataProvider('unusableKeys')]
    public function testFormWithoutUsableKeyIsAccepted(string $key): void
    {
        $client = $this->open(9572);

        $client->submit($this->filled($client, 'charge', ['requestId' => $key]));

        self::assertResponseRedirects();
        self::assertSame(1, $this->rows('deal_charges'));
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

        $form = $client->request('GET', '/deals/new')->selectButton('Создать')->form();
        $form['create_deal[requestId]'] = (string) $foreign->getId();
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger p', 'Такая запись уже есть.');
    }

    public function testRepeatedCreateFormMakesOneDeal(): void
    {
        $client = $this->open(9566);
        $form = $client->request('GET', '/deals/new')->selectButton('Создать')->form();
        $form['create_deal[title]'] = 'Поставка';

        $targets = [];
        foreach ([1, 2] as $attempt) {
            $client->submit($form);
            self::assertResponseRedirects(message: 'попытка '.$attempt);
            $targets[] = $client->getResponse()->headers->get('Location');
        }
        self::assertSame($targets[0], $targets[1]);
        self::assertSame(2, $this->em()->getRepository(Deal::class)->count(['company' => $this->company->getId()]));

        $form['create_deal[title]'] = 'Другая поставка';
        $client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger p', 'Эта форма уже отправлена');
    }

    /** @param array<string, string> $values */
    #[DataProvider('invalidLines')]
    public function testInvalidLineIsExplained(string $name, array $values, string $expected): void
    {
        $client = $this->open(9567);

        $client->submit($this->filled($client, $name, $values));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($expected, $client->getCrawler()->filter(sprintf('#deal-tab-%ss', $name))->text());
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function invalidLines(): iterable
    {
        foreach (['расход' => 'charge', 'корректировка' => 'adjustment'] as $label => $name) {
            yield $label.' без суммы' => [$name, ['amount' => ''], 'Укажите сумму.'];
            yield $label.' без даты' => [$name, ['recognizedAt' => ''], 'Укажите дату признания.'];
            yield $label.' с длинным комментарием' => [$name, ['comment' => str_repeat('я', 256)], 'Комментарий — не длиннее 255 символов.'];
        }
        yield 'позиция с длинным названием' => ['item', ['name' => str_repeat('я', 256)], 'Наименование — не длиннее 255 символов.'];
        yield 'позиция с длинной единицей' => ['item', ['unit' => str_repeat('я', 33)], 'Единица измерения — не длиннее 32 символов.'];
    }

    public function testMissingTypesAreExplained(): void
    {
        $client = $this->open(9568);
        $form = $this->filled($client, 'adjustment');
        $values = $form->getPhpValues();
        unset($values['deal_adjustment']['type']);
        $client->request('POST', $form->getUri(), $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#deal-tab-adjustments', 'Выберите тип корректировки.');

        $form = $client->request('GET', '/deals/new')->selectButton('Создать')->form();
        $values = $form->getPhpValues();
        unset($values['create_deal']['type'], $values['create_deal']['channel']);
        $values['create_deal']['recognizedAt'] = '';
        $client->request('POST', $form->getUri(), $values);
        self::assertResponseStatusCodeSame(422);
        foreach (['Выберите тип сделки.', 'Выберите канал.', 'Укажите дату признания.'] as $message) {
            self::assertSelectorTextContains('form[name="create_deal"]', $message);
        }
    }

    /** @param array<string, string> $values */
    private function filled(KernelBrowser $client, string $name, array $values = []): Form
    {
        $button = ['item' => 'Добавить позицию', 'charge' => 'Добавить расход', 'adjustment' => 'Добавить корректировку'][$name];
        $form = $client->request('GET', '/deals/'.$this->deal->getId())->selectButton($button)->form();
        $defaults = match ($name) {
            'item' => ['name' => 'Товар', 'qty' => '2', 'price' => '15'],
            'charge' => ['chargeType' => (string) $this->chargeType->getId(), 'amount' => '50'],
            default => ['amount' => '50'],
        };
        foreach ([...$defaults, ...$values] as $field => $value) {
            $form[sprintf('deal_%s[%s]', $name, $field)] = $value;
        }

        return $form;
    }

    private function open(int $index): KernelBrowser
    {
        $client = static::createClient();
        $this->owner = UserBuilder::aUser()->withIndex($index)->build();
        $this->company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($this->owner)->build();
        $this->deal = DealBuilder::aDeal()->forCompany($this->company)->build();
        $this->chargeType = ChargeTypeBuilder::aChargeType()->forCompany($this->company)->build();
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
     * @param callable(): mixed $act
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
