<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Application\Service\Category\CashflowSystemCategoryService;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Company\Entity\User;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** JSON API переводов между счетами и оболочки острова cash-transfer-pages. */
final class CashTransferApiTest extends WebTestCaseBase
{
    private const string URL = '/api/cash/transfers';
    private const string PAGES = '/finance/cash-transfers';

    private KernelBrowser $client;
    private Company $company;
    private MoneyAccount $rub;
    private MoneyAccount $usd;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        [$this->company, $user, $this->rub, $this->usd] = $this->fixtures();
        $this->login($user);
    }

    public function testCreatesShowsDeletesAndRestoresPair(): void
    {
        $form = $this->send('GET', '/form');
        self::assertSame((new \DateTimeImmutable('today'))->format('Y-m-d'), $form['default_date']);
        self::assertSame([
            ['id' => $this->rub->getId(), 'name' => $this->rub->getName(), 'currency' => 'RUB', 'balance' => '0.00'],
            ['id' => $this->usd->getId(), 'name' => $this->usd->getName(), 'currency' => 'USD', 'balance' => '0.00'],
        ], $form['accounts']);

        $id = $this->send('POST', '', $this->body(['source_amount' => '9500,25', 'description' => 'Покупка долларов']), 201)['id'];
        $card = $this->send('GET', '/'.$id);
        self::assertSame(['2026-08-09', 'Покупка долларов', null, null], [$card['occurred_at'], $card['description'], $card['deleted_at'], $card['edit_blocked_reason']]);
        self::assertSame([$this->rub->getId(), '9500.25', 'RUB'], [$card['source']['account']['id'], $card['source']['amount'], $card['source']['currency']]);
        self::assertSame([$this->usd->getId(), '100.00', 'USD'], [$card['target']['account']['id'], $card['target']['amount'], $card['target']['currency']]);
        self::assertCount(2, $card['source']['category']);
        self::assertSame(['RUB', 'USD'], [$card['rate']['base'], $card['rate']['quote']]);
        self::assertStringStartsWith('0.010526', $card['rate']['value']);
        self::assertSame(['edit' => true, 'delete' => true, 'restore' => false], $card['actions']);

        // Стороны перевода: своих действий нет, список и разбивка ведут на перевод.
        $leg = $card['source']['transaction_id'];
        $operation = $this->request('GET', '/api/cash/transactions/'.$leg);
        self::assertSame([$id, false, false, null], [$operation['transfer_id'], $operation['actions']['edit'], $operation['actions']['delete'], $operation['actions']['create_document']]);
        self::assertSame([$id, $id], array_column($this->request('GET', '/api/cash/transactions')['items'], 'transfer_id'));
        $this->client->request('GET', '/finance/cash-transactions/'.$leg.'/splits');
        self::assertResponseRedirects(self::PAGES.'/'.$id);

        $this->send('DELETE', '/'.$id, status: 204);
        $deleted = $this->send('GET', '/deleted');
        self::assertArrayHasKey('deleted_by', $deleted['items'][0]);
        self::assertStringStartsWith('cash-transfer-ui-', (string) $deleted['items'][0]['deleted_by']);
        self::assertSame([1, 1, 50], [$deleted['total'], $deleted['page'], $deleted['limit']]);
        self::assertSame([$id, '2026-08-09'], [$deleted['items'][0]['id'], $deleted['items'][0]['occurred_at']]);
        self::assertSame(['account' => $this->rub->getName(), 'amount' => '9500.25', 'currency' => 'RUB'], $deleted['items'][0]['source']);
        self::assertSame(['edit' => false, 'delete' => false, 'restore' => true], $this->send('GET', '/'.$id)['actions']);
        self::assertSame([$id, $id], array_column($this->request('GET', '/api/cash/transactions/deleted')['items'], 'transfer_id'));
        $this->client->request('GET', self::PAGES.'/'.$id.'/edit');
        self::assertResponseRedirects(self::PAGES.'/'.$id);
        self::assertSame('Удалённый перевод редактировать нельзя.', $this->send('PUT', '/'.$id, $this->body(['version' => $card['version']]), 422)['error']['message']);
        self::assertSame('Перевод уже удалён.', $this->send('DELETE', '/'.$id, status: 422)['error']['message']);

        $this->send('POST', '/'.$id.'/restore', status: 204);
        $transfer = $this->transfer($id);
        self::assertSame([false, false, false], [$transfer->isDeleted(), $transfer->getSourceTransaction()->isDeleted(), $transfer->getTargetTransaction()->isDeleted()]);
        self::assertSame(0, $this->send('GET', '/deleted')['total']);
        $this->send('POST', '/'.$id.'/restore', status: 422);
    }

    public function testRepeatReturnsSameTransferAndOtherDataConflicts(): void
    {
        $otherRub = $this->account('RUB');
        $otherUsd = $this->account('USD');
        $body = $this->body();
        $id = $this->send('POST', '', $body, 201)['id'];
        self::assertSame($id, $this->send('POST', '', ['idempotency_key' => strtoupper((string) $body['idempotency_key']), 'source_amount' => '9500'] + $body, 201)['id']);
        foreach ([['source_amount' => '9500.01'], ['description' => 'другое'], ['occurred_at' => '2026-08-10'], ['target_amount' => '100.01'], ['source_account_id' => $otherRub], ['target_account_id' => $otherUsd]] as $change) {
            self::assertSame('cash_transfer_already_saved', $this->send('POST', '', $change + $body, 409)['error']['code']);
        }
        self::assertSame(1, $this->em()->getRepository(CashTransfer::class)->count(['company' => $this->company->getId()]));

        $this->send('DELETE', '/'.$id, status: 204);
        self::assertStringContainsString('затем удалён', $this->send('POST', '', $body, 409)['error']['message']);
    }

    public function testSameCurrencyTransferHasNoRate(): void
    {
        $id = $this->send('POST', '', $this->body(['target_account_id' => $this->account('RUB'), 'target_amount' => '9500']), 201)['id'];

        $card = $this->send('GET', '/'.$id);
        self::assertSame(['9500.00', '9500.00', null], [$card['source']['amount'], $card['target']['amount'], $card['rate']]);
    }

    /**
     * @param array<string, string|null> $change
     * @param list<string> $fields
     */
    #[DataProvider('invalidFields')]
    public function testInvalidFieldsAreReported(array $change, array $fields): void
    {
        $error = $this->send('POST', '', $change + $this->body(), 422)['error'];

        self::assertSame('validation_failed', $error['code']);
        self::assertSame($fields, array_keys($error['fields']));
    }

    /** @return iterable<string, array{array<string, string|null>, list<string>}> */
    public static function invalidFields(): iterable
    {
        yield 'пустые' => [['occurred_at' => null, 'source_account_id' => null, 'source_amount' => null, 'target_account_id' => null, 'target_amount' => ''], ['occurredAt', 'sourceAccount', 'sourceAmount', 'targetAccount', 'targetAmount']];
        yield 'не дата и не сумма' => [['occurred_at' => 'вчера', 'source_amount' => '-5', 'target_amount' => '1.234'], ['occurredAt', 'sourceAmount', 'targetAmount']];
        yield 'неизвестный счёт' => [['target_account_id' => '018f0000-0000-7000-8000-000000000001'], ['targetAccount']];
        yield 'длинное примечание' => [['description' => str_repeat('я', 1025)], ['description']];
        yield 'ключ не UUIDv7' => [['idempotency_key' => 'key'], ['idempotencyKey']];
    }

    public function testDomainRulesAndMissingFieldsAreRejected(): void
    {
        self::assertSame('Счета перевода должны различаться.', $this->send('POST', '', $this->body(['target_account_id' => $this->rub->getId(), 'target_amount' => '9500']), 422)['error']['message']);
        self::assertSame('Суммы перевода должны быть положительными.', $this->send('POST', '', $this->body(['source_amount' => '0']), 422)['error']['message']);
        self::assertSame('Нужен ключ повтора.', $this->send('POST', '', $this->body(['idempotency_key' => null]), 422)['error']['message']);
        $body = $this->body();
        unset($body['description']);
        $this->send('POST', '', $body, 422);

        $id = $this->send('POST', '', $this->body(), 201)['id'];
        $this->em()->find(Company::class, $this->company->getId())?->setFinanceLockBefore(new \DateTimeImmutable('2026-09-01'));
        $this->em()->flush();
        $version = $this->send('GET', '/'.$id)['version'];
        foreach ([['POST', '', $this->body()], ['PUT', '/'.$id, $this->body(['description' => 'x', 'version' => $version])], ['DELETE', '/'.$id, null]] as [$method, $url, $payload]) {
            self::assertStringContainsString('Период закрыт', $this->send($method, $url, $payload, 422)['error']['message']);
        }
    }

    public function testUpdatesPairInPlaceAndRejectsStaleVersion(): void
    {
        $id = $this->send('POST', '', $this->body(), 201)['id'];
        $card = $this->send('GET', '/'.$id);
        $body = $this->body(['source_amount' => '10000', 'description' => 'Курс уточнён', 'idempotency_key' => null, 'version' => $card['version']]);

        $this->send('PUT', '/'.$id, $body, 204);

        $saved = $this->send('GET', '/'.$id);
        self::assertSame([$card['source']['transaction_id'], '10000.00', 'Курс уточнён'], [$saved['source']['transaction_id'], $saved['source']['amount'], $saved['description']]);
        self::assertSame(0, bccomp('0.01', $saved['rate']['value'], 18));
        self::assertNotSame($card['version'], $saved['version']);
        // Повтор той же правки после обрыва связи — успех, другая правка со старой версией — отказ.
        $this->send('PUT', '/'.$id, $body, 204);
        foreach ([$card['version'], null] as $version) {
            $error = $this->send('PUT', '/'.$id, ['source_amount' => '1', 'version' => $version] + $body, 409)['error'];
            self::assertSame('cash_transfer_changed', $error['code']);
        }
        self::assertSame(['targetAmount'], array_keys($this->send('PUT', '/'.$id, ['target_amount' => 'x'] + $body, 422)['error']['fields']));
        self::assertSame('10000.00', $this->transfer($id)->getSourceTransaction()->getAmount());
    }

    public function testInactiveAccountBlocksEditing(): void
    {
        $id = $this->send('POST', '', $this->body(), 201)['id'];
        $this->em()->find(MoneyAccount::class, $this->usd->getId())?->setIsActive(false);
        $this->em()->flush();

        $card = $this->send('GET', '/'.$id);
        self::assertStringContainsString('неактивен', $card['edit_blocked_reason']);
        self::assertSame(['edit' => false, 'delete' => true, 'restore' => false], $card['actions']);
        self::assertStringContainsString('неактивен', $this->send('PUT', '/'.$id, $this->body(['version' => $card['version']]), 422)['error']['message']);
        $this->client->request('GET', self::PAGES.'/'.$id.'/edit');
        self::assertResponseRedirects(self::PAGES.'/'.$id);
        self::assertSame([$this->rub->getId()], array_column($this->send('GET', '/form')['accounts'], 'id'));
    }

    public function testForeignTransferAndAccountAreNotReachable(): void
    {
        $foreignId = $this->send('POST', '', $this->body(), 201)['id'];
        $foreignAccount = $this->usd->getId();
        $this->send('DELETE', '/'.$foreignId, status: 204);
        [$this->company, $user, $this->rub, $this->usd] = $this->fixtures();
        $this->login($user);

        foreach ([['GET', '', null], ['PUT', '', $this->body(['version' => 'x'])], ['DELETE', '', null], ['POST', '/restore', null]] as [$method, $suffix, $payload]) {
            self::assertSame('cash_transfer_not_found', $this->send($method, '/'.$foreignId.$suffix, $payload, 404)['error']['code'], $method.$suffix);
        }
        self::assertSame(0, $this->send('GET', '/deleted')['total']);
        self::assertSame(['targetAccount'], array_keys($this->send('POST', '', $this->body(['target_account_id' => $foreignAccount]), 422)['error']['fields']));
        foreach (['', '/edit'] as $suffix) {
            $this->client->request('GET', self::PAGES.'/'.$foreignId.$suffix);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testWritesRequireTokenAndPermission(): void
    {
        $id = $this->send('POST', '', $this->body(), 201)['id'];
        $writes = [['POST', '', $this->body()], ['PUT', '/'.$id, $this->body(['version' => 'x'])], ['DELETE', '/'.$id, null], ['POST', '/'.$id.'/restore', null]];
        $token = $this->token;
        $this->token = 'wrong';
        foreach ($writes as [$method, $url, $payload]) {
            $this->send($method, $url, $payload, 403);
        }

        $reader = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail('transfer-reader@example.test')->withRoles(['ROLE_COMPANY_USER'])->build();
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertInstanceOf(Company::class, $company);
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Читатель', ['finance' => 'read'], $company);
        foreach ([$reader, $role, CompanyMemberBuilder::aMember()->withCompany($company)->withUser($reader)->withAccessRole($role)->build()] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($reader);
        self::assertNotSame($token, $this->token);

        foreach ($writes as [$method, $url, $payload]) {
            $this->send($method, $url, $payload, 403);
        }
        self::assertSame(['edit' => false, 'delete' => false, 'restore' => false], $this->send('GET', '/'.$id)['actions']);
        self::assertFalse($this->transfer($id)->isDeleted());
        self::assertFalse($this->shell('/'.$id)['canWrite']);
    }

    public function testPagesAreIslandShells(): void
    {
        $id = $this->send('POST', '', $this->body(), 201)['id'];

        foreach (['/new' => ['new', 'Новый перевод'], '/deleted' => ['deleted', null], '/'.$id => ['show', 'Перевод'], '/'.$id.'/edit' => ['edit', 'Правка перевода']] as $url => [$page, $crumb]) {
            $props = $this->shell($url);
            $crawler = $this->client->getCrawler();
            self::assertSame($page, $crawler->filter('[data-island="cash-transfer-pages"]')->attr('data-page'));
            self::assertSame($crumb, null === $crumb ? null : trim($crawler->filter('.breadcrumb-item')->last()->text()));
            self::assertTrue($props['canWrite']);
            self::assertSame(\in_array($page, ['show', 'edit'], true) ? $id : null, $props['id'] ?? null);
            $this->client->request('POST', self::PAGES.$url);
            self::assertResponseStatusCodeSame(405);
        }
    }

    /**
     * @param array<string, string|null> $change
     *
     * @return array<string, string|null>
     */
    private function body(array $change = []): array
    {
        return $change + [
            'occurred_at' => '2026-08-09',
            'source_account_id' => $this->rub->getId(),
            'source_amount' => '9500.00',
            'target_account_id' => $this->usd->getId(),
            'target_amount' => '100.00',
            'description' => null,
            'idempotency_key' => Uuid::uuid7()->toString(),
            'version' => null,
        ];
    }

    /**
     * @param array<string, string|null>|null $body
     *
     * @return array<string, mixed>
     */
    private function send(string $method, string $url, ?array $body = null, int $status = 200): array
    {
        return $this->request($method, self::URL.$url, $body, $status);
    }

    /**
     * @param array<string, string|null>|null $body
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $url, ?array $body = null, int $status = 200): array
    {
        $this->client->request($method, $url, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $content = (string) $this->client->getResponse()->getContent();
        self::assertResponseStatusCodeSame($status, $method.' '.$url.': '.$content);
        $this->em()->clear();

        return '' === $content ? [] : json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function shell(string $url): array
    {
        $crawler = $this->client->request('GET', self::PAGES.$url);
        self::assertResponseIsSuccessful();

        return json_decode((string) $crawler->filter('[data-island="cash-transfer-pages"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function transfer(string $id): CashTransfer
    {
        $this->em()->clear();
        $transfer = $this->em()->find(CashTransfer::class, $id);
        self::assertInstanceOf(CashTransfer::class, $transfer);

        return $transfer;
    }

    private function account(string $currency): string
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertInstanceOf(Company::class, $company);
        $id = Uuid::uuid4()->toString();
        $this->em()->persist(MoneyAccountBuilder::aMoneyAccount()->withId($id)->forCompany($company)->withName('Второй '.$currency)->withCurrency($currency)->build()->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01')));
        $this->em()->flush();

        return $id;
    }

    private function login(User $user): void
    {
        $this->client->loginUser($user);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
        $this->token = $this->shell('/new')['csrfToken'];
    }

    /** @return array{Company, User, MoneyAccount, MoneyAccount} */
    private function fixtures(): array
    {
        $suffix = substr(Uuid::uuid4()->toString(), 0, 8);
        $user = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail('cash-transfer-ui-'.$suffix.'@example.test')
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($user)
            ->withName('Cash transfer UI '.$suffix)
            ->build();
        $rubAccount = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($company)
            ->withName('RUB source '.$suffix)
            ->withCurrency('RUB')
            ->build()
            ->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01'));
        $usdAccount = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($company)
            ->withName('USD target '.$suffix)
            ->withCurrency('USD')
            ->build()
            ->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01'));
        $project = new ProjectDirection(
            Uuid::uuid4()->toString(),
            $company,
            'Общий',
            ProjectDirection::CODE_GENERAL,
        );
        $center = new FinancialResponsibilityCenter(
            (string) $company->getId(),
            FinancialResponsibilityCenter::CODE_GENERAL,
            FinancialResponsibilityCenter::NAME_GENERAL,
        );

        foreach ([$user, $company, $rubAccount, $usdAccount, $project, $center] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->persist(new FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center));
        $this->em()->flush();
        self::getContainer()->get(CashflowSystemCategoryService::class)->ensureStructure($company);
        $this->em()->flush();

        return [$company, $user, $rubAccount, $usdAccount];
    }
}
