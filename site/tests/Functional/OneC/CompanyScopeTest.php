<?php

declare(strict_types=1);

namespace App\Tests\Functional\OneC;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\OneC\Application\CreateConnectionAction;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Подключение 1С принадлежит компании, а не пользователю. */
final class CompanyScopeTest extends WebTestCaseBase
{
    public function testConnectionOfCompanyAIsInvisibleFromCompanyBOfTheSameOwner(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $a = $this->company($owner, 'Альфа');
        $b = $this->company($owner, 'Бета');
        [$id, $token] = $this->connection($a, $owner, 'База Альфы');
        $baseId = $this->handshake($client, $token);
        $partId = $this->part($client, $token, $baseId);

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $b->getId());
        $client->request('GET', '/onec/connections');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('База Альфы', (string) $client->getResponse()->getContent());
        $client->request('GET', '/onec/connections/'.$id);
        self::assertResponseStatusCodeSame(404);
        $this->write($client, 'POST', '/api/onec/connections/'.$id.'/token');
        self::assertResponseStatusCodeSame(404);
        $this->write($client, 'POST', '/api/onec/connections/'.$id.'/disable');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/onec/packages/'.$partId.'/raw');
        self::assertResponseStatusCodeSame(404);

        $db = $this->em()->getConnection();
        self::assertSame('connected', $db->fetchOne('SELECT status FROM onec_connection WHERE id = ?', [$id]));
        self::assertSame(hash('sha256', $token), $db->fetchOne('SELECT token_hash FROM onec_connection WHERE id = ?', [$id]));
        self::assertSame(0, $db->fetchOne("SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND action = 'UPDATE'", [$id]));
    }

    public function testDocumentsOpenFreshestConnectionAndSwitchBetweenOwnOnes(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $a = $this->company($owner, 'Альфа');
        $b = $this->company($owner, 'Бета');
        $reader = $this->member($a, ['finance' => 'read']);
        $client->loginUser($reader);
        $this->setClientSessionValue($client, 'active_company_id', $a->getId());

        $client->request('GET', '/onec/documents');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.empty', 'Подключений 1С пока нет');
        self::assertSelectorNotExists('.empty a[href="/onec/connections/new"]', 'Читателю предложено создать подключение.');

        [$old] = $this->connection($a, $owner, 'Архив');
        [$fresh] = $this->connection($a, $owner, 'Рабочая');
        [$never] = $this->connection($a, $owner, 'Без загрузок');
        [$foreign] = $this->connection($b, $owner, 'База Беты');
        $db = $this->em()->getConnection();
        $db->update('onec_connection', ['last_success_at' => '2026-10-01 10:00:00', 'status' => 'disabled'], ['id' => $old]);
        $db->update('onec_connection', ['last_success_at' => '2026-11-01 10:00:00'], ['id' => $fresh]);
        $db->update('onec_connection', ['last_success_at' => '2026-12-01 10:00:00'], ['id' => $foreign]);

        $client->request('GET', '/onec/documents');
        self::assertResponseRedirects('/onec/connections/'.$fresh.'/data');
        $crawler = $client->request('GET', '/onec/connections/'.$fresh.'/data?tab=statements&status=paid&page=2');
        self::assertResponseIsSuccessful();
        self::assertSame(['/onec/documents'], $crawler->filter('#navbar-onec a.dropdown-item.active')->each(static fn ($item) => $item->attr('href')));
        $props = json_decode((string) $crawler->filter('[data-island="onec-documents"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([
            ['id' => $old, 'name' => 'Архив', 'disabled' => true],
            ['id' => $never, 'name' => 'Без загрузок', 'disabled' => false],
            ['id' => $fresh, 'name' => 'Рабочая', 'disabled' => false],
        ], $props['connections']);
        self::assertSame($fresh, $props['connectionId']);

        // Вкладка сохраняется, фильтры и страница прежнего подключения — нет.
        $client->request('GET', '/onec/documents?connection='.$old.'&tab=statements');
        self::assertResponseRedirects('/onec/connections/'.$old.'/data?tab=statements');
        $client->request('GET', '/onec/documents?connection='.$foreign);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/onec/documents?connection=not-a-uuid');
        self::assertResponseStatusCodeSame(404);
    }

    public function testMemberWithFinanceRoleManagesConnectionAndAuditGoesToItsCompany(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $a = $this->company($owner, 'Альфа');
        [$id, $token] = $this->connection($a, $owner, 'База Альфы');
        $partId = $this->part($client, $token, $this->handshake($client, $token));
        $member = $this->member($a, ['finance' => 'write']);

        $client->loginUser($member);
        $this->setClientSessionValue($client, 'active_company_id', $a->getId());
        $client->request('GET', '/onec/connections');
        self::assertSelectorTextContains('[data-onec-connections]', 'База Альфы');
        $client->request('GET', '/onec/connections/'.$id);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/onec/packages/'.$partId.'/raw');
        self::assertResponseIsSuccessful();
        $this->write($client, 'POST', '/api/onec/connections/'.$id.'/token');
        self::assertResponseIsSuccessful();
        $this->write($client, 'POST', '/api/onec/connections/'.$id.'/disable');
        self::assertResponseStatusCodeSame(204);
        $client->request('GET', '/onec/connections/new');
        self::assertResponseIsSuccessful();

        self::assertSame(
            [['company_id' => (string) $a->getId(), 'actor_user_id' => (string) $member->getId()], ['company_id' => (string) $a->getId(), 'actor_user_id' => (string) $member->getId()]],
            $this->em()->getConnection()->fetchAllAssociative("SELECT company_id, actor_user_id FROM audit_log WHERE entity_id = ? AND action = 'UPDATE'", [$id]),
        );
    }

    public function testMemberWithoutFinanceRoleIsDenied(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $a = $this->company($owner, 'Альфа');
        [$id, $token] = $this->connection($a, $owner, 'База Альфы');
        $partId = $this->part($client, $token, $this->handshake($client, $token));

        $client->loginUser($this->member($a, ['catalog' => 'read']));
        $this->setClientSessionValue($client, 'active_company_id', $a->getId());
        foreach (['/onec/documents', '/onec/connections', '/onec/connections/'.$id, '/api/onec/connections/'.$id, '/onec/packages/'.$partId.'/raw', '/onec/connections/new', '/api/onec/connections/'.$id.'/invoices', '/api/onec/connections/'.$id.'/invoices/'.$partId.'/'.$partId, '/api/onec/connections/'.$id.'/statements'] as $url) {
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }

        $client->loginUser($this->member($a, ['finance' => 'read']));
        $this->setClientSessionValue($client, 'active_company_id', $a->getId());
        $client->request('GET', '/onec/connections/'.$id);
        self::assertResponseIsSuccessful();
        $this->write($client, 'POST', '/api/onec/connections/'.$id.'/token');
        self::assertResponseStatusCodeSame(403);
        $this->write($client, 'POST', '/api/onec/connections/'.$id.'/disable');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/onec/connections/new', ['name' => 'Чужая', 'request_id' => Uuid::uuid7()->toString(), '_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM onec_connection WHERE company_id = ?', [$a->getId()]));
        self::assertSame(hash('sha256', $token), $this->em()->getConnection()->fetchOne('SELECT token_hash FROM onec_connection WHERE id = ?', [$id]));
    }

    public function testExportFlagIsSetByFinanceWriterOfTheConnectionCompanyOnly(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $a = $this->company($owner, 'Альфа');
        $b = $this->company($owner, 'Бета');
        [$id, $token] = $this->connection($a, $owner, 'База Альфы');
        $this->handshake($client, $token);
        $guid = '0b3c4d5e-6f70-4182-93a4-b5c6d7e8f901';
        $url = '/api/onec/connections/'.$id.'/organizations/'.$guid.'/export';
        $db = $this->em()->getConnection();

        $client->loginUser($this->member($a, ['finance' => 'read']));
        $this->setClientSessionValue($client, 'active_company_id', $a->getId());
        $client->request('GET', '/onec/connections/'.$id);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"canWrite":false', (string) $client->getCrawler()->filter('[data-island="onec-connection"]')->attr('data-props'));
        $this->write($client, 'PUT', $url, ['allowed' => true]);
        self::assertResponseStatusCodeSame(403);

        $writer = $this->member($a, ['finance' => 'write']);
        $client->loginUser($writer);
        $this->setClientSessionValue($client, 'active_company_id', $a->getId());
        $client->request('GET', '/onec/connections/'.$id);
        self::assertStringContainsString('"canWrite":true', (string) $client->getCrawler()->filter('[data-island="onec-connection"]')->attr('data-props'));
        $this->write($client, 'PUT', $url, []);
        self::assertResponseStatusCodeSame(422);
        $client->jsonRequest('PUT', $url, ['allowed' => true], ['HTTP_X_CSRF_TOKEN' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $this->write($client, 'PUT', '/api/onec/connections/'.$id.'/organizations/'.Uuid::uuid4()->toString().'/export', ['allowed' => true]);
        self::assertResponseStatusCodeSame(404);
        $this->write($client, 'PUT', $url, ['allowed' => true]);
        self::assertResponseStatusCodeSame(204);
        self::assertTrue($db->fetchOne('SELECT export_allowed FROM onec_organization WHERE connection_id = ? AND guid = ?', [$id, $guid]));
        $this->write($client, 'PUT', $url, ['allowed' => true]);
        self::assertResponseStatusCodeSame(204);
        $client->request('GET', '/api/onec/connections/'.$id);
        self::assertTrue($this->decode($client)['organizations'][0]['export_allowed']);
        self::assertSame(
            [['company_id' => (string) $a->getId(), 'actor_user_id' => (string) $writer->getId(), 'diff' => '{"organization": "'.$guid.'", "export_allowed": [false, true]}']],
            $db->fetchAllAssociative("SELECT company_id, actor_user_id, CAST(diff AS jsonb)::text AS diff FROM audit_log WHERE entity_id = ? AND action = 'UPDATE'", [$id]),
        );
        $this->handshake($client, $token, $db->fetchOne('SELECT base_id FROM onec_connection WHERE id = ?', [$id]));
        self::assertSame([true], array_column($this->decode($client)['organizations'], 'export_allowed'));

        $client->loginUser($writer);
        $this->setClientSessionValue($client, 'active_company_id', $a->getId());
        $this->write($client, 'PUT', $url, ['allowed' => false]);
        self::assertResponseStatusCodeSame(204);
        self::assertFalse($db->fetchOne('SELECT export_allowed FROM onec_organization WHERE connection_id = ? AND guid = ?', [$id, $guid]));

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $b->getId());
        $this->write($client, 'PUT', $url, ['allowed' => true]);
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($db->fetchOne('SELECT export_allowed FROM onec_organization WHERE connection_id = ? AND guid = ?', [$id, $guid]));
    }

    public function testHandshakeNamesOnlyTheConnectionCompany(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $a = $this->company($owner, 'Альфа');
        $this->company($owner, 'Бета');
        [$id, $token] = $this->connection($a, $owner, 'База Альфы');
        $baseId = $this->handshake($client, $token);
        self::assertSame([false], array_column($this->decode($client)['organizations'], 'mapped'));
        self::assertSame([null], array_column($this->decode($client)['organizations'], 'company_name'));

        $this->em()->getConnection()->update('onec_organization', ['enabled' => true], ['connection_id' => $id]);
        $this->handshake($client, $token, $baseId);
        self::assertSame([true], array_column($this->decode($client)['organizations'], 'mapped'));
        self::assertSame(['Альфа'], array_column($this->decode($client)['organizations'], 'company_name'));
        self::assertStringNotContainsString('Бета', (string) $client->getResponse()->getContent());
    }

    public function testSameBaseIsUniquePerCompanyNotPerOwner(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $a = $this->company($owner, 'Альфа');
        [, $first] = $this->connection($a, $owner, 'Первая');
        [, $second] = $this->connection($a, $owner, 'Вторая');
        [, $otherCompany] = $this->connection($this->company($owner, 'Бета'), $owner, 'База Беты');
        $baseId = $this->handshake($client, $first);
        $this->handshake($client, $second, $baseId, 409);
        $this->handshake($client, $otherCompany, $baseId);
    }

    private function user(): User
    {
        $id = Uuid::uuid7()->toString();
        $user = UserBuilder::aUser()->withId($id)->withEmail($id.'@example.test')->build();
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function company(User $owner, string $name): Company
    {
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($owner)->withName($name)->build();
        $this->em()->persist($company);
        $this->em()->flush();

        return $company;
    }

    /** @param array<string, string> $permissions */
    private function member(Company $company, array $permissions): User
    {
        $user = $this->user();
        // После запросов клиента EntityManager другой: компанию перечитать.
        $company = $this->em()->find(Company::class, $company->getId());
        self::assertNotNull($company);
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Роль '.implode(',', array_keys($permissions)).' '.implode(',', $permissions), $permissions, $company);
        $this->em()->persist($role);
        $this->em()->persist(CompanyMemberBuilder::aMember()->withId(Uuid::uuid7()->toString())->withUser($user)->withCompany($company)->withAccessRole($role)->build());
        $this->em()->flush();

        return $user;
    }

    /** @return array{string, string} */
    private function connection(Company $company, User $creator, string $name): array
    {
        $id = Uuid::uuid7()->toString();

        return [$id, static::getContainer()->get(CreateConnectionAction::class)($id, (string) $company->getId(), (string) $creator->getId(), $name)];
    }

    private function handshake(KernelBrowser $client, string $token, ?string $baseId = null, int $status = 200): string
    {
        $baseId ??= Uuid::uuid4()->toString();
        $client->jsonRequest('POST', '/api/onec/v1/handshake', [
            'base_id' => $baseId, 'config_name' => 'БухгалтерияПредприятия', 'config_version' => '3.0.1.1',
            'platform_version' => '8.3', 'processor_version' => '1.0',
            'organizations' => [['guid' => '0b3c4d5e-6f70-4182-93a4-b5c6d7e8f901', 'name' => 'ООО Ромашка', 'inn' => null, 'kpp' => null]],
        ], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame($status);

        return $baseId;
    }

    private function part(KernelBrowser $client, string $token, string $baseId): string
    {
        $body = json_encode([
            'package_id' => Uuid::uuid7()->toString(), 'base_id' => $baseId, 'kind' => 'invoices', 'processor_version' => '1.0',
            'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'include_open_outside_period' => false, 'snapshot_at' => '2026-11-20T09:00:00+03:00',
            'part' => 1, 'parts_total' => 1, 'warnings' => [], 'documents' => [], 'organization_guids' => ['0b3c4d5e-6f70-4182-93a4-b5c6d7e8f901'],
        ], \JSON_THROW_ON_ERROR);
        $this->em()->getConnection()->executeStatement('UPDATE onec_organization SET export_allowed = TRUE WHERE connection_id = (SELECT id FROM onec_connection WHERE token_hash = ?)', [hash('sha256', $token)]);
        $client->request('POST', '/api/onec/v1/packages', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: $body);
        self::assertResponseIsSuccessful();

        return (string) $this->em()->getConnection()->fetchOne('SELECT id FROM onec_package WHERE sha256 = ?', [hash('sha256', $body)]);
    }

    /** @param array<string, mixed> $body */
    private function write(KernelBrowser $client, string $method, string $url, array $body = []): void
    {
        $client->jsonRequest($method, $url, $body, ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
    }

    /** @return array<string, mixed> */
    private function decode(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
