<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use Symfony\Component\DomCrawler\Crawler;

trait CashflowPageProps
{
    /** @return array<string, mixed> */
    private function reportProps(Crawler $crawler): array
    {
        $island = $crawler->filter('[data-island="cashflow-report"]');
        self::assertCount(1, $island);

        return json_decode((string) $island->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
    }
}
