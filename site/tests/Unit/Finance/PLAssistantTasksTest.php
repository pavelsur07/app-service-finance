<?php

declare(strict_types=1);

namespace App\Tests\Unit\Finance;

use App\Finance\Application\Service\PLAssistantTasks;
use App\ServiceGateway\Application\DTO\AiCompanyBudget;
use App\ServiceGateway\Application\DTO\AiTaskResult;
use App\ServiceGateway\Enum\AiResultStatus;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class PLAssistantTasksTest extends TestCase
{
    public function testScopeRetryAndImport(): void
    {
        $gateway = $this->createMock(AiTaskFacadeInterface::class);
        $gateway->method('isEnabledForCompany')->willReturn(true);
        $gateway->method('budgetFor')->willReturn(new AiCompanyBudget(10, 0, 10, 0, 7));
        $gateway->method('taskIdFor')->willReturn('task');
        $gateway->expects(self::once())->method('requestTask')->willReturn('task');
        $tasks = new PLAssistantTasks($gateway, new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        $type = PLAssistantTasks::DUPLICATES;
        $fetch = static fn (bool $start = false, string $user = 'u', string $rev = 'a') => $tasks->lookup('company', $user, $type, $rev, [], $start);
        self::assertSame('pending', $fetch(true)['state']);
        self::assertSame('pending', $fetch(true)['state']);
        $answer = static fn (string $company) => new AiTaskResult('task', $type, $company, AiResultStatus::NEEDS_REVIEW, ['pairs' => []], [], null, 'trace', [], null, 0, 0, null, new \DateTimeImmutable());
        $tasks->consume($answer('other'));
        self::assertSame('pending', $fetch()['state']);
        $tasks->consume($answer('company'));
        self::assertSame('ready', $fetch()['state']);
        self::assertSame('stale', $fetch(false, 'other')['state']);
        self::assertSame('stale', $fetch(false, 'u', 'b')['state']);
    }
}
