<?php

declare(strict_types=1);

namespace App\Tests\Support\Finance;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Запросы к `/api/finance/*` с токеном `finance_documents_api` и вход в компанию; подключать к WebTestCaseBase. */
trait FinanceApi
{
    /** Id CSRF-токена; тест другого API финансов переопределяет. */
    protected function apiTokenId(): string
    {
        return 'finance_documents_api';
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function api(KernelBrowser $client, string $method, string $url, ?array $body = null): array
    {
        $server = 'GET' === $method ? [] : ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, $this->apiTokenId())];
        $client->jsonRequest($method, $url, $body ?? [], $server);
        $content = (string) $client->getResponse()->getContent();
        $decoded = '' === $content ? [] : json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function ok(KernelBrowser $client, string $method, string $url, ?array $body = null): array
    {
        $data = $this->api($client, $method, $url, $body);
        self::assertLessThan(300, $client->getResponse()->getStatusCode(), (string) json_encode($data, \JSON_UNESCAPED_UNICODE));

        return $data;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function fails(KernelBrowser $client, int $status, string $code, string $method, string $url, ?array $body = null): array
    {
        $data = $this->api($client, $method, $url, $body);
        self::assertSame([$status, $code], [$client->getResponse()->getStatusCode(), $data['error']['code'] ?? null], (string) json_encode([$body, $data], \JSON_UNESCAPED_UNICODE));

        return $data['error'];
    }

    private function login(KernelBrowser $client): Company
    {
        $company = $this->newCompany();
        $owner = $company->getUser();
        self::assertNotNull($owner);
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return $company;
    }

    /** Сотрудник компании с одним правом на «Финансы». */
    private function loginMember(KernelBrowser $client, Company $company, AccessLevel $level): void
    {
        $company = $this->em()->find(Company::class, $company->getId());
        self::assertInstanceOf(Company::class, $company);
        $member = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Финансы '.$level->value, [Module::FINANCE->value => $level->value], $company);
        $this->em()->persist($member);
        $this->em()->persist($role);
        $this->em()->persist(CompanyMemberBuilder::aMember()->withId(Uuid::uuid4()->toString())->withCompany($company)->withUser($member)->withAccessRole($role)->build());
        $this->em()->flush();
        $client->loginUser($member);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }

    private function newCompany(): Company
    {
        $user = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(random_int(10000, 99999))->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();

        return $company;
    }
}
