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
    public function testProposalCannotChangeExistingFlowCodeOrReferences(): void
    {
        $gateway = $this->createMock(AiTaskFacadeInterface::class);
        $gateway->method('isEnabledForCompany')->willReturn(true);
        $gateway->method('budgetFor')->willReturn(new AiCompanyBudget(10, 0, 10, 0, 7));
        $gateway->method('taskIdFor')->willReturn('task');
        $gateway->method('requestTask')->willReturn('task');
        $tasks = new PLAssistantTasks($gateway, new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        $advice = new \App\Finance\Application\Service\PLAdvice($tasks, new \App\Finance\Application\Service\PLAudit(), new \App\Finance\Application\Service\PLCategoryTreeExporter(), new \App\Finance\Application\Service\PLCategoryNameSimilarity());
        $item = \App\Tests\Builders\Finance\PLCategoryBuilder::aPLCategory()->withName('Услуги')->withType(\App\Finance\Enum\PLCategoryType::SUBTOTAL)->withCode('SERV')->build();
        $ask = static fn (bool $start) => $advice->suggest('company', 'user', [$item], $item, 'edit', 'Услуги', 'Уточни название', $start);
        self::assertSame('pending', $ask(true)['state']);
        $output = ['reason' => 'Уточнить', 'flow' => 'INCOME', 'name' => 'Бухгалтерские услуги', 'code' => 'OTHER', 'parent' => 0, 'formula' => 'X'];
        $tasks->consume(new AiTaskResult('task', PLAssistantTasks::ADVICE, 'company', AiResultStatus::NEEDS_REVIEW, $output, [], null, 'trace', [], null, 0, 0, null, new \DateTimeImmutable()));
        self::assertSame(['name' => 'Бухгалтерские услуги'], (array) $ask(false)['fields']);
        self::assertSame('Услуги', $item->getName());
    }

    public function testServerMapsPairToActualIds(): void
    {
        $gateway = $this->createMock(AiTaskFacadeInterface::class);
        $gateway->method('isEnabledForCompany')->willReturn(true);
        $gateway->method('budgetFor')->willReturn(new AiCompanyBudget(10, 0, 10, 0, 7));
        $gateway->method('taskIdFor')->willReturn('task');
        $gateway->method('requestTask')->willReturn('task');
        $tasks = new PLAssistantTasks($gateway, new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        $suggestions = new \App\Finance\Application\Service\PLDuplicateSuggestions($tasks, new \App\Finance\Application\Service\PLCategoryTreeExporter());
        $a = \App\Tests\Builders\Finance\PLCategoryBuilder::aPLCategory()->withName('ФОТ')->build();
        $b = \App\Tests\Builders\Finance\PLCategoryBuilder::aPLCategory()->withName('Заработная плата')->build();
        $paths = [(string) $a->getId() => $a->getName(), (string) $b->getId() => $b->getName()];
        $suggestions->fetch('company', 'user', [$a, $b], $paths, true);
        $tasks->consume(new AiTaskResult('task', PLAssistantTasks::DUPLICATES, 'company', AiResultStatus::NEEDS_REVIEW, ['pairs' => [['a' => 0, 'b' => 1, 'reason' => 'Сверьте выплаты']]], [], null, 'trace', [], null, 0, 0, null, new \DateTimeImmutable()));
        self::assertSame(array_keys($paths), $suggestions->fetch('company', 'user', [$a, $b], $paths, false)['issues'][0]['ids']);
    }

    public function testRetryUsesSameKeyAndHonoursRevocation(): void
    {
        $gateway = $this->createMock(AiTaskFacadeInterface::class);
        $gateway->method('isEnabledForCompany')->willReturn(true, true, true, false);
        $gateway->method('budgetFor')->willReturn(new AiCompanyBudget(10, 0, 10, 0, 7));
        $gateway->method('taskIdFor')->willReturn('task');
        $keys = [];
        $gateway->method('requestTask')->willReturnCallback(static function ($company, $type, $payload, $key) use (&$keys) {
            $keys[] = $key;

            return 'task';
        });
        $clock = new \Symfony\Component\Clock\MockClock();
        $tasks = new PLAssistantTasks($gateway, new ArrayAdapter(), new LockFactory(new InMemoryStore()), $clock);
        $fetch = static fn (bool $start) => $tasks->lookup('company', 'user', PLAssistantTasks::DUPLICATES, 'a', [], $start);
        self::assertSame('pending', $fetch(true)['state']);
        $clock->sleep(910);
        self::assertSame('failed', $fetch(false)['state']);
        self::assertSame('pending', $fetch(true)['state']);
        self::assertSame([$keys[0], $keys[0]], $keys);
        self::assertSame('disabled', $fetch(false)['state']);
    }

    public function testLimitStopsDispatch(): void
    {
        $gateway = $this->createMock(AiTaskFacadeInterface::class);
        $gateway->method('isEnabledForCompany')->willReturn(true);
        $gateway->method('budgetFor')->willReturn(new AiCompanyBudget(10, 10, 100, 10, 7));
        $gateway->expects(self::never())->method('requestTask');
        $tasks = new PLAssistantTasks($gateway, new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        self::assertSame('budget', $tasks->lookup('company', 'user', PLAssistantTasks::DUPLICATES, 'a', [], true)['state']);
    }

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
