<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;

final class CashTransactionCurrencyFilterTest extends WebTestCaseBase
{
    public function testIndexRejectsUnsupportedCurrency(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = UserBuilder::aUser()->withEmail('cash-currency-invalid@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $em->persist($owner);
        $em->persist($company);
        $em->flush();

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $client->request('GET', '/finance/cash-transactions/?currency=BTC');

        self::assertResponseRedirects('/finance/cash-transactions/');
    }
}
