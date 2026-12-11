<?php

declare(strict_types=1);

namespace App\Cash\MessageHandler;

use App\Cash\Application\AiCategorization\RequestCashAiCategorizationAction;
use App\Cash\Application\DTO\CashCategorizationHistoryCase;
use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\Review\CloseCashCategoryReviewAction;
use App\Cash\Application\Service\AiCategorization\CashCategorizationBatchPayload;
use App\Cash\Application\Service\AiCategorization\CashCategorizationPayloadMapper;
use App\Cash\Application\Service\AiCategorization\CashCategoryAiCheckGate;
use App\Cash\Entity\Review\CashCategoryAiCheck;
use App\Cash\Infrastructure\Query\CashCategorizationQuery;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Message\RequestCashCategoryAiCheckMessage;
use App\Cash\Repository\Review\CashCategoryAiCheckRepository;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * ИИ-перепроверка статей месяца: операции уходят в задачи `categorize_transactions` без текущей статьи — её нет ни
 * в операции, ни в примерах, ни в истории контрагента. Ответы принимает `CashCategoryAiCheckResultConsumer`.
 *
 * Строки запроса пишутся одной транзакцией под блокировкой проверки, задачи ставятся после commit. Повтор сообщения
 * видит неотвеченный запрос и ничего не делает; задача, не поставленная из-за сбоя, освободится через сутки.
 */
#[AsMessageHandler]
final class RequestCashCategoryAiCheckHandler
{
    /** Операций за один запрос: около 12 ₽. */
    private const MAX_OPERATIONS = 1000;

    public function __construct(
        private readonly CashCategoryAiCheckGate $gate,
        private readonly CashCategorizationQuery $query,
        private readonly CashCategoryReviewQuery $reviewQuery,
        private readonly CashCategoryAiCheckRepository $checks,
        private readonly CashCategorizationPayloadMapper $mapper,
        private readonly CashCategorizationBatchPayload $batchPayload,
        private readonly AiTaskFacadeInterface $ai,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(RequestCashCategoryAiCheckMessage $message): void
    {
        $companyId = $message->companyId;
        $context = ['companyId' => $companyId, 'month' => $message->month];
        $this->logger->info('AI category check started.', $context);

        $now = $this->clock->now();
        $month = CashCategoryReviewMonth::fromKey($message->month, $now);
        $categories = $this->query->findLeafCategories($companyId);
        $refusal = match (true) {
            null === $month => 'month is not available',
            $this->reviewQuery->isClosed($companyId, $month) => 'month is closed',
            [] === $categories || \count($categories) > RequestCashAiCategorizationAction::MAX_CATEGORIES => 'category tree does not fit the contract',
            default => $this->gate->refusal($companyId),
        };
        if (null === $month || null !== $refusal) {
            $this->logger->info('AI category check skipped.', [...$context, 'reason' => $refusal]);

            return;
        }

        $cases = array_values(array_filter(
            $this->query->findAiCheckCandidates($companyId, $month->start, $month->next(), $this->gate->waitingSince(), self::MAX_OPERATIONS),
            fn (CashCategorizationHistoryCase $case): bool => $this->mapper->isRepresentable($case->operation),
        ));
        $ids = array_map(static fn (CashCategorizationHistoryCase $case): string => $case->operation->id, $cases);
        $tasks = [];
        foreach (array_chunk($cases, RequestCashAiCategorizationAction::BATCH_SIZE) as $batch) {
            $key = 'cash-ai-check:'.Uuid::uuid7()->toString();
            $tasks[] = [
                'key' => $key,
                'taskId' => $this->ai->taskIdFor($companyId, RequestCashAiCategorizationAction::TASK_TYPE, $key),
                'cases' => $batch,
                'payload' => $this->batchPayload->build($companyId, $categories, array_map(static fn (CashCategorizationHistoryCase $c) => $c->operation, $batch), $now, $ids),
            ];
        }

        $saved = $this->entityManager->wrapInTransaction(function () use ($companyId, $month, $cases, $ids, $tasks, $message, $now): bool {
            CloseCashCategoryReviewAction::lock($this->entityManager, $companyId);
            // Пока собирались пачки: месяц закрыли, другое нажатие записало запрос или его ответ исчерпал лимит.
            if ($this->reviewQuery->isClosed($companyId, $month) || null !== $this->gate->refusal($companyId)) {
                return false;
            }
            $existing = $this->checks->findByTransactions($companyId, $ids);
            // …или уже пришёл ответ об этих же статьях: кандидаты такими не бывают.
            foreach ($cases as $case) {
                $check = $existing[$case->operation->id] ?? null;
                if (null !== $check?->getAnsweredAt() && $check->getCheckedCategoryId() === $case->categoryId) {
                    return false;
                }
            }
            foreach ($tasks as $task) {
                foreach ($task['cases'] as $case) {
                    $check = $existing[$case->operation->id] ?? null;
                    if (null === $check) {
                        $this->entityManager->persist(new CashCategoryAiCheck($case->operation->id, $companyId, $task['taskId'], $case->categoryId, $message->userId, $now));
                    } else {
                        $check->request($task['taskId'], $case->categoryId, $message->userId, $now);
                    }
                }
            }

            return true;
        });
        if (!$saved) {
            $this->logger->info('AI category check skipped.', [...$context, 'reason' => 'changed while preparing']);

            return;
        }
        foreach ($tasks as $task) {
            $this->ai->requestTask($companyId, RequestCashAiCategorizationAction::TASK_TYPE, $task['payload'], $task['key'], $message->userId);
        }
        $this->ai->recordRun($companyId, RequestCashAiCategorizationAction::TASK_TYPE, requested: \count($cases), tasks: \count($tasks));
        $this->logger->info('AI category check requested.', [...$context, 'operations' => \count($cases), 'tasks' => \count($tasks)]);
    }
}
