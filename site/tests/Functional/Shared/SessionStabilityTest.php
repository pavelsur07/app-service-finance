<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Cash\Facade\CashFacade;
use App\Tests\Support\Cash\ControlStatement;
use App\Tests\Support\Kernel\WebTestCaseBase;

/**
 * Сессия хранится в Redis без блокировки: запрос, который её переписал, затирает записанное параллельно —
 * например, CSRF-токен, выданный соседней страницей. Поэтому читающий запрос не должен менять в ней ничего.
 */
final class SessionStabilityTest extends WebTestCaseBase
{
    public function testReadingRequestsLeaveTheSessionUntouched(): void
    {
        $client = static::createClient();
        $statement = ControlStatement::seed($this->em(), static::getContainer()->get(CashFacade::class), 9841);
        $client->loginUser($statement->owner);
        $this->setClientSessionValue($client, 'active_company_id', $statement->company->getId());
        // Пользователя запрос должен взять из БД, как в работе, а не готовым объектом из памяти теста.
        $this->em()->clear();
        $client->request('GET', '/finance/cash-transactions/assign');
        self::assertResponseIsSuccessful();
        $page = $this->session($client);
        self::assertArrayHasKey('_csrf/cash_api', $page['attributes']);
        sleep(1);

        foreach (['/api/cash/assignment-queue', '/api/cash/assignment-batches/last', '/finance/cash-transactions/assign'] as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSame($page, $this->session($client), $url);
        }
    }

    /** @return array{attributes: array<string, mixed>, updated: int} */
    private function session(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client): array
    {
        $session = $client->getRequest()->getSession();

        return ['attributes' => $session->all(), 'updated' => $session->getMetadataBag()->getLastUsed()];
    }
}
