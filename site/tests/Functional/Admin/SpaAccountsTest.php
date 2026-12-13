<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Tests\Support\Spa\SpaWebTestCase;

final class SpaAccountsTest extends SpaWebTestCase
{
    private const ORIGIN = 'https://admin.vashfindir.ru';

    public function testOwnerIsListedOnceAndChangeRequiresFreshVersion(): void
    {
        $client = self::createClient();
        $owner = $this->user(['ROLE_COMPANY_OWNER']);
        $this->company($owner, 'Омега');
        $this->company($owner, 'Вторая');
        $tokens = $this->login($client, $this->user(['ROLE_SUPER_ADMIN']), 'admin');
        $this->get($client, 'accounts?q='.rawurlencode('Омега'), 'admin');
        self::assertResponseIsSuccessful();
        $data = $this->body($client);
        self::assertCount(1, $data['rows']);
        self::assertSame(2, $data['rows'][0]['companies']);
        $id = $owner->getId();
        $this->get($client, 'accounts/'.$id, 'admin');
        $body = ['version' => $this->body($client)['account']['version'], 'mode' => 'enable', 'reason' => 'Пилот', 'name' => 'Группа Омега'];
        $headers = ['HTTP_ORIGIN' => self::ORIGIN, 'HTTP_X_CSRF_TOKEN' => $tokens['account_manage']];
        $path = self::ORIGIN.'/api/admin/v1/accounts/'.$id;
        $client->jsonRequest('PUT', $path, $body, ['HTTP_ORIGIN' => self::ORIGIN]);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('PUT', $path, $body, $headers);
        self::assertResponseIsSuccessful();
        self::assertSame('partner', $this->body($client)['account']['status']);
        $client->jsonRequest('PUT', $path, $body, $headers);
        self::assertResponseStatusCodeSame(409);
    }

    public function testRegularAdminOnlySeesReport(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $company = $this->company($owner, 'Старая');
        $this->em()->getConnection()->update('companies', ['account_id' => null], ['id' => $company->getId()]);
        $tokens = $this->login($client, $this->user(['ROLE_ADMIN']), 'admin');
        $this->get($client, 'accounts/links', 'admin');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->body($client)['missing']);
        self::assertFalse($this->body($client)['canEdit']);
        $client->jsonRequest('PUT', self::ORIGIN.'/api/admin/v1/accounts/'.$owner->getId(), ['mode' => 'enable'], ['HTTP_ORIGIN' => self::ORIGIN, 'HTTP_X_CSRF_TOKEN' => $tokens['account_manage']]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testPreviewRejectsReplacementAndReplay(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $first = $this->company($owner, 'Первая');
        $second = $this->company($owner, 'Вторая');
        $db = $this->em()->getConnection();
        $db->update('companies', ['account_id' => null], ['id' => $first->getId()]);
        $tokens = $this->login($client, $this->user(['ROLE_SUPER_ADMIN']), 'admin');
        $headers = ['HTTP_ORIGIN' => self::ORIGIN, 'HTTP_X_CSRF_TOKEN' => $tokens['account_manage']];
        $path = self::ORIGIN.'/api/admin/v1/accounts/links';
        $this->get($client, 'accounts/links', 'admin');
        $input = ['snapshot' => $this->body($client)['snapshot'], 'count' => 1, 'confirm' => true];
        $db->update('companies', ['account_id' => $owner->getId()], ['id' => $first->getId()]);
        $db->update('companies', ['account_id' => null], ['id' => $second->getId()]);
        $client->jsonRequest('PUT', $path, $input, $headers);
        self::assertResponseStatusCodeSame(409);
        $this->get($client, 'accounts/links', 'admin');
        $input['snapshot'] = $this->body($client)['snapshot'];
        $client->jsonRequest('PUT', $path, $input, $headers);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->body($client)['missing']);
        self::assertSame(1, $this->body($client)['changed']);
        $client->jsonRequest('PUT', $path, $input, $headers);
        self::assertResponseStatusCodeSame(409);
    }
}
