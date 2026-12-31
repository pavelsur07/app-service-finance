<?php

declare(strict_types=1);

namespace App\Tests\Functional\OneC;

use App\Company\Entity\Company;
use App\Company\Facade\CompanyModules;
use App\Finance\Facade\CustomerInvoiceFacade;
use App\OneC\Application\CreateConnectionAction;
use App\OneC\Message\ImportPackage;
use App\OneC\MessageHandler\ImportPackageHandler;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** /api/onec/connections/{id}/…: данные и привязки для React-островов «Документы 1С» и «Подключение 1С». */
final class DocumentsApiTest extends WebTestCaseBase
{
    public function testAutoExchangeWarnsOncePerOutage(): void
    {
        $client = self::createClient();
        [$id, $company, $token] = $this->connection($client);
        $hello = (string) file_get_contents(__DIR__.'/../../../src/OneC/Contract/v1/examples/handshake_request.json');
        $client->request('POST', '/api/onec/v1/handshake', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: $hello);
        $url = '/api/onec/connections/'.$id;
        $org = $url.'/organizations/'.self::ORG;
        $this->put($client, $org.'/export', ['allowed' => true], 204);
        $auto = $org.'/auto/invoices';
        $this->put($client, $auto, ['allowed' => true], 204);
        $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE onec_exchange SET enabled_at = now() - interval '25 hours' WHERE connection_id = ?", [$id]);
        $this->put($client, $auto, ['allowed' => true], 204);
        $db->update('onec_connection', ['status' => 'error'], ['id' => $id]);
        self::assertTrue($this->json($client, $url)['exchange'][0]['overdue']);
        $companies = self::getContainer()->get(\App\Company\Facade\CompanyFacade::class);
        $sender = $this->createMock(\App\Notification\Contract\NotificationSenderInterface::class);
        $sender->method('supports')->willReturn('email');
        $email = $companies->findById($company)?->getUser()?->getEmail();
        $sender->expects(self::exactly(2))->method('send')->with(self::callback(static fn ($message) => $message->to === $email))->willReturn(true);
        $command = new \App\OneC\Command\NotifyOverdueCommand($db, $companies, new \App\Notification\Service\NotificationRouter([$sender]));
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame(0, $tester->execute([]));
        self::assertSame(0, $tester->execute([]));
        $db->update('onec_connection', ['status' => 'connected'], ['id' => $id]);
        $body = (string) file_get_contents(__DIR__.'/../../../src/OneC/Contract/v1/examples/package_part.json');
        $client->request('POST', '/api/onec/v1/packages', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: $body);
        self::assertResponseIsSuccessful();
        self::getContainer()->get(ImportPackageHandler::class)(new ImportPackage($company, $id, json_decode($body, true, flags: \JSON_THROW_ON_ERROR)['package_id']));
        self::assertFalse($this->json($client, $url)['exchange'][0]['overdue']);
        $db->executeStatement("UPDATE onec_exchange SET success_at = now() - interval '25 hours' WHERE connection_id = ?", [$id]);
        self::assertSame(0, $tester->execute([]));
        $this->put($client, $auto, ['allowed' => false], 204);
        self::assertFalse($this->json($client, $url)['exchange'][0]['overdue']);
    }

    private const ORG = '23c15967-e31e-49bb-afa7-8441c7784b63';
    // Вариант и версия не по RFC 9562: 1С отдаёт и такие GUID.
    private const INVOICE = '29b49210-1111-0000-0000-000000000001';

    public function testInvoicesCarryRowsTotalsAndPageCount(): void
    {
        $client = self::createClient();
        [$id, $company] = $this->connection($client);
        $documents = [
            $this->invoice(['guid' => self::INVOICE, 'number' => '17', 'status' => 'partially_paid', 'paid_amount' => '40.00', 'counterparty' => (object) ['name' => 'ООО Покупатель'], 'date' => '2026-10-30']),
            $this->invoice(['number' => null, 'currency' => null, 'posted' => false, 'date' => '2026-10-29']),
            $this->invoice(['status' => 'cancelled', 'date' => '2026-10-28']),
        ];
        for ($i = 0; $i < 25; ++$i) {
            $documents[] = $this->invoice(['status' => 'paid', 'paid_amount' => '100.00']);
        }
        $this->import($company, $id, $documents);
        $url = '/api/onec/connections/'.$id.'/invoices';

        $page = $this->json($client, $url);
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame([27, 1, 25], [$page['total'], $page['page'], $page['limit']]);
        self::assertCount(25, $page['items']);
        self::assertSame([
            'organization_id' => self::ORG, 'id' => self::INVOICE, 'number' => '17', 'date' => '2026-10-30', 'due_date' => '2026-10-02',
            'counterparty' => 'ООО Покупатель', 'amount' => '100.00', 'currency' => 'RUB', 'paid_amount' => '40.00', 'status' => 'partially_paid', 'posted' => true,
        ], $page['items'][0]);
        self::assertSame([null, null, null, null, 'unknown', false], array_map(static fn (string $key) => $page['items'][1][$key], ['number', 'counterparty', 'currency', 'paid_amount', 'status', 'posted']));
        self::assertSame(['RUB', '2600.00', '2540.00', '60.00', '60.00', 0], array_values($page['totals'][0]));

        self::assertCount(2, $this->json($client, $url.'?page=2')['items']);
        $beyond = $this->json($client, $url.'?page=9');
        self::assertSame([[], 27], [$beyond['items'], $beyond['total']]);
        self::assertSame(28, $this->json($client, $url.'?cancelled=1')['total']);
        self::assertSame('cancelled', $this->json($client, $url.'?cancelled=1')['items'][2]['status']);
        self::assertSame(1, $this->json($client, $url.'?status=partially_paid')['total']);
        foreach (['?status=bogus', '?page=0', '?page=abc'] as $query) {
            self::assertSame('validation_failed', $this->json($client, $url.$query, 422)['error']['code'], $query);
        }
    }

    public function testInvoiceCardCarriesOriginalLines(): void
    {
        $client = self::createClient();
        [$id, $company] = $this->connection($client);
        $this->import($company, $id, [$this->invoice(['guid' => self::INVOICE, 'number' => '17', 'vat_amount' => '16.67', 'items' => [
            (object) ['line_no' => 1, 'nomenclature' => (object) ['name' => 'Кофе'], 'content' => null, 'unit' => (object) ['name' => 'шт'], 'quantity' => '1.250', 'price' => '80.00', 'amount' => '100.00', 'vat_rate' => '20%', 'vat_amount' => '16.67'],
            (object) ['line_no' => 2, 'nomenclature' => null, 'content' => 'Доставка', 'unit' => null, 'quantity' => null, 'price' => null, 'amount' => null],
        ]])]);
        $url = '/api/onec/connections/'.$id.'/invoices/'.self::ORG.'/';

        $card = $this->json($client, $url.self::INVOICE);
        self::assertSame(['17', '16.67', 'unknown'], [$card['invoice']['number'], $card['vat_amount'], $card['invoice']['status']]);
        self::assertSame([
            ['line_no' => 1, 'name' => 'Кофе', 'content' => null, 'unit' => 'шт', 'quantity' => '1.250', 'price' => '80.00', 'amount' => '100.00', 'vat_rate' => '20%', 'vat_amount' => '16.67'],
            ['line_no' => 2, 'name' => null, 'content' => 'Доставка', 'unit' => null, 'quantity' => null, 'price' => null, 'amount' => null, 'vat_rate' => null, 'vat_amount' => null],
        ], $card['items']);
        self::assertSame('not_found', $this->json($client, $url.Uuid::uuid4()->toString(), 404)['error']['code']);
    }

    public function testStatementsShowReconciliationOfEachAccount(): void
    {
        $client = self::createClient();
        [$id, $company, $token] = $this->connection($client);
        $url = '/api/onec/connections/'.$id.'/statements';
        self::assertSame(['items' => []], $this->json($client, $url));

        $examples = __DIR__.'/../../../src/OneC/Contract/v1/examples/';
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $client->request('POST', '/api/onec/v1/handshake', server: $headers, content: (string) file_get_contents($examples.'handshake_request.json'));
        self::assertResponseIsSuccessful();
        $this->em()->getConnection()->executeStatement('UPDATE onec_organization SET export_allowed = TRUE WHERE connection_id = ?', [$id]);
        $statement = json_decode((string) file_get_contents($examples.'bank_statements.json'), true, flags: \JSON_THROW_ON_ERROR);
        $client->jsonRequest('POST', '/api/onec/v1/packages', $statement, $headers);
        self::assertResponseIsSuccessful();

        $waiting = $this->json($client, $url)['items'][0];
        self::assertSame(['pending', null, null], [$waiting['state'], $waiting['error'], $waiting['result']]);
        self::assertFalse($waiting['accounts'][0]['reconciled']);

        self::getContainer()->get(ImportPackageHandler::class)(new ImportPackage($company, $id, $statement['package_id']));
        self::assertSame([
            'package_id' => $statement['package_id'], 'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'state' => 'processed', 'error' => null,
            'result' => ['created' => 0, 'duplicates' => 0, 'skipped' => 0, 'unlinked' => 1, 'errors' => 0],
            'accounts' => [[
                'id' => '29b49210-1111-4000-8000-000000000004', 'number' => '40702810900000000001', 'currency' => 'RUB',
                'onec_opening' => '0.00', 'onec_closing' => '105.50', 'dds_opening' => null, 'dds_closing' => null,
                'delta_opening' => null, 'delta_closing' => null, 'reconciled' => true, 'money_account_id' => null,
            ]],
        ], $this->json($client, $url)['items'][0]);

        // Привязанный счёт: остатки ДДС, разница и ссылка на операции не перепутаны.
        $guid = '29b49210-1111-4000-8000-000000000004';
        $this->importResult($id, ['created' => 1, 'reconciliation' => [$guid => [
            'money_account_id' => self::ORG, 'opening' => '1.00', 'closing' => '2.00', 'opening_delta' => '-1.00', 'closing_delta' => '103.50',
        ]]]);
        $linked = $this->json($client, $url)['items'][0];
        self::assertSame(1, $linked['result']['created']);
        self::assertSame(['1.00', '2.00', '-1.00', '103.50', true, self::ORG], array_slice(array_values($linked['accounts'][0]), 5));

        $this->importResult($id, ['error' => 'Не удалось обработать пакет.']);
        $failed = $this->json($client, $url)['items'][0];
        self::assertSame(['failed', 'Не удалось обработать пакет.', null], [$failed['state'], $failed['error'], $failed['result']]);

        $this->importResult($id, null);
        $this->em()->getConnection()->executeStatement('UPDATE onec_package SET parts_total = 2 WHERE connection_id = ?', [$id]);
        self::assertSame('receiving', $this->json($client, $url)['items'][0]['state']);
    }

    public function testConnectionCardAndBankAccountLink(): void
    {
        $client = self::createClient();
        [$id, $company, $token] = $this->connection($client);
        $url = '/api/onec/connections/'.$id;
        $empty = $this->json($client, $url);
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame(['pending', 'Ждёт рукопожатия', false, null, null, null, null, null, false, null, null], array_values($empty['connection']));
        self::assertSame([[], [], [], []], [$empty['organizations'], $empty['bank_accounts'], $empty['money_accounts'], $empty['packages']]);

        $examples = __DIR__.'/../../../src/OneC/Contract/v1/examples/';
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $client->request('POST', '/api/onec/v1/handshake', server: $headers, content: (string) file_get_contents($examples.'handshake_request.json'));
        self::assertResponseIsSuccessful();
        $owner = $this->em()->find(Company::class, $company);
        self::assertNotNull($owner);
        $accounts = [];
        foreach (['Расчётный' => 'RUB', 'Долларовый' => 'USD'] as $name => $currency) {
            $accounts[$currency] = Uuid::uuid7()->toString();
            $this->em()->persist(MoneyAccountBuilder::aMoneyAccount()->withId($accounts[$currency])->forCompany($owner)->withName($name)->withCurrency($currency)->build());
        }
        $this->em()->flush();

        $card = $this->json($client, $url);
        self::assertSame(['connected', true], [$card['connection']['status'], $card['connection']['stale']]);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $card['connection']['last_handshake_at']);
        self::assertSame([['Расчётный', 'RUB']], array_map(static fn (array $item): array => [$item['name'], $item['currency']], $card['money_accounts']), 'Только валюты банковских счетов.');
        self::assertNull($card['bank_accounts'][0]['money_account_id']);

        $link = $url.'/bank-accounts/'.$card['bank_accounts'][0]['id'].'/link';
        self::assertSame('validation_failed', $this->put($client, $link, [], 422)['error']['code'], 'Пропущенное поле не снимает привязку.');
        self::assertSame('validation_failed', $this->put($client, $link, ['money_account_id' => 'x'], 422)['error']['code']);
        $rejected = $this->put($client, $link, ['money_account_id' => $accounts['USD']], 422)['error'];
        self::assertSame(['link_rejected', 'Выберите активный денежный счёт в той же валюте без подключения к банку.'], [$rejected['code'], $rejected['message']]);
        $this->put($client, $link, ['money_account_id' => $accounts['RUB']], 204);
        self::assertSame($accounts['RUB'], $this->json($client, $url)['bank_accounts'][0]['money_account_id']);
        $this->put($client, $link, ['money_account_id' => null], 204);
        self::assertNull($this->json($client, $url)['bank_accounts'][0]['money_account_id']);
        self::assertSame('not_found', $this->put($client, $url.'/bank-accounts/'.self::INVOICE.'/link', ['money_account_id' => null], 404)['error']['code']);

        // Отказ в привязке закрыл EntityManager.
        self::getContainer()->get('doctrine')->resetManager();
        $this->connection($client);
        $this->put($client, $link, ['money_account_id' => null], 404);
    }

    public function testCardShowsPackageResultAndRawPart(): void
    {
        $client = self::createClient();
        [$id, , $token] = $this->connection($client);
        $examples = __DIR__.'/../../../src/OneC/Contract/v1/examples/';
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $client->request('POST', '/api/onec/v1/handshake', server: $headers, content: (string) file_get_contents($examples.'handshake_request.json'));
        $this->em()->getConnection()->executeStatement('UPDATE onec_organization SET export_allowed = TRUE WHERE connection_id = ?', [$id]);
        $client->request('POST', '/api/onec/v1/packages', server: $headers, content: (string) file_get_contents($examples.'package_part.json'));
        self::assertResponseIsSuccessful();
        $url = '/api/onec/connections/'.$id;

        $this->importResult($id, ['applied' => 3, 'cancelled' => 1, 'errors' => 2]);
        $package = $this->json($client, $url)['packages'][0];
        self::assertSame(['invoices', 'processed', null], [$package['kind'], $package['state'], $package['error']]);
        self::assertSame(['applied' => 3, 'cancelled' => 1, 'created' => 0, 'duplicates' => 0, 'skipped' => 0, 'unlinked' => 0, 'errors' => 2, 'updated' => 0, 'deactivated' => 0, 'restored' => 0, 'stale' => 0, 'conflicts' => 0, 'missing' => 0, 'matched' => 0], $package['result']);
        $client->request('GET', '/onec/packages/'.$package['parts'][0]['id'].'/raw');
        self::assertResponseIsSuccessful();

        $this->importResult($id, ['error' => 'Сбой.']);
        $package = $this->json($client, $url)['packages'][0];
        self::assertSame(['failed', 'Сбой.', null], [$package['state'], $package['error'], $package['result']]);
    }

    public function testDisabledModuleClosesEveryEndpoint(): void
    {
        $client = self::createClient();
        [$id, $company] = $this->connection($client);
        $owner = $this->em()->getConnection()->fetchOne('SELECT created_by_user_id FROM onec_connection WHERE id = ?', [$id]);
        self::getContainer()->get(CompanyModules::class)->replace($company, ['onec'], (string) $owner);

        foreach (['', '/invoices', '/invoices/'.self::ORG.'/'.self::INVOICE, '/statements'] as $path) {
            self::assertSame('access_denied', $this->json($client, '/api/onec/connections/'.$id.$path, 403)['error']['code'], $path);
        }
        foreach (['POST' => ['/token', '/disable'], 'PUT' => ['/organizations/'.self::ORG.'/export', '/bank-accounts/'.self::ORG.'/link']] as $method => $paths) {
            foreach ($paths as $path) {
                $client->jsonRequest($method, '/api/onec/connections/'.$id.$path, ['allowed' => true, 'money_account_id' => null], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
                self::assertResponseStatusCodeSame(403, $path);
                self::assertStringContainsString('access_denied', (string) $client->getResponse()->getContent(), $path);
            }
        }
    }

    public function testForeignConnectionIsNotFoundOnEveryEndpoint(): void
    {
        $client = self::createClient();
        [$id, $company] = $this->connection($client);
        $this->import($company, $id, [$this->invoice(['guid' => self::INVOICE])]);
        [$own] = $this->connection($client);

        foreach (['', '/invoices', '/invoices/'.self::ORG.'/'.self::INVOICE, '/statements'] as $path) {
            self::assertSame('not_found', $this->json($client, '/api/onec/connections/'.$id.$path, 404)['error']['code'], $path);
        }
        $client->request('POST', '/api/onec/connections/'.$id.'/movements/'.self::ORG.'/'.self::INVOICE.'/'.Uuid::uuid7()->toString().'/apply',
            server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
        self::assertResponseStatusCodeSame(404);
        // Своё подключение не открывает чужой счёт.
        $this->json($client, '/api/onec/connections/'.$own.'/invoices/'.self::ORG.'/'.self::INVOICE, 404);
    }

    /** @return array{string, string, string} подключение, компания, токен; вход — владельцем компании */
    private function connection(KernelBrowser $client): array
    {
        $ownerId = Uuid::uuid7()->toString();
        $owner = UserBuilder::aUser()->withId($ownerId)->withEmail($ownerId.'@example.test')->build();
        $companyId = Uuid::uuid7()->toString();
        $this->em()->persist($owner);
        $this->em()->persist(CompanyBuilder::aCompany()->withId($companyId)->withOwner($owner)->build());
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $companyId);
        $id = Uuid::uuid7()->toString();

        return [$id, $companyId, self::getContainer()->get(CreateConnectionAction::class)($id, $companyId, $ownerId, 'База')];
    }

    /** @param array<string, mixed> $values */
    private function invoice(array $values): \stdClass
    {
        return (object) ($values + [
            'guid' => Uuid::uuid7()->toString(), 'organization_guid' => self::ORG, 'date' => '2026-10-01', 'amount' => '100.00',
            'currency' => 'RUB', 'posted' => true, 'deletion_mark' => false, 'due_date' => '2026-10-02', 'items' => [],
        ]);
    }

    /** @param array<string, mixed>|null $result */
    private function importResult(string $connection, ?array $result): void
    {
        $this->em()->getConnection()->executeStatement(
            'UPDATE onec_package SET import_result = CAST(? AS jsonb) WHERE connection_id = ?',
            [null === $result ? null : json_encode($result, \JSON_THROW_ON_ERROR), $connection],
        );
    }

    /** @param list<\stdClass> $documents */
    private function import(string $company, string $connection, array $documents): void
    {
        $this->em()->wrapInTransaction(fn () => self::getContainer()->get(CustomerInvoiceFacade::class)->applySnapshot(
            $company, 'onec', $connection, [self::ORG], '2026-10-01', '2026-10-31', '2026-11-01T10:00:00Z', [$documents], true,
        ));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function put(KernelBrowser $client, string $url, array $body, int $status): array
    {
        $client->jsonRequest('PUT', $url, $body, ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
        self::assertResponseStatusCodeSame($status);

        return 204 === $status ? [] : json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function json(KernelBrowser $client, string $url, int $status = 200): array
    {
        $client->request('GET', $url);
        self::assertResponseStatusCodeSame($status, $url);

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
