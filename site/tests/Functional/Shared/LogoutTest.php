<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class LogoutTest extends WebTestCaseBase
{
    private const PROTECTED_URL = '/company/';

    public function testLogoutFromTrustedProxy(): void
    {
        $client = $this->authenticatedClient();
        $token = $this->logoutToken($client);

        $client->request('POST', '/logout', ['_csrf_token' => $token], server: [
            'REMOTE_ADDR' => '172.20.0.2',
            'HTTP_X_FORWARDED_HOST' => 'account.example.test',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_ORIGIN' => 'https://account.example.test',
        ]);
        self::assertResponseRedirects('https://account.example.test/login');

        $client->request('GET', self::PROTECTED_URL);
        self::assertResponseRedirects('/login');
    }

    /** @param array<string, string> $server */
    #[DataProvider('invalidRequests')]
    public function testInvalidLogoutKeepsSession(string $method, ?string $token, array $server, int $status): void
    {
        $client = $this->authenticatedClient();
        $parameters = match ($token) {
            null => [],
            'valid' => ['_csrf_token' => $this->logoutToken($client)],
            default => ['_csrf_token' => $token],
        };

        $client->request($method, '/logout', $parameters, server: $server);
        self::assertResponseStatusCodeSame($status);
        $client->request('GET', self::PROTECTED_URL);
        self::assertResponseIsSuccessful();
    }

    /** @return iterable<string, array{string, ?string, array<string, string>, int}> */
    public static function invalidRequests(): iterable
    {
        yield 'GET with token' => ['GET', 'valid', ['HTTP_ORIGIN' => 'http://localhost'], 405];
        yield 'missing token' => ['POST', null, ['HTTP_ORIGIN' => 'http://localhost'], 403];
        yield 'invalid token' => ['POST', 'invalid', ['HTTP_ORIGIN' => 'http://localhost'], 403];
        yield 'foreign origin behind proxy' => ['POST', 'valid', [
            'REMOTE_ADDR' => '172.20.0.2',
            'HTTP_X_FORWARDED_HOST' => 'account.example.test',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_ORIGIN' => 'https://foreign.example.test',
        ], 403];
        yield 'untrusted forwarded origin' => ['POST', 'valid', [
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_X_FORWARDED_HOST' => 'account.example.test',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_ORIGIN' => 'https://account.example.test',
            'HTTP_REFERER' => '',
        ], 403];
        yield 'no origin evidence' => ['POST', 'valid', ['HTTP_REFERER' => ''], 403];
    }

    public function testLogoutWithExpiredSessionRedirectsToLogin(): void
    {
        $client = $this->authenticatedClient();
        $token = $this->logoutToken($client);
        $session = $client->getContainer()->get('session.factory')->createSession();
        $cookie = $client->getCookieJar()->get($session->getName());
        self::assertNotNull($cookie);
        $session->setId($cookie->getValue());
        $session->start();
        $session->invalidate();
        $session->save();

        $client->request('POST', '/logout', ['_csrf_token' => $token], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/login');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function logoutToken(KernelBrowser $client): string
    {
        $token = $client->getCrawler()->filter('#sidebar-menu form[action="/logout"] input[name="_csrf_token"]')->attr('value');
        self::assertNotNull($token);

        return $token;
    }

    private function authenticatedClient(): KernelBrowser
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $em = $this->em();
        $em->persist($user);
        $em->persist($company);
        $em->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $client->request('GET', self::PROTECTED_URL);
        self::assertResponseIsSuccessful();

        return $client;
    }
}
