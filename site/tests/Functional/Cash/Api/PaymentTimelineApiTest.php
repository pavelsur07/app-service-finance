<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Functional\Cash\Api\AutoRule\AutoRuleApiTestTrait;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

final class PaymentTimelineApiTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    public function testWriteScope(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($user)->build();
        $other = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($user)->build();
        $category = new \App\Cash\Entity\Transaction\CashflowCategory(Uuid::uuid7()->toString(), $other);
        $category->setName('Расходы');
        $plan = new \App\Cash\Entity\PaymentPlan\PaymentPlan(Uuid::uuid7()->toString(), $other, $category, new \DateTimeImmutable('today'), '10.00');
        foreach ([$user, $company, $other, $category, $plan] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $reader = $this->member($company, 89001, 'read');
        $this->login($client, $user, $company);
        $url = '/api/cash/payment-calendar/change';
        $body = ['action' => 'pay', 'ids' => [$plan->getId()]];
        foreach (['pay', 'approve'] as $action) {
            $client->jsonRequest('POST', $url, ['action' => $action] + $body, ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')]);
            self::assertResponseStatusCodeSame(404);
        }
        $fill = '/api/cash/payment-calendar/fill';
        $suggest = ['mode' => 'suggest', 'month' => date('Y-m')];
        $client->jsonRequest('POST', $fill, $suggest);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('POST', $fill, $suggest, ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')]);
        self::assertResponseIsSuccessful();
        $reconcile = '/api/cash/payment-calendar/reconcile';
        $period = ['from' => date('Y-m-d'), 'to' => date('Y-m-d')];
        $client->jsonRequest('POST', $reconcile, $period);
        self::assertResponseStatusCodeSame(403);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')];
        $client->jsonRequest('POST', $reconcile, $period, $headers);
        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode((string) $client->getResponse()->getContent(), true)['rows']);
        $client->jsonRequest('POST', $reconcile, ['from' => '2026-02-31'] + $period, $headers);
        self::assertResponseStatusCodeSame(422);
        $client->jsonRequest('POST', $reconcile, $period + ['decisions' => ['x' => 'confirm']], $headers);
        self::assertResponseStatusCodeSame(422);
        $client->jsonRequest('POST', $reconcile, $period + ['decisions' => [str_repeat('a', 64) => 'confirm']], $headers);
        self::assertResponseStatusCodeSame(409);
        $this->login($client, $reader, $company);
        $client->jsonRequest('POST', $reconcile, $period, ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')]);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('POST', $fill, $suggest, ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')]);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('POST', $url, $body, ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testRead(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $url = '/api/cash/payment-calendar?from=2026-10-19&to=2026-11-01';
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame(['0.00', []], [$data['closing'], $data['outside']]);
        $client->request('GET', $url.'&currency=USD');
        self::assertResponseIsSuccessful();
        self::assertSame('USD', json_decode((string) $client->getResponse()->getContent(), true)['currency']);
        $client->request('GET', $url.'&currency=XXX');
        self::assertResponseStatusCodeSame(422);
        $client->request('GET', $url.'&accounts[]='.Uuid::uuid7()->toString());
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', $url.'&to=2026-02-31');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('domain_rule_violated', json_decode((string) $client->getResponse()->getContent(), true)['error']['code'] ?? null);
    }
}
