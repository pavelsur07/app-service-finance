<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller\Import;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Import\CashFileImportProfile;
use App\Shared\Service\Storage\ObjectStorageInterface;
use App\Shared\Service\Storage\StoredObject;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Cash\CashImportApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class CashFileImportValidationTest extends WebTestCaseBase
{
    use CashImportApi;

    #[DataProvider('incompatibleStates')]
    public function testIncompatibleSessionIsResetBeforeAnyStorageAccess(string $endpoint, string $mode): void
    {
        [$client, $account, $other] = $this->context();
        $storage = $this->storage($client);
        $payload = ['company_id' => $account->getCompany()->getId(), 'account_id' => $account->getId(), 'file_hash' => str_repeat('a', 64), 'stored_ext' => 'csv', 'mapping' => ['date' => 'date', 'amount' => 'amount']];
        if ('legacy' === $mode) {
            unset($payload['company_id']);
        } elseif ('foreign-account' === $mode) {
            $payload['account_id'] = $other->getId();
        } else {
            $this->setClientSessionValue($client, 'active_company_id', $other->getCompany()->getId());
        }
        if ('committed' === $mode) {
            $payload['committed_job_id'] = Uuid::uuid7()->toString();
        }
        $this->setClientSessionValue($client, 'cash_file_import', $payload);
        match ($endpoint) {
            'commit' => $this->fails($client, 409, 'cash_import_lost', 'POST', '/api/cash/import/file/commit', ['plan_id' => 'any', 'visible' => [], 'selected' => []]),
            'selection' => $this->fails($client, 409, 'cash_import_lost', 'POST', '/api/cash/import/file/preview/selection', ['plan_id' => 'any', 'visible' => [], 'selected' => [], 'operation' => 'all']),
            'mapping-save' => $this->fails($client, 409, 'cash_import_lost', 'PUT', '/api/cash/import/file/mapping', ['import_key' => 'any', 'mapping' => ['date' => 'date', 'amount' => 'amount']]),
            default => $this->fails($client, 409, 'cash_import_lost', 'GET', '/api/cash/import/file/'.$endpoint),
        };
        self::assertSame([], $storage->calls);
        self::assertFalse($client->getRequest()->getSession()->has('cash_file_import'));
    }

    /** @return iterable<array{string, string}> */
    public static function incompatibleStates(): iterable
    {
        foreach (['mapping', 'mapping-save', 'preview', 'selection', 'commit'] as $endpoint) {
            foreach (['switch', 'legacy', 'foreign-account', 'committed'] as $mode) {
                yield $endpoint.' '.$mode => [$endpoint, $mode];
            }
        }
    }

    #[DataProvider('invalidUploads')]
    public function testInvalidUploadDoesNotReachStorage(string $filename, string $contents, int $error): void
    {
        [$client, $account] = $this->context();
        $storage = $this->storage($client);
        $path = tempnam(sys_get_temp_dir(), 'cash-validation-');
        self::assertIsString($path);
        file_put_contents($path, $contents);
        try {
            $failure = $this->uploadImport($client, '/api/cash/import/file', new UploadedFile($path, $filename, null, $error, true), ['money_account_id' => (string) $account->getId()]);
            self::assertSame([422, 'cash_import_file_invalid'], [$client->getResponse()->getStatusCode(), $failure['code'] ?? null]);
            self::assertSame([], $storage->calls);
            self::assertFalse($client->getRequest()->getSession()->has('cash_file_import'));
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /** @return iterable<array{string, string, int}> */
    public static function invalidUploads(): iterable
    {
        yield 'TXT' => ['statement.txt', "date;amount\n2026-11-01;10", \UPLOAD_ERR_OK];
        yield 'damaged XLSX' => ['statement.xlsx', 'not a ZIP workbook', \UPLOAD_ERR_OK];
        yield 'empty' => ['statement.csv', '', \UPLOAD_ERR_OK];
        yield 'failed upload' => ['statement.csv', 'partial', \UPLOAD_ERR_PARTIAL];
    }

    /** @param array<string, mixed> $mapping */
    #[DataProvider('invalidMappings')]
    public function testMalformedProfileMappingIsRejected(array $mapping): void
    {
        [$client, $account] = $this->context();
        $this->fails($client, 422, 'cash_import_mapping_invalid', 'POST', '/api/cash/import/profiles', ['name' => 'Draft', 'mapping' => $mapping]);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_file_import_profile WHERE company_id = :id', ['id' => $account->getCompany()->getId()]));
    }

    /** @return iterable<array{array<string, mixed>}> */
    public static function invalidMappings(): iterable
    {
        yield 'nested array' => [['date' => []]];
        yield 'nested object' => [['date' => ['column' => 'A']]];
        yield 'integer' => [['amount' => 12]];
        yield 'unknown key' => [['unknown' => 'A']];
    }

    public function testIncompleteMappingDraftIsAProfileButNotAnImport(): void
    {
        [$client, $account] = $this->context();
        $id = $this->ok($client, 'POST', '/api/cash/import/profiles', ['name' => ' Partial ', 'mapping' => ['description' => 'Purpose']])['id'];
        $saved = $this->ok($client, 'GET', '/api/cash/import/profiles/'.$id);
        self::assertSame('Partial', $saved['name']);
        self::assertSame('Purpose', $saved['mapping']['description']);
        self::assertNull($saved['mapping']['date']);

        $payload = ['company_id' => $account->getCompany()->getId(), 'account_id' => $account->getId(), 'file_hash' => str_repeat('a', 64)];
        $this->setClientSessionValue($client, 'cash_file_import', $payload);
        $key = hash('sha256', $account->getId().'|'.$payload['file_hash']);
        foreach ([['description' => 'Purpose'], ['date' => 'Date'], ['amount' => 'Amount']] as $mapping) {
            $this->fails($client, 422, 'cash_import_mapping_invalid', 'PUT', '/api/cash/import/file/mapping', ['import_key' => $key, 'mapping' => $mapping]);
        }
        self::assertSame($payload, $client->getRequest()->getSession()->get('cash_file_import'));
    }

    public function testProfileListIsPaged(): void
    {
        [$client, $account] = $this->context();
        for ($i = 0; $i < 51; ++$i) {
            $this->em()->persist(new CashFileImportProfile(Uuid::uuid7()->toString(), $account->getCompany(), sprintf('Profile %02d', $i)));
        }
        $this->em()->flush();
        $first = $this->ok($client, 'GET', '/api/cash/import/profiles');
        $second = $this->ok($client, 'GET', '/api/cash/import/profiles?page=2');
        self::assertSame([51, 50, 1], [$second['total'], count($first['items']), count($second['items'])]);
        self::assertNotContains($second['items'][0]['id'], array_column($first['items'], 'id'));
    }

    public function testProfileKeepsUnusedOptionsAndIsDeleted(): void
    {
        [$client, $account] = $this->context();
        $profile = new CashFileImportProfile(Uuid::uuid7()->toString(), $account->getCompany(), 'Old', ['date' => 'A'], ['legacy' => true]);
        $this->em()->persist($profile);
        $this->em()->flush();
        $url = '/api/cash/import/profiles/'.$profile->getId();
        $error = $this->fails($client, 422, 'validation_failed', 'PUT', $url, ['name' => '  ', 'mapping' => []]);
        self::assertSame(['name' => 'Укажите название профиля.'], $error['fields']);
        $this->ok($client, 'PUT', $url, ['name' => 'New', 'mapping' => ['date' => 'B', 'amount' => 'C', 'inflow' => 'D']]);
        $this->em()->clear();
        $profile = $this->em()->getRepository(CashFileImportProfile::class)->findOneBy(['id' => $profile->getId(), 'company' => $account->getCompany()->getId()]);
        self::assertInstanceOf(CashFileImportProfile::class, $profile);
        self::assertSame(['New', ['legacy' => true]], [$profile->getName(), $profile->getOptions()]);
        self::assertNull($profile->getMapping()['amount'], 'При колонке прихода «Сумма» не используется.');
        $this->ok($client, 'DELETE', $url);
        $this->fails($client, 404, 'cash_import_not_found', 'GET', $url);
    }

    #[DataProvider('invalidDates')]
    public function testBadJournalDatesReturnFilterError(string $from, string $to): void
    {
        [$client] = $this->context();
        $this->fails($client, 422, 'validation_failed', 'GET', '/api/cash/import/logs?'.http_build_query(['date_from' => $from, 'date_to' => $to]));
    }

    /** @return iterable<array{string, string}> */
    public static function invalidDates(): iterable
    {
        yield 'text' => ['not-a-date', ''];
        yield 'impossible' => ['2026-02-30', ''];
        yield 'year zero' => ['0000-01-01', ''];
        yield 'zero byte' => ["2026-11-01\0", ''];
        yield 'trailing line break' => ["2026-11-01\n", ''];
        yield 'before year 2000' => ['0001-01-01', ''];
        yield 'reversed' => ['2026-11-10', '2026-11-01'];
    }

    public function testMalformedStoredProfileIsOfferedAsUnusable(): void
    {
        [$client, $account] = $this->context();
        foreach (['Broken' => ['date' => []], 'Good' => ['date' => 'date']] as $name => $mapping) {
            $this->em()->persist(new CashFileImportProfile(Uuid::uuid7()->toString(), $account->getCompany(), $name, $mapping));
        }
        $this->em()->flush();
        $csv = "date;;amount\n2026-11-01;\xCF\xEB;100\n";
        $hash = hash('sha256', $csv);
        static::getContainer()->get(ObjectStorageInterface::class)->write('cash-file-imports/'.$hash.'.csv', $csv);
        $this->setClientSessionValue($client, 'cash_file_import', ['company_id' => $account->getCompany()->getId(), 'account_id' => $account->getId(), 'file_hash' => $hash, 'stored_ext' => 'csv', 'file_name' => 'a.csv']);
        $page = $this->ok($client, 'GET', '/api/cash/import/file/mapping');
        self::assertSame(['date', 'Колонка 2', 'amount'], $page['columns']);
        self::assertSame('2026-11-01', $page['rows'][0][0], 'Чужая кодировка ячейки не роняет страницу.');
        self::assertSame(['Broken' => null, 'Good' => 'date'], array_map(static fn (?array $mapping): ?string => $mapping['date'] ?? null, array_column($page['profiles'], 'mapping', 'name')));
        self::assertNull(array_column($page['profiles'], 'mapping', 'name')['Broken']);
    }

    #[DataProvider('formats')]
    public function testSupportedUploadKeepsCompanyAndListsColumns(string $extension): void
    {
        [$client, $account] = $this->context();
        $path = tempnam(sys_get_temp_dir(), 'cash-format-');
        self::assertIsString($path);
        if ('csv' === $extension) {
            file_put_contents($path, "date;amount\n2026-11-01;100\n");
        } else {
            $sheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet->getActiveSheet()->fromArray([['date', 'amount'], ['2026-11-01', '100']]);
            \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($sheet, 'xls' === $extension ? 'Xls' : 'Xlsx')->save($path);
            $sheet->disconnectWorksheets();
        }
        $payload = null;
        try {
            self::assertNull($this->uploadImport($client, '/api/cash/import/file', new UploadedFile($path, 'statement.'.$extension, null, \UPLOAD_ERR_OK, true), ['money_account_id' => (string) $account->getId()]));
            $payload = $client->getRequest()->getSession()->get('cash_file_import');
            self::assertSame($account->getCompany()->getId(), $payload['company_id']);
            $page = $this->ok($client, 'GET', '/api/cash/import/file/mapping');
            self::assertSame(['date', 'amount'], $page['columns']);
            self::assertSame(['2026-11-01', '100'], $page['rows'][0]);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            if (is_array($payload)) {
                $client->getContainer()->get(ObjectStorageInterface::class)->delete('cash-file-imports/'.$payload['file_hash'].'.'.$extension);
            }
        }
    }

    /** @return iterable<array{string}> */
    public static function formats(): iterable
    {
        yield ['csv'];
        yield ['xls'];
        yield ['xlsx'];
    }

    public function testUploadToForeignAccountOrWithoutFileIsRejected(): void
    {
        [$client, , $other] = $this->context();
        $storage = $this->storage($client);
        $path = tempnam(sys_get_temp_dir(), 'cash-foreign-');
        self::assertIsString($path);
        file_put_contents($path, "date;amount\n2026-11-01;10\n");
        try {
            $failure = $this->uploadImport($client, '/api/cash/import/file', new UploadedFile($path, 'a.csv', null, \UPLOAD_ERR_OK, true), ['money_account_id' => (string) $other->getId()]);
            self::assertSame('Выбранная касса не найдена.', $failure['message'] ?? null);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
        foreach (['/api/cash/import/file', '/api/cash/import/bank1c'] as $url) {
            $this->fails($client, 422, 'cash_import_file_invalid', 'POST', $url);
        }
        self::assertSame([], $storage->calls);
    }

    public function testUploadOver32MiBIsRejected(): void
    {
        [$client, $account] = $this->context();
        $storage = $this->storage($client);
        $path = tempnam(sys_get_temp_dir(), 'cash-large-');
        self::assertIsString($path);
        $file = fopen($path, 'w');
        self::assertIsResource($file);
        fwrite($file, "date;amount\n");
        $block = str_repeat("2026-11-01;100\n", 4096);
        while (ftell($file) <= 32 * 1024 * 1024) {
            fwrite($file, $block);
        }
        fclose($file);
        try {
            try {
                static::getContainer()->get(\App\Cash\Application\Import\File\UploadCashFileImportAction::class)($account, $path, 'statement.csv', true);
                self::fail('The server-side Action must enforce 32 MiB independently of PHP upload limits.');
            } catch (\App\Cash\Exception\InvalidCashImportFileException) {
                self::assertSame([], $storage->calls);
            }
        } finally {
            unlink($path);
        }
    }

    /** @return array{KernelBrowser, MoneyAccount, MoneyAccount} */
    private function context(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $owner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail(Uuid::uuid7().'@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($owner)->build();
        $otherCompany = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->build();
        $other = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($otherCompany)->build();
        foreach ([$owner, $company, $otherCompany, $account, $other] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return [$client, $account, $other];
    }

    private function storage(KernelBrowser $client): CashImportStorageSpy
    {
        $storage = new CashImportStorageSpy();
        $client->getContainer()->set(ObjectStorageInterface::class, $storage);

        return $storage;
    }
}

final class CashImportStorageSpy implements ObjectStorageInterface
{
    /** @var list<string> */
    public array $calls = [];

    public function exists(string $path): bool
    {
        $this->calls[] = 'exists';

        return false;
    }

    public function write(string $path, string $contents): StoredObject
    {
        $this->calls[] = 'write';

        return new StoredObject($path, strlen($contents));
    }

    public function read(string $path): string
    {
        $this->calls[] = 'read';

        return '';
    }

    public function readStream(string $path): never
    {
        $this->calls[] = 'readStream';
        throw new \LogicException('Unexpected storage read.');
    }

    public function delete(string $path): void
    {
        $this->calls[] = 'delete';
    }
}
