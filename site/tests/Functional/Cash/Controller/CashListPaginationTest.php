<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Accounts\MoneyFund;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class CashListPaginationTest extends WebTestCaseBase
{
    /** @return iterable<array{string,string,string}> */
    public static function lists(): iterable
    {
        yield 'accounts' => ['/accounts/', 'a[href*="/accounts/"][href*="/edit"]', 'account'];
        yield 'funds' => ['/finance/funds', 'a[href*="/movement"]', 'fund'];
    }

    #[DataProvider('lists')]
    public function testEveryRecordIsAccessibleWithStableOrder(string $url, string $selector, string $kind): void
    {
        [$client] = $this->context($kind, 51);
        $first = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        if ('account' === $kind) {
            self::assertCount(1, $first->filter('[data-island="money-accounts"]'));
            $client->request('GET', '/api/cash/accounts');
            $accounts = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['accounts'];
            self::assertSame(array_map(static fn (int $i) => sprintf('Account %03d', $i), range(0, 50)), array_column($accounts, 'name'));

            return;
        }
        $ids = $first->filter($selector)->each(static fn ($a) => $a->attr('href'));
        self::assertCount(50, $ids);
        self::assertCount(1, $first->filter('nav[aria-label="Пагинация"]'));
        self::assertCount(1, $first->filter('a[aria-label="Вперёд"]'));
        $second = $client->request('GET', $url.(str_contains($url, '?') ? '&' : '?').'page=2');
        self::assertResponseIsSuccessful();
        $tail = $second->filter($selector)->each(static fn ($a) => $a->attr('href'));
        self::assertCount(1, $tail);
        self::assertSame([], array_intersect($ids, $tail));
        $small = $client->request('GET', $url.(str_contains($url, '?') ? '&' : '?').'page=2&limit=2');
        self::assertCount(2, $small->filter($selector));
        $next = $small->filter('a[aria-label="Вперёд"]')->attr('href');
        self::assertNotNull($next);
        parse_str((string) parse_url($next, \PHP_URL_QUERY), $query);
        self::assertSame('2', $query['limit']);
        self::assertSame('3', $query['page']);
    }

    #[DataProvider('lists')]
    public function testInvalidPaginationReturns422(string $url, string $selector, string $kind): void
    {
        [$client] = $this->context($kind, 1);
        foreach (['page=0', 'page=-1', 'page=abc', 'page[]=1', 'page=', 'page=2', 'limit=0', 'limit=201', 'limit[]=50', 'limit=1.5'] as $query) {
            $client->request('GET', $url.(str_contains($url, '?') ? '&' : '?').$query);
            self::assertSame(422, $client->getResponse()->getStatusCode(), $url.' '.$query);
        }
    }

    #[DataProvider('lists')]
    public function testReadOnlyMemberCanReadButCannotMutate(string $url, string $selector, string $kind): void
    {
        [$client, $company] = $this->context($kind, 1);
        $role = new \App\Company\Entity\CompanyRole(Uuid::uuid7()->toString(), 'Read finance', ['finance' => 'read'], $company);
        $reader = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail(Uuid::uuid7()->toString().'@example.test')->withRoles(['ROLE_COMPANY_USER'])->build();
        $member = \App\Tests\Builders\Company\CompanyMemberBuilder::aMember()->withId(Uuid::uuid7()->toString())->withCompany($company)->withUser($reader)->withRole(\App\Company\Entity\CompanyMember::ROLE_OPERATOR)->withStatus(\App\Company\Entity\CompanyMember::STATUS_ACTIVE)->withAccessRole($role)->build();
        foreach ([$role, $reader, $member] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($reader);
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.content-max')->filter('a[href*="/new"], a[href*="/movement"], button[data-confirm-action], form[method="post"][action*="/status"]'));
        $mutation = match ($kind) {
            'account' => '/api/cash/accounts',
            'fund' => '/finance/funds/new',
            default => throw new \LogicException('Unknown list fixture.'),
        };
        $client->request('POST', $mutation);
        self::assertContains($client->getResponse()->getStatusCode(), [403, 404]);
    }

    /** @return array{\Symfony\Bundle\FrameworkBundle\KernelBrowser, \App\Company\Entity\Company} */
    private function context(string $kind, int $count): array
    {
        $client = self::createClient();
        $user = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail(Uuid::uuid7()->toString().'@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($user)->build();
        $foreign = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($user)->build();
        foreach ([$user, $company, $foreign] as $entity) {
            $this->em()->persist($entity);
        }
        foreach ([$company, $foreign] as $owner) {
            for ($i = 0; $i < ($owner === $company ? $count : 1); ++$i) {
                $id = Uuid::uuid7()->toString();
                $entity = match ($kind) {
                    'account' => MoneyAccountBuilder::aMoneyAccount()->withId($id)->forCompany($owner)->withName(sprintf('Account %03d', $i))->build(),
                    'fund' => new MoneyFund($id, $owner, sprintf('Fund %03d', $i), 'RUB'),
                    default => throw new \LogicException('Unknown list fixture.'),
                };
                $this->em()->persist($entity);
            }
        }
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return [$client, $company];
    }
}
