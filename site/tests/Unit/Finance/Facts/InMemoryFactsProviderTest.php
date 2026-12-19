<?php

declare(strict_types=1);

namespace App\Tests\Unit\Finance\Facts;

use App\Company\Entity\Company;
use App\Finance\Entity\PLCategory;
use App\Finance\Facts\InMemoryFactsProvider;
use App\Finance\Report\PlReportPeriod;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class InMemoryFactsProviderTest extends TestCase
{
    public function testLooksUpCodeCaseInsensitively(): void
    {
        $provider = new InMemoryFactsProvider(['rev_wb' => 10.0, 'REV_WB ' => 5.0, 'COGS' => -3.0]);
        $company = $this->createMock(Company::class);
        $period = PlReportPeriod::forMonth(new \DateTimeImmutable('2026-01-01'));
        $category = static fn (?string $code): PLCategory => (new PLCategory(Uuid::uuid4()->toString(), $company))->setCode($code);

        self::assertSame(15.0, $provider->value($company, $period, $category('Rev_Wb')));
        self::assertSame(-3.0, $provider->value($company, $period, $category('cogs')));
        self::assertSame(0.0, $provider->value($company, $period, $category('UNKNOWN')));
        self::assertSame(0.0, $provider->value($company, $period, $category(null)));
    }
}
