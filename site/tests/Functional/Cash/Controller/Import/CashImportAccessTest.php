<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller\Import;

use App\Cash\Entity\Import\ImportLog;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Cash\CashImportApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Права импорта: чтение видит экраны, писать может только финансовая запись, без модуля — 403. */
final class CashImportAccessTest extends WebTestCaseBase
{
    use CashImportApi;

    private const string ID = '0198c000-0000-7000-8000-000000000001';

    /** @return iterable<string, array{string, string}> */
    public static function mutations(): iterable
    {
        foreach ([['POST', 'bank1c'], ['POST', 'bank1c/commit'], ['POST', 'file'], ['PUT', 'file/mapping'], ['POST', 'file/preview/selection'], ['POST', 'file/commit'], ['POST', 'profiles'], ['PUT', 'profiles/'.self::ID], ['DELETE', 'profiles/'.self::ID]] as [$method, $path]) {
            yield $method.' '.$path => [$method, '/api/cash/import/'.$path];
        }
    }

    #[DataProvider('mutations')]
    public function testReaderCannotChangeAnything(string $method, string $url): void
    {
        $client = $this->member('read');
        $this->fails($client, 403, 'access_denied', $method, $url, []);
    }

    #[DataProvider('mutations')]
    public function testChangesNeedCsrfToken(string $method, string $url): void
    {
        $client = $this->member('write');
        $client->jsonRequest($method, $url);
        self::assertResponseStatusCodeSame(403);
    }

    public function testReaderSeesListsAndPages(): void
    {
        $client = $this->member('read');
        foreach (['profiles', 'logs'] as $list) {
            self::assertSame([], $this->ok($client, 'GET', '/api/cash/import/'.$list)['items']);
        }
        foreach (['/cash/import/bank1c' => 'bank1c', '/cash/import/bank1c/preview' => 'bank1c-preview', '/cash/import/file' => 'file', '/cash/import/file/mapping' => 'file-mapping', '/cash/import/file/preview' => 'file-preview', '/cash/import/file/result/'.self::ID => 'file-result', '/cash/import/file/profiles' => 'profiles', '/cash/import/file/profiles/new' => 'profile-new', '/cash/import/file/profiles/'.self::ID.'/edit' => 'profile-edit', '/import-logs' => 'logs'] as $url => $page) {
            $island = $client->request('GET', $url)->filter('[data-island="cash-import-pages"]');
            self::assertResponseIsSuccessful($url);
            self::assertSame($page, $island->attr('data-page'));
            $props = json_decode((string) $island->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($props);
            self::assertFalse($props['canWrite']);
        }
    }

    public function testWithoutFinanceNothingIsReadable(): void
    {
        $client = $this->member(null);
        foreach (['bank1c/preview', 'file/mapping', 'file/preview', 'file/jobs/'.self::ID, 'profiles', 'profiles/'.self::ID, 'logs'] as $path) {
            $this->fails($client, 403, 'access_denied', 'GET', '/api/cash/import/'.$path);
        }
    }

    /** Время хранится в UTC, показывается и отбирается по Москве: 22:30 UTC — уже следующий день. */
    public function testLogTimeAndDateFilterAreLocal(): void
    {
        $client = $this->member('read');
        $this->ok($client, 'GET', '/api/cash/import/logs');
        $companyId = $client->getRequest()->getSession()->get('active_company_id');
        $company = $this->em()->getRepository(Company::class)->find($companyId);
        self::assertInstanceOf(Company::class, $company);
        $log = new ImportLog(Uuid::uuid7()->toString());
        $log->setCompany($company);
        $log->setSource('bank1c');
        $log->setStartedAt(new \DateTimeImmutable('2026-11-01 22:30:00', new \DateTimeZone('UTC')));
        $log->setFinishedAt(new \DateTimeImmutable('2026-11-01 22:31:00', new \DateTimeZone('UTC')));
        $this->em()->persist($log);
        $this->em()->flush();
        $this->em()->clear();

        $item = $this->ok($client, 'GET', '/api/cash/import/logs?date_from=2026-11-02&date_to=2026-11-02')['items'][0];
        self::assertSame(['2026-11-02T01:30:00+03:00', '2026-11-02T01:31:00+03:00'], [$item['started_at'], $item['finished_at']]);
        self::assertSame(0, $this->ok($client, 'GET', '/api/cash/import/logs?date_to=2026-11-01')['total']);
    }

    private function member(?string $finance): KernelBrowser
    {
        $client = static::createClient();
        $user = static fn (string $role) => UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail(Uuid::uuid7()->toString().'@example.test')->withRoles([$role])->build();
        $owner = $user('ROLE_COMPANY_OWNER');
        $member = $user('ROLE_COMPANY_USER');
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($owner)->build();
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Import access', null === $finance ? ['marketplace' => 'read'] : ['finance' => $finance], $company);
        $access = CompanyMemberBuilder::aMember()->withId(Uuid::uuid7()->toString())->withCompany($company)->withUser($member)->withRole(CompanyMember::ROLE_OPERATOR)->withStatus(CompanyMember::STATUS_ACTIVE)->withAccessRole($role)->build();
        foreach ([$owner, $member, $company, $role, $access] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($member);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return $client;
    }
}
