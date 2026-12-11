<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AiCategorization;

use App\Cash\Application\AiCategorization\RequestCashAiCategorizationAction;
use App\Cash\Application\DTO\CashCategorizationCategory;
use App\Cash\Infrastructure\Query\CashCategorizationQuery;
use App\Cash\Repository\Review\CashCategoryAiCheckRepository;
use App\ServiceGateway\Application\DTO\AiTaskResult;
use App\ServiceGateway\Enum\AiResultStatus;
use App\ServiceGateway\Facade\AiTaskResultConsumerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Ответ ИИ-перепроверки статей: мнение ИИ рядом со статьёй операции, сама статья не меняется.
 *
 * Тот же task_type, что у подсказок: задачи подсказок здесь чужие — строк с их task_id нет. Вызывается импортом
 * ServiceGateway внутри его транзакции. Операция без ответа (сбой задачи, нет в ответе) удаляется: её спросят снова.
 */
final readonly class CashCategoryAiCheckResultConsumer implements AiTaskResultConsumerInterface
{
    public function __construct(
        private CashCategoryAiCheckRepository $checks,
        private CashCategorizationQuery $query,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function supports(string $taskType): bool
    {
        return RequestCashAiCategorizationAction::TASK_TYPE === $taskType;
    }

    public function consume(AiTaskResult $result): void
    {
        $checks = $this->checks->findWaitingByTask($result->companyId, $result->taskId);
        if ([] === $checks) {
            return;
        }

        $failed = \in_array($result->status, [AiResultStatus::FAILED, AiResultStatus::REJECTED], true) || null === $result->output;
        $items = $failed ? [] : CashCategorizationOutput::items($result->output ?? []);
        if (null === $items) {
            $this->logger->error('AI category check output violates the contract.', ['companyId' => $result->companyId, 'taskId' => $result->taskId]);
            $items = [];
        }
        $eligible = array_fill_keys(array_map(
            static fn (CashCategorizationCategory $c): string => $c->id,
            $this->query->findLeafCategories($result->companyId),
        ), true);

        foreach ($checks as $check) {
            $item = $items[$check->getTransactionId()] ?? null;
            if (null === $item) {
                $this->entityManager->remove($check);
            } else {
                $check->answer(isset($eligible[$item['categoryId'] ?? '']) ? $item['categoryId'] : null, $item['confidence'], $this->clock->now());
            }
        }
        $this->logger->info('AI category check answered.', ['companyId' => $result->companyId, 'taskId' => $result->taskId, 'operations' => \count($checks), 'status' => $result->status->value]);
    }
}
