<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\ServiceGateway\Application\DTO\AiTaskResult;
use App\ServiceGateway\Enum\AiResultStatus;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use App\ServiceGateway\Facade\AiTaskResultConsumerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

final readonly class PLAssistantTasks implements AiTaskResultConsumerInterface
{
    private const TTL = 1800;
    public const DUPLICATES = 'pl_duplicates';
    public const ADVICE = 'pl_advice';

    public function __construct(
        private AiTaskFacadeInterface $ai,
        #[Autowire(service: 'cache.pl_assistant')]
        private CacheItemPoolInterface $cache,
        private LockFactory $locks,
        private \Symfony\Component\Clock\ClockInterface $clock = new \Symfony\Component\Clock\NativeClock(),
    ) {
    }

    public function supports(string $taskType): bool
    {
        return in_array($taskType, [self::DUPLICATES, self::ADVICE], true);
    }

    /**
     * @param array<string,mixed> $payload
     *
     * @return array{state:string,output?:array<string,mixed>}
     */
    public function lookup(string $companyId, string $userId, string $type, string $revision, array $payload, bool $start): array
    {
        if (!$this->ai->isEnabledForCompany($companyId)) {
            return ['state' => 'disabled'];
        }
        $key = hash('sha256', serialize([$companyId, $userId, $type, 'v1', $revision, $payload]));
        $lock = $this->locks->createLock('pl-assistant-'.$key);
        if (!$lock->acquire()) {
            return ['state' => 'pending'];
        }
        try {
            $item = $this->cache->getItem($key);
            $cached = $item->get();
            $taskId = $cached['id'] ?? null;
            $retryKey = null;
            if (is_string($taskId)) {
                $answer = $this->cache->getItem($this->resultKey($companyId, $type, $taskId))->get();
                if (is_array($answer)) {
                    return ['state' => 'ready', 'output' => $answer];
                }
                $retryKey = false === $answer ? null : $cached['key'];
                if (false !== $answer && $this->clock->now()->getTimestamp() - $cached['started'] < 900) {
                    return ['state' => 'pending'];
                }
                if (!$start) {
                    return ['state' => 'failed'];
                }
            }
            if (!$start) {
                return ['state' => 'stale'];
            }
            if ($this->ai->budgetFor($companyId)->exceeded()) {
                return ['state' => 'budget'];
            }
            $generation = $retryKey ?? $key.'.'.bin2hex(random_bytes(12));
            $taskId = $this->ai->taskIdFor($companyId, $type, $generation);
            if (!$this->cache->save($item->set(['id' => $taskId, 'key' => $generation, 'started' => $this->clock->now()->getTimestamp()])->expiresAfter(self::TTL))) {
                return ['state' => 'failed'];
            }
            try {
                $sent = $this->ai->requestTask($companyId, $type, $payload, $generation, $userId);
            } finally {
                if (!isset($sent)) {
                    $this->cache->deleteItem($key);
                }
            }

            return ['state' => null === $sent ? 'disabled' : 'pending'];
        } finally {
            $lock->release();
        }
    }

    public function consume(AiTaskResult $result): void
    {
        if (!$this->supports($result->taskType)) {
            return;
        }
        $item = $this->cache->getItem($this->resultKey($result->companyId, $result->taskType, $result->taskId));
        $valid = in_array($result->status, [AiResultStatus::ACCEPTED, AiResultStatus::NEEDS_REVIEW], true);
        if (!$item->isHit() && !$this->cache->save($item->set($valid ? ($result->output ?? false) : false)->expiresAfter(self::TTL))) {
            throw new \RuntimeException('Не удалось сохранить ответ помощника ОПиУ.');
        }
    }

    private function resultKey(string $companyId, string $type, string $taskId): string
    {
        return hash('sha256', $companyId.'|'.$type.'|'.$taskId);
    }
}
