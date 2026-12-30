<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller\Import;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Import\CashFileImportJob;
use App\Cash\Entity\Import\CashFileImportProfile;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Shared\Service\Storage\ObjectStorageInterface;
use App\Tests\Support\Cash\CashImportApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class CashFileDescriptionPreviewTest extends WebTestCaseBase
{
    use CashImportApi;

    public function testExplicitSelectionAndRepeatedConfirmationUseSameJob(): void
    {
        [$client, $company] = $this->context();
        $preview = $this->preview($client);
        self::assertSame('Old description', $preview['items'][0]['operation']['description']);
        self::assertSame('New description', $preview['items'][0]['description']);
        self::assertFalse($preview['items'][0]['selected']);
        self::assertSame(1, $this->select($client, $preview, 'all')['selected_count']);
        self::assertTrue($this->preview($client)['items'][0]['selected']);

        $first = $this->commit($client, $preview);
        self::assertTrue($first['delivered']);
        self::assertSame($first, $this->commit($client, $preview), 'Повтор возвращает то же задание.');
        $job = $this->ok($client, 'GET', '/api/cash/import/file/jobs/'.$first['job_id']);
        self::assertSame(['queued', null], [$job['status'], $job['plan']]);
        $this->finish($first['job_id'], $company);
        $job = $this->ok($client, 'GET', '/api/cash/import/file/jobs/'.$first['job_id']);
        self::assertSame(['unchanged' => 0, 'not_selected' => 0, 'conflict' => 0, 'invalid' => 0], $job['plan']);

        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $owner = $company->getUser();
        self::assertInstanceOf(User::class, $owner);
        $managedOwner = $em->getReference(User::class, $owner->getId());
        self::assertInstanceOf(User::class, $managedOwner);
        $other = new Company(Uuid::uuid7()->toString(), $managedOwner);
        $other->setName('Other company');
        $em->persist($other);
        $em->flush();
        $this->setClientSessionValue($client, 'active_company_id', $other->getId());
        $this->fails($client, 404, 'cash_import_not_found', 'GET', '/api/cash/import/file/jobs/'.$first['job_id']);
    }

    public function testBlankFileDocumentDoesNotHideTheOperationOne(): void
    {
        [$client] = $this->context(blankDocument: true);
        $row = $this->preview($client)['items'][0];
        self::assertSame('101', $row['operation']['doc_number']);
        self::assertContains($row['doc_number'], [null, '']);
    }

    public function testLiteralZeroDescriptionAndDocumentAreKept(): void
    {
        [$client] = $this->context(zeroMetadata: true);
        $row = $this->preview($client)['items'][0];
        self::assertSame('0', $row['doc_number']);
        self::assertSame('0', $row['operation']['doc_number']);
        self::assertSame('0', $row['operation']['description']);
    }

    public function testSelectionRejectsCsrfAndUnavailableRow(): void
    {
        [$client] = $this->context();
        $preview = $this->preview($client);
        $body = ['plan_id' => $preview['plan_id'], 'visible' => [], 'selected' => [], 'operation' => 'all'];
        $client->jsonRequest('POST', '/api/cash/import/file/preview/selection', $body, ['HTTP_X_CSRF_TOKEN' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $this->fails($client, 403, 'access_denied', 'POST', '/api/cash/import/file/preview/selection', ['selected' => ['foreign-row'], 'operation' => 'page'] + $body);
        $this->fails($client, 403, 'access_denied', 'POST', '/api/cash/import/file/commit', ['plan_id' => $preview['plan_id'], 'visible' => [], 'selected' => ['foreign-row']]);
        self::assertSame(0, $this->preview($client)['selected_count']);
    }

    public function testUnsavedCheckboxesAreIncludedWhenStartingImport(): void
    {
        [$client] = $this->context();
        $preview = $this->preview($client);
        $rowId = $preview['items'][0]['row_id'];
        $this->commit($client, $preview, [$rowId], [$rowId]);
        self::assertSame([$rowId], $this->session($client)['selected_descriptions']);
    }

    public function testUncheckedVisibleRowIsRemovedFromSelection(): void
    {
        [$client] = $this->context();
        $preview = $this->preview($client);
        $this->select($client, $preview, 'all');
        self::assertSame(0, $this->select($client, $preview, 'page', [$preview['items'][0]['row_id']])['selected_count']);
        $this->select($client, $preview, 'all');
        self::assertSame(0, $this->select($client, $preview, 'none')['selected_count']);
    }

    public function testWholeFileSelectionSurvivesPaging(): void
    {
        [$client] = $this->context(100);
        $preview = $this->preview($client);
        self::assertSame([101, 50], [$preview['total'], count($preview['items'])]);
        self::assertNotContains('update_description', array_column($preview['items'], 'action'));
        $this->select($client, $preview, 'all');
        $last = $this->preview($client, '?page=3');
        self::assertSame([true], array_column($last['items'], 'selected'));
        $filtered = $this->preview($client, '?filter=update_description&page=3');
        self::assertSame([1, 1, 1], [$filtered['page'], $filtered['total'], count($filtered['items'])], 'Страница за концом отбора — последняя непустая.');
        $this->fails($client, 422, 'validation_failed', 'GET', '/api/cash/import/file/preview?filter=unknown');
    }

    public function testSavingIdenticalMappingClearsPreviousConsent(): void
    {
        [$client] = $this->context();
        $this->select($client, $this->preview($client), 'all');
        $payload = $this->session($client);
        self::assertCount(1, $payload['selected_descriptions']);
        $mapping = $payload['mapping'];
        $this->saveMapping($client, ['date' => 'Date', 'amount' => 'Amount', 'description' => 'Description', 'doc_number' => 'Document']);
        $payload = $this->session($client);
        self::assertSame($mapping, $payload['mapping']);
        self::assertArrayNotHasKey('description_plan', $payload);
        self::assertArrayNotHasKey('description_context', $payload);
        self::assertArrayNotHasKey('selected_descriptions', $payload);
        self::assertSame(0, $this->preview($client)['selected_count']);
    }

    public function testAnotherFileInSessionIsNotImportedFromStaleScreen(): void
    {
        [$client, $company] = $this->context();
        $preview = $this->preview($client);
        $key = $this->ok($client, 'GET', '/api/cash/import/file/mapping')['import_key'];
        // Во второй вкладке загрузили другой файл и открыли его предпросмотр.
        $this->replaceFile($client, "Date;Amount;Description;Document\n02.10.2026;-5.00;Another file;777\n");
        $this->fails($client, 409, 'cash_import_changed', 'PUT', '/api/cash/import/file/mapping', ['import_key' => $key, 'mapping' => ['date' => 'Date', 'amount' => 'Amount']]);
        $second = $this->preview($client);
        self::assertNotSame($preview['plan_id'], $second['plan_id']);
        $this->fails($client, 409, 'cash_import_changed', 'POST', '/api/cash/import/file/commit', ['plan_id' => $preview['plan_id'], 'visible' => [], 'selected' => []]);
        $this->fails($client, 409, 'cash_import_changed', 'POST', '/api/cash/import/file/preview/selection', ['plan_id' => $preview['plan_id'], 'visible' => [], 'selected' => [], 'operation' => 'all']);
        self::assertSame(0, $this->jobs($company));
        $this->commit($client, $second);
        self::assertSame(1, $this->jobs($company));
    }

    public function testCommittedPreviewLeadsToExistingResultWithoutDispatch(): void
    {
        [$client, $company] = $this->context();
        $preview = $this->preview($client);
        $jobId = $this->commit($client, $preview)['job_id'];
        $transport = static::getContainer()->get('messenger.transport.async_sync');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        self::assertCount(1, $transport->getSent());

        $client->request('GET', '/cash/import/file/preview');
        self::assertResponseRedirects('/cash/import/file/result/'.$jobId);
        $this->fails($client, 409, 'cash_import_started', 'GET', '/api/cash/import/file/preview');
        $this->fails($client, 409, 'cash_import_started', 'POST', '/api/cash/import/file/preview/selection', ['plan_id' => $preview['plan_id'], 'visible' => [], 'selected' => [], 'operation' => 'all']);

        $this->finish($jobId, $company);
        self::assertSame($jobId, $this->commit($client, $preview, ['r2'], ['r2'])['job_id']);
        // In-memory transports reset between browser requests; the repeat must send none.
        self::assertCount(0, $transport->getSent());
        self::assertSame('done', $this->ok($client, 'GET', '/api/cash/import/file/jobs/'.$jobId)['status']);
    }

    public function testDamagedPlanInvalidatesPreviewAndCommitWithoutServerError(): void
    {
        [$client, $company] = $this->context();
        $this->preview($client);
        $this->damagePlan($client, $company);
        $this->fails($client, 409, 'cash_import_changed', 'GET', '/api/cash/import/file/preview');
        self::assertArrayNotHasKey('description_plan', $this->session($client));
        $preview = $this->preview($client);
        $this->damagePlan($client, $company);
        $this->fails($client, 409, 'cash_import_changed', 'POST', '/api/cash/import/file/commit', ['plan_id' => $preview['plan_id'], 'visible' => [], 'selected' => []]);
        self::assertArrayNotHasKey('description_plan', $this->session($client));
    }

    public function testResultSurvivesDamagedPlan(): void
    {
        [$client, $company] = $this->context();
        $jobId = $this->commit($client, $this->preview($client))['job_id'];
        $this->finish($jobId, $company);
        self::assertNotNull($this->ok($client, 'GET', '/api/cash/import/file/jobs/'.$jobId)['plan']);
        $this->damagePlan($client, $company);
        $job = $this->ok($client, 'GET', '/api/cash/import/file/jobs/'.$jobId);
        self::assertSame(['done', null], [$job['status'], $job['plan']]);
    }

    public function testChangedConfirmationWithoutSessionMarkerFailsGracefully(): void
    {
        [$client, $company] = $this->context();
        $preview = $this->preview($client);
        $this->commit($client, $preview);
        $payload = $this->session($client);
        unset($payload['committed_job_id']);
        $this->setClientSessionValue($client, 'cash_file_import', $payload);
        $this->fails($client, 409, 'cash_import_changed', 'POST', '/api/cash/import/file/commit', ['plan_id' => $preview['plan_id'], 'visible' => ['r2'], 'selected' => ['r2']]);
        self::assertArrayNotHasKey('description_plan', $this->session($client));
        self::assertSame(1, $this->jobs($company));
    }

    public function testMissingAmountDraftCannotBePreviewedOrConfirmed(): void
    {
        [$client, $company] = $this->context();
        $preview = $this->preview($client);
        $payload = $this->session($client);
        $payload['mapping']['amount'] = null;
        $payload['mapping']['inflow'] = null;
        $payload['mapping']['outflow'] = null;
        $this->setClientSessionValue($client, 'cash_file_import', $payload);
        $this->fails($client, 409, 'cash_import_mapping_required', 'POST', '/api/cash/import/file/commit', ['plan_id' => $preview['plan_id'], 'visible' => [], 'selected' => []]);
        $this->fails($client, 409, 'cash_import_mapping_required', 'GET', '/api/cash/import/file/preview');
        self::assertSame(0, $this->jobs($company));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directionalProfiles')]
    public function testOneSidedProfilePreservesNormalizerDirectionAndAmount(string $field, bool $withAmount): void
    {
        [$client, $company] = $this->context();
        $project = new \App\Company\Entity\ProjectDirection(Uuid::uuid7()->toString(), $company, 'Общий', \App\Company\Entity\ProjectDirection::CODE_GENERAL);
        $center = new \App\Company\Entity\FinancialResponsibilityCenter((string) $company->getId(), \App\Company\Entity\FinancialResponsibilityCenter::CODE_GENERAL, \App\Company\Entity\FinancialResponsibilityCenter::NAME_GENERAL);
        $mapping = ['date' => 'Date', $field => 'inflow' === $field ? 'Credit' : 'Debit', 'amount' => $withAmount ? 'Amount' : null, 'description' => 'Description'];
        $profile = new CashFileImportProfile(Uuid::uuid7()->toString(), $company, 'Directional profile', $mapping);
        foreach ([$project, $center, new \App\Company\Entity\FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center), $profile] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->replaceFile($client, "Date;Amount;Credit;Debit;Description\n01.10.2026;-999;100;200;Directional import\n", 'directional.csv');
        // Применение профиля — его колонки уходят с формой.
        $this->saveMapping($client, $this->ok($client, 'GET', '/api/cash/import/file/mapping')['profiles'][0]['mapping']);
        $preview = $this->preview($client);
        self::assertSame(1, $preview['total']);
        $row = $preview['items'][0];
        self::assertSame(['create', []], [$row['action'], $row['errors']]);
        self::assertSame('inflow' === $field ? ['INFLOW', '100.00'] : ['OUTFLOW', '200.00'], [$row['direction'], $row['amount']]);
        $jobId = $this->commit($client, $preview)['job_id'];
        self::getContainer()->get(\App\Cash\MessageHandler\Import\CashFileImportHandler::class)(new \App\Cash\Message\Import\CashFileImportMessage($jobId));
        $job = $this->ok($client, 'GET', '/api/cash/import/file/jobs/'.$jobId);
        self::assertSame(['done', 1], [$job['status'], $job['created']]);
        $stored = $this->em()->getConnection()->fetchAssociative('SELECT amount, direction FROM cash_transaction WHERE company_id = :company AND description = :description', ['company' => $company->getId(), 'description' => 'Directional import']);
        self::assertIsArray($stored);
        self::assertSame($row['amount'], $stored['amount']);
        self::assertSame($row['direction'], $stored['direction']);
    }

    /** @return iterable<array{string, bool}> */
    public static function directionalProfiles(): iterable
    {
        yield ['inflow', false];
        yield ['outflow', false];
        yield ['inflow', true];
        yield ['outflow', true];
    }

    public function testDispatchFailureKeepsQueuedJobAndCommittedSessionForRecovery(): void
    {
        [$client, $company] = $this->context();
        $transport = $this->createMock(\Symfony\Component\Messenger\Transport\TransportInterface::class);
        $transport->expects(self::once())->method('send')->willThrowException(new \Symfony\Component\Messenger\Exception\TransportException('Synthetic delivery failure.'));
        $client->getContainer()->set('messenger.transport.async_sync', $transport);
        $preview = $this->preview($client);
        $result = $this->commit($client, $preview);
        self::assertFalse($result['delivered']);
        self::assertSame($result['job_id'], $this->session($client)['committed_job_id']);
        self::assertSame('queued', $this->em()->getConnection()->fetchOne('SELECT status FROM cash_file_import_jobs WHERE id = :id', ['id' => $result['job_id']]));
        self::assertSame($result, $this->commit($client, $preview), 'Повтор сохраняет предупреждение об очереди.');
        self::assertSame(1, $this->jobs($company));
    }

    /** @return array<string, mixed> */
    private function preview(KernelBrowser $client, string $query = ''): array
    {
        return $this->ok($client, 'GET', '/api/cash/import/file/preview'.$query);
    }

    /**
     * @param array<string, mixed> $preview
     * @param list<string> $visible
     * @param list<string> $selected
     *
     * @return array<string, mixed>
     */
    private function select(KernelBrowser $client, array $preview, string $operation, array $visible = [], array $selected = []): array
    {
        return $this->ok($client, 'POST', '/api/cash/import/file/preview/selection', ['plan_id' => $preview['plan_id'], 'visible' => $visible, 'selected' => $selected, 'operation' => $operation]);
    }

    /**
     * @param array<string, mixed> $preview
     * @param list<string> $visible
     * @param list<string> $selected
     *
     * @return array<string, mixed>
     */
    private function commit(KernelBrowser $client, array $preview, array $visible = [], array $selected = []): array
    {
        return $this->ok($client, 'POST', '/api/cash/import/file/commit', ['plan_id' => $preview['plan_id'], 'visible' => $visible, 'selected' => $selected]);
    }

    /** @param array<string, string|null> $mapping */
    private function saveMapping(KernelBrowser $client, array $mapping): void
    {
        $key = $this->ok($client, 'GET', '/api/cash/import/file/mapping')['import_key'];
        $this->api($client, 'PUT', '/api/cash/import/file/mapping', ['import_key' => $key, 'mapping' => $mapping]);
        self::assertResponseStatusCodeSame(204);
    }

    private function replaceFile(KernelBrowser $client, string $csv, string $name = 'second.csv'): void
    {
        $payload = $this->session($client);
        $hash = hash('sha256', $csv);
        self::getContainer()->get(ObjectStorageInterface::class)->write('cash-file-imports/'.$hash.'.csv', $csv);
        $this->setClientSessionValue($client, 'cash_file_import', ['company_id' => $payload['company_id'], 'account_id' => $payload['account_id'], 'stored_ext' => 'csv', 'mapping' => $payload['mapping'], 'file_hash' => $hash, 'file_name' => $name]);
    }

    /** @return array<string, mixed> */
    private function session(KernelBrowser $client): array
    {
        $client->request('GET', '/cash/import/file/profiles');
        $payload = $client->getRequest()->getSession()->get('cash_file_import');
        self::assertIsArray($payload);

        return $payload;
    }

    private function finish(string $jobId, Company $company): void
    {
        $job = $this->em()->getRepository(CashFileImportJob::class)->findOneBy(['id' => $jobId, 'company' => $company->getId()]);
        self::assertInstanceOf(CashFileImportJob::class, $job);
        $job->finishOk();
        $this->em()->flush();
    }

    private function jobs(Company $company): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_file_import_jobs WHERE company_id = :company', ['company' => $company->getId()]);
    }

    private function damagePlan(KernelBrowser $client, Company $company): void
    {
        $payload = $this->session($client);
        static::getContainer()->get(ObjectStorageInterface::class)->write('cash-file-plans/'.$company->getId().'/'.$payload['description_plan'].'.json', '{}');
    }

    /** @return array{KernelBrowser, Company} */
    private function context(int $prefixRows = 0, bool $blankDocument = false, bool $zeroMetadata = false): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $user = new User(Uuid::uuid7()->toString());
        $user->setEmail('description-preview-'.Uuid::uuid7()->toString().'@example.test');
        $user->setPassword('unused');
        $company = new Company(Uuid::uuid7()->toString(), $user);
        $company->setName('Description preview');
        $account = new MoneyAccount(Uuid::uuid7()->toString(), $company, MoneyAccountType::CASH, 'Cash', 'RUB');
        $transaction = new CashTransaction(Uuid::uuid7()->toString(), $company, $account, CashDirection::OUTFLOW, '100.00', 'RUB', new \DateTimeImmutable('2026-10-01'));
        $transaction->setDescription($zeroMetadata ? '0' : 'Old description');
        $transaction->setDocNumber($zeroMetadata ? '0' : '101');
        foreach ([$user, $company, $account, $transaction] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $csv = "Date;Amount;Description;Document\n";
        for ($index = 0; $index < $prefixRows; ++$index) {
            $csv .= '01.10.2026;-100.00;Other;N'.$index."\n";
        }
        $csv .= '01.10.2026;-100.00;New description;'.($blankDocument ? '' : ($zeroMetadata ? '0' : '101'))."\n";
        $hash = hash('sha256', $csv);
        static::getContainer()->get(ObjectStorageInterface::class)->write('cash-file-imports/'.$hash.'.csv', $csv);
        $this->setClientSessionValue($client, 'cash_file_import', [
            'company_id' => $company->getId(),
            'file_hash' => $hash, 'file_name' => 'preview.csv', 'stored_ext' => 'csv', 'account_id' => $account->getId(),
            'mapping' => ['date' => 'Date', 'amount' => 'Amount', 'inflow' => null, 'outflow' => null, 'counterparty' => null, 'description' => 'Description', 'currency' => null, 'doc_number' => 'Document'],
        ]);

        return [$client, $company];
    }
}
