<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api\AutoRule;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Вход, JSON-ответы и участники с ограниченным доступом для тестов API автоправил. */
trait AutoRuleApiTestTrait
{
    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }

    /** @return array<string, mixed> */
    private function getJson(KernelBrowser $client, string $url): array
    {
        $client->request('GET', $url);
        self::assertResponseIsSuccessful((string) $client->getResponse()->getContent());

        return $this->decode($client);
    }

    /** @return array<mixed> `{code, message}` */
    private function error(KernelBrowser $client, string $url, int $status): array
    {
        $client->request('GET', $url);
        self::assertResponseStatusCodeSame($status, (string) $client->getResponse()->getContent());
        $body = $this->decode($client);
        self::assertIsArray($body['error'] ?? null);

        return $body['error'];
    }

    /** @return array<string, mixed> */
    private function decode(KernelBrowser $client): array
    {
        self::assertStringStartsWith('application/json', (string) $client->getResponse()->headers->get('Content-Type'));
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    /** Участник компании с правами на финансы `read`, `write` или без них (''). */
    private function member(Company $company, int $index, string $finance): User
    {
        // После запроса клиента EntityManager мог быть очищен — компания перечитывается.
        $company = $this->em()->find(Company::class, $company->getId()) ?? $company;
        $user = UserBuilder::aUser()->withIndex($index)->build();
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Финансы '.$finance, '' === $finance ? [] : ['finance' => $finance], $company);
        foreach ([$user, $role, CompanyMemberBuilder::aMember()->withId(Uuid::uuid7()->toString())->withCompany($company)->withUser($user)->withAccessRole($role)->build()] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        return $user;
    }
}
