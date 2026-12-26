<?php

declare(strict_types=1);

namespace App\Tests\Functional\OneC;

use App\Company\Entity\User;
use App\OneC\Application\CreateConnectionAction;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class CabinetTest extends WebTestCaseBase
{
    public function testListAndCardShowOrganizationsAndPartsReceived(): void
    {
        $client = self::createClient();
        [, $token, $id] = $this->owner($client);
        $baseId = $this->handshake($client, $token, 200);
        $packageId = Uuid::uuid7()->toString();
        $this->package($client, $token, $baseId, $packageId, 1);

        $client->request('GET', '/onec/connections');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-onec-connections]', 'База');

        $client->request('GET', '/onec/connections/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSame([$id, 'База', true], [$this->islandProps($client, 'onec-connection')['connectionId'], $this->islandProps($client, 'onec-connection')['name'], $this->islandProps($client, 'onec-connection')['canWrite']]);
        $card = $this->card($client, $id);
        self::assertSame('ООО Ромашка', $card['organizations'][0]['name']);
        self::assertSame([$packageId, 1, 2, 'receiving', ['Документ не найден']], array_map(static fn (string $key) => $card['packages'][0][$key], ['package_id', 'parts_received', 'parts_total', 'state', 'warnings']));

        $this->package($client, $token, $baseId, $packageId, 2);
        self::assertSame([2, 'pending'], [$this->card($client, $id)['packages'][0]['parts_received'], $this->card($client, $id)['packages'][0]['state']]);
    }

    public function testCardShowsBankMappingAndDataPageMountsTheIsland(): void
    {
        $client = self::createClient();
        [, $token, $id] = $this->owner($client);
        $examples = __DIR__.'/../../../src/OneC/Contract/v1/examples/';
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $client->request('POST', '/api/onec/v1/handshake', server: $headers, content: (string) file_get_contents($examples.'handshake_request.json'));
        self::assertResponseIsSuccessful();
        $url = '/onec/connections/'.$id;
        self::assertSame('40702810900000000001', $this->card($client, $id)['bank_accounts'][0]['number']);
        $db = $this->em()->getConnection();
        $db->executeStatement('UPDATE onec_organization SET export_allowed = TRUE WHERE connection_id = ?', [$id]);
        $company = $db->fetchOne('SELECT company_id FROM onec_connection WHERE id = ?', [$id]);
        $body = (string) file_get_contents($examples.'package_part.json');
        $upload = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
        unset($upload['kind']);
        $client->jsonRequest('POST', '/api/onec/v1/customer-invoices', $upload, $headers);
        self::assertResponseIsSuccessful();
        $package = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
        self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class)(new \App\OneC\Message\ImportPackage($company, $id, $package['package_id']));
        $client->request('GET', $url.'/data');
        self::assertResponseIsSuccessful();
        self::assertSame(['invoices' => ['from' => '2026-11-01', 'to' => '2026-11-30'], 'statements' => null], $this->islandProps($client)['lastPeriods']);
        self::assertNotNull($this->islandProps($client)['lastSuccessAt']);
        $client->request('GET', '/api/onec/connections/'.$id.'/invoices');
        self::assertStringContainsString('"outstanding":"70000.00"', (string) $client->getResponse()->getContent());
        $statement = (string) file_get_contents($examples.'bank_statements.json');
        $upload = json_decode($statement, true, flags: \JSON_THROW_ON_ERROR);
        unset($upload['kind']);
        $client->jsonRequest('POST', '/api/onec/v1/bank-statements', $upload, $headers);
        self::assertResponseIsSuccessful();
        $statementId = json_decode($statement, true, flags: \JSON_THROW_ON_ERROR)['package_id'];
        self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class)(new \App\OneC\Message\ImportPackage($company, $id, $statementId));
        $client->request('GET', $url.'/data?tab=statements');
        self::assertResponseIsSuccessful();
        self::assertSame(['from' => '2026-11-01', 'to' => '2026-11-30'], $this->islandProps($client)['lastPeriods']['statements']);
        $this->owner($client);
        $client->request('GET', $url.'/data');
        self::assertResponseStatusCodeSame(404);
    }

    public function testRawPartIsDownloadableByOwnerAndAdminOnly(): void
    {
        $client = self::createClient();
        [, $token] = $this->owner($client);
        $baseId = $this->handshake($client, $token, 200);
        $body = $this->package($client, $token, $baseId, Uuid::uuid7()->toString(), 1);
        $partId = $this->em()->getConnection()->fetchOne('SELECT id FROM onec_package WHERE sha256 = ?', [hash('sha256', $body)]);

        $client->request('GET', '/onec/packages/'.$partId.'/raw');
        self::assertResponseIsSuccessful();
        self::assertSame($body, $client->getInternalResponse()->getContent());
        self::assertStringContainsString('attachment', (string) $client->getResponse()->headers->get('Content-Disposition'));

        $this->owner($client);
        $client->request('GET', '/onec/packages/'.$partId.'/raw');
        self::assertResponseStatusCodeSame(404);

        $userAdminId = Uuid::uuid7()->toString();
        $userAdmin = UserBuilder::aUser()->withId($userAdminId)->withEmail($userAdminId.'@example.test')->withRoles(['ROLE_ADMIN'])->build();
        $this->em()->persist($userAdmin);
        $this->em()->flush();
        $client->loginUser($userAdmin);
        $client->request('GET', '/onec/packages/'.$partId.'/raw');
        self::assertResponseStatusCodeSame(403);

        $adminId = Uuid::uuid7()->toString();
        $admin = UserBuilder::aUser()->withId($adminId)->withEmail($adminId.'@example.test')->withRoles(['ROLE_ADMIN'])->build();
        $this->em()->persist($admin);
        $this->em()->flush();
        $client->loginUser($admin, 'admin');
        $client->request('GET', '/admin/onec/packages/'.$partId.'/raw');
        self::assertResponseIsSuccessful();
        self::assertSame($body, $client->getInternalResponse()->getContent());
    }

    public function testReissueInvalidatesOldToken(): void
    {
        $client = self::createClient();
        [, $old, $id] = $this->owner($client);
        $baseId = $this->handshake($client, $old, 200);

        $client->jsonRequest('POST', '/api/onec/connections/'.$id.'/token', server: ['HTTP_X_CSRF_TOKEN' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('invalid_csrf', (string) $client->getResponse()->getContent());
        $new = $this->reissue($client, $id);
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertNotSame($old, $new);

        $this->handshake($client, $old, 401, $baseId);
        $this->package($client, $old, $baseId, Uuid::uuid7()->toString(), 1, 401);
        $this->handshake($client, $new, 200, $baseId);
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND action = 'UPDATE'", [$id]));
    }

    public function testDisableRevokesTokenAndReissueEnablesAgain(): void
    {
        $client = self::createClient();
        [, $token, $id] = $this->owner($client);
        $baseId = $this->handshake($client, $token, 200);

        $this->post($client, '/api/onec/connections/'.$id.'/disable');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['disabled', 'Отключено'], [$this->card($client, $id)['connection']['status'], $this->card($client, $id)['connection']['status_label']]);
        $db = $this->em()->getConnection();
        self::assertSame('disabled', $db->fetchOne('SELECT status FROM onec_connection WHERE id = ?', [$id]));
        $this->handshake($client, $token, 401, $baseId);
        $this->package($client, $token, $baseId, Uuid::uuid7()->toString(), 1, 401);

        $new = $this->reissue($client, $id);
        self::assertSame('pending', $db->fetchOne('SELECT status FROM onec_connection WHERE id = ?', [$id]));
        $this->package($client, $new, $baseId, Uuid::uuid7()->toString(), 1, 409);
        $this->handshake($client, $new, 200, $baseId);
        $this->package($client, $new, $baseId, Uuid::uuid7()->toString(), 1);
    }

    public function testForeignConnectionIsNotFound(): void
    {
        $client = self::createClient();
        [, , $id] = $this->owner($client);
        $this->owner($client);
        $client->request('GET', '/onec/connections/'.$id);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/api/onec/connections/'.$id);
        self::assertResponseStatusCodeSame(404);
        foreach (['/disable', '/token'] as $path) {
            $this->post($client, '/api/onec/connections/'.$id.$path);
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame('pending', $this->em()->getConnection()->fetchOne('SELECT status FROM onec_connection WHERE id = ?', [$id]));
    }

    /** @return array<string, mixed> */
    private function islandProps(KernelBrowser $client, string $island = 'onec-documents'): array
    {
        return json_decode((string) $client->getCrawler()->filter('[data-island="'.$island.'"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function card(KernelBrowser $client, string $id): array
    {
        $client->request('GET', '/api/onec/connections/'.$id);
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function post(KernelBrowser $client, string $url): void
    {
        $client->request('POST', $url, server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
    }

    private function reissue(KernelBrowser $client, string $id): string
    {
        $this->post($client, '/api/onec/connections/'.$id.'/token');
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('http://localhost/api/onec/v1/handshake', $body['handshake_url']);

        return $body['token'];
    }

    /** @return array{User, string, string} */
    private function owner(KernelBrowser $client): array
    {
        $ownerId = Uuid::uuid7()->toString();
        $owner = UserBuilder::aUser()->withId($ownerId)->withEmail($ownerId.'@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $id = Uuid::uuid7()->toString();
        $token = static::getContainer()->get(CreateConnectionAction::class)($id, (string) $company->getId(), $ownerId, 'База');

        return [$owner, $token, $id];
    }

    private function handshake(KernelBrowser $client, string $token, int $status, ?string $baseId = null): string
    {
        $baseId ??= Uuid::uuid4()->toString();
        $client->jsonRequest('POST', '/api/onec/v1/handshake', [
            'base_id' => $baseId, 'config_name' => 'БухгалтерияПредприятия', 'config_version' => '3.0.1.1',
            'platform_version' => '8.3', 'processor_version' => '1.0',
            'organizations' => [['guid' => '0b3c4d5e-6f70-4182-93a4-b5c6d7e8f901', 'name' => 'ООО Ромашка', 'inn' => '7701234567', 'kpp' => null]],
        ], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame($status);

        return $baseId;
    }

    private function package(KernelBrowser $client, string $token, string $baseId, string $packageId, int $part, int $status = 200): string
    {
        $body = json_encode([
            'package_id' => $packageId, 'base_id' => $baseId, 'kind' => 'invoices', 'processor_version' => '1.0',
            'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'include_open_outside_period' => false, 'snapshot_at' => '2026-11-20T09:00:00+03:00',
            'part' => $part, 'parts_total' => 2, 'warnings' => ['Документ не найден'], 'documents' => [], 'organization_guids' => ['0b3c4d5e-6f70-4182-93a4-b5c6d7e8f901'],
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        $this->em()->getConnection()->executeStatement('UPDATE onec_organization SET export_allowed = TRUE WHERE connection_id = (SELECT id FROM onec_connection WHERE token_hash = ?)', [hash('sha256', $token)]);
        $client->request('POST', '/api/onec/v1/packages', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: $body);
        self::assertResponseStatusCodeSame($status);

        return $body;
    }
}
