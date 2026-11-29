<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Application\Action;

use App\MarketplaceOperations\Enum\OperationKind;
use App\MarketplaceOzon\Application\Service\OzonAccrualTypeDictionary;
use App\MarketplaceOzon\Infrastructure\Query\OzonTranslationStore;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Черновик ИИ для каждого нового кода без решения (`DATA.md` §9.4): ставит задачу
 * `marketplace_source_type_draft` от компании платформы: справочник кодов общий, утечки данных
 * клиента нет, поэтому подключение компаний к ИИ не учитывается — нужен только общий выключатель.
 *
 * Официальное название определяет версию черновика. Номер задачи пишется до постановки,
 * результат применяется только к этой версии. Сервис выключен или недоступен — запрос
 * повторится следующим прогоном. Вызывать вне транзакции.
 */
final readonly class RequestOzonSourceTypeDraftsAction
{
    public const TASK_TYPE = 'marketplace_source_type_draft';

    public function __construct(
        private OzonTranslationStore $store,
        private OzonAccrualTypeDictionary $dictionary,
        private AiTaskFacadeInterface $ai,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int поставлено задач
     */
    public function __invoke(): int
    {
        if (!$this->ai->isServiceEnabled()) {
            return 0;
        }
        $pending = $this->store->pendingDrafts();
        if ([] === $pending) {
            return 0;
        }
        $names = $this->dictionary->names();

        $kinds = array_map(static fn (OperationKind $k): array => ['code' => $k->value, 'level' => $k->level()->value, 'title' => $k->label()], OperationKind::cases());
        $examples = [];
        foreach ($this->store->decidedSourceTypes() as $sourceType => $decided) {
            $examples[] = ['source_type' => $sourceType, 'name' => $decided['name'], 'kind' => $decided['kind']->value];
        }

        $requested = 0;
        foreach ($pending as $row) {
            $sourceType = $row['source_type'];
            $name = $names[$sourceType] ?? null;
            if (null === $name || null !== OzonTranslationStore::seedKind($sourceType)) {
                continue;
            }

            $previous = $row['draft'];
            $sameName = null !== $previous && $name === ($previous['source_name'] ?? $row['name']);
            if ($sameName && !$row['stale'] && 'retry' !== ($previous['status'] ?? null)) {
                continue;
            }

            $key = $this->requestKey($sourceType, $name, $previous, $sameName);
            $previousSign = $sameName ? ($previous['source_sign'] ?? null) : null;
            $sign = is_string($previousSign) ? $previousSign : ($row['debit'] ? 'debit' : 'credit');
            $taskId = $this->ai->taskIdFor(AiTaskFacadeInterface::PLATFORM_COMPANY_ID, self::TASK_TYPE, $key);
            if (!$this->store->startDraft($sourceType, $previous, [
                'task_id' => $taskId,
                'request_key' => $key,
                'source_name' => $name,
                'source_sign' => $sign,
                'status' => 'requested',
                'requested_at' => $this->clock->now()->format(\DATE_ATOM),
            ])) {
                continue;
            }

            try {
                $accepted = $this->ai->requestTask(AiTaskFacadeInterface::PLATFORM_COMPANY_ID, self::TASK_TYPE, [
                    'channel' => 'ozon',
                    'source_type' => $sourceType,
                    'name' => mb_substr($name, 0, 255),
                    'sign' => $sign,
                    'kinds' => $kinds,
                    'examples' => \array_slice($examples, 0, 200),
                ], $key);
            } catch (\Throwable $e) {
                $this->store->finishDraft($taskId, ['status' => 'retry']);
                $this->logger->warning('Ozon source type draft request failed, will retry.', ['sourceType' => $sourceType, 'error' => $e->getMessage()]);
                continue;
            }
            if (null === $accepted) {
                // сервис выключили между проверкой и постановкой — повторим следующим прогоном
                $this->store->finishDraft($taskId, ['status' => 'retry']);
                continue;
            }
            ++$requested;
        }

        return $requested;
    }

    /** @param array<string, mixed>|null $previous */
    private function requestKey(string $sourceType, string $name, ?array $previous, bool $sameName): string
    {
        if ($sameName) {
            $key = $previous['request_key'] ?? null;

            return is_string($key) ? $key : $sourceType;
        }

        // После смены A → B → A нужен новый ответ, а повтор запроса использует сохранённый ключ.
        $previousTask = $previous['task_id'] ?? null;

        return $sourceType.':'.hash('sha256', $name."\n".(is_string($previousTask) ? $previousTask : ''));
    }
}
