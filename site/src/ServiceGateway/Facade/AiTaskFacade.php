<?php

declare(strict_types=1);

namespace App\ServiceGateway\Facade;

use App\ServiceGateway\Application\DTO\AiCompanyBudget;
use App\ServiceGateway\Application\DTO\AiCompanyOverview;
use App\ServiceGateway\Application\Service\AiBudget;
use App\ServiceGateway\Application\Service\AiRunJournal;
use App\ServiceGateway\Application\Service\AiServiceAccess;
use App\ServiceGateway\Enum\AiAccessState;
use App\ServiceGateway\Infrastructure\Query\AiUsageQuery;
use App\ServiceGateway\Message\SubmitAiTaskMessage;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Webmozart\Assert\Assert;

final readonly class AiTaskFacade implements AiTaskFacadeInterface
{
    /** Пространство имён UUIDv5 для task_id: один ключ повтора — один task_id. */
    private const TASK_ID_NAMESPACE = '0192f0a0-5a1d-7e3c-8a5e-6f0d1c2b3a49';

    public function __construct(
        private AiServiceAccess $access,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private AiRunJournal $runs,
        private AiBudget $budget,
        private AiUsageQuery $usage,
    ) {
    }

    public function requestTask(
        string $companyId,
        string $taskType,
        array $payload,
        string $idempotencyKey,
        ?string $requestedByUserId = null,
    ): ?string {
        Assert::uuid($companyId);
        // Канонический вид: сервис нормализует UUID, и `ABC…`/`abc…` должны дать один task_id.
        $companyId = strtolower($companyId);
        if (null !== $requestedByUserId) {
            Assert::uuid($requestedByUserId);
        }
        if (!$this->access->isEnabledForCompany($companyId)) {
            $this->logger->info('AI task skipped: ai-service is disabled for the company.', [
                'companyId' => $companyId,
                'taskType' => $taskType,
            ]);

            return null;
        }

        // Повтор с тем же ключом возвращает тот же task_id, под которым придёт результат.
        $taskId = $this->taskIdFor($companyId, $taskType, $idempotencyKey);
        $this->bus->dispatch(new SubmitAiTaskMessage(
            taskId: $taskId,
            taskType: $taskType,
            companyId: $companyId,
            idempotencyKey: self::wireKey($idempotencyKey),
            requestedBy: $requestedByUserId ?? 'system',
            traceId: Uuid::uuid7()->toString(),
            createdAt: $this->clock->now()->format(\DATE_RFC3339),
            payload: $payload,
        ));
        $this->logger->info('AI task requested.', ['companyId' => $companyId, 'taskType' => $taskType, 'taskId' => $taskId]);

        return $taskId;
    }

    /**
     * Ключ повтора уходит и в заголовок `Idempotency-Key`: не-ASCII (коды WB по-русски) там искажается, и сервис
     * отвечает 422 `idempotency_key_mismatch`; контракт ограничивает ключ 200 символами. Такой ключ — хешем;
     * `task_id` считается от исходного ключа, поэтому ответ находит свою строку.
     */
    private static function wireKey(string $key): string
    {
        return 1 === preg_match('/^[\x21-\x7e](?:[\x20-\x7e]{0,198}[\x21-\x7e])?$/D', $key) ? $key : 'sha256:'.hash('sha256', $key);
    }

    public function taskIdFor(string $companyId, string $taskType, string $idempotencyKey): string
    {
        Assert::uuid($companyId);

        // Канонический вид: сервис нормализует UUID, и `ABC…`/`abc…` должны дать один task_id.
        return Uuid::uuid5(self::TASK_ID_NAMESPACE, strtolower($companyId)."\n".$taskType."\n".$idempotencyKey)->toString();
    }

    public function isEnabledForCompany(string $companyId): bool
    {
        return $this->access->isEnabledForCompany($companyId);
    }

    public function enabledCompanyIds(array $companyIds): array
    {
        return $this->access->enabledCompanyIds($companyIds);
    }

    public function connectedCompanyIds(): array
    {
        return $this->access->isEnabled() ? array_keys($this->access->grantedCompanies()) : [];
    }

    public function isServiceEnabled(): bool
    {
        return $this->access->isEnabled();
    }

    public function grantedCompanyIds(array $companyIds): array
    {
        return $this->access->grantedCompanyIds($companyIds);
    }

    public function budgetFor(string $companyId): AiCompanyBudget
    {
        return $this->budget->forCompany($companyId);
    }

    public function companyOverview(string $companyId, int $runs = 50): AiCompanyOverview
    {
        $month = $this->usage->monthTotals($companyId);

        return new AiCompanyOverview(
            serviceEnabled: $this->access->isEnabled(),
            enabledAt: $this->budget->enabledAt($companyId),
            budget: $this->budget->forCompany($companyId),
            resultsThisMonth: $month['results'],
            inputTokensThisMonth: $month['inputTokens'],
            outputTokensThisMonth: $month['outputTokens'],
            runs: $this->runs->recent($companyId, $runs),
        );
    }

    public function exhaustedCompanyIds(array $companyIds): array
    {
        return $this->budget->exhaustedAmong($companyIds);
    }

    public function adminAccessForCompanies(array $companyIds): array
    {
        if (!$this->access->isEnabled()) {
            return array_fill_keys($this->access->grantedCompanyIds($companyIds), ['state' => AiAccessState::SERVICE_OFF]);
        }

        $statuses = [];
        foreach ($this->budget->forCompanies($companyIds) as $companyId => $budget) {
            $statuses[$companyId] = ['state' => $budget['exhausted'] ? AiAccessState::EXHAUSTED : AiAccessState::ON];
            if (null !== $budget['ownLimit']) {
                $statuses[$companyId]['monthly_limit_rub'] = $budget['ownLimit'];
            }
        }

        return $statuses;
    }

    public function recordRun(
        string $companyId,
        string $taskType,
        int $requested = 0,
        int $tasks = 0,
        int $redispatched = 0,
        int $expired = 0,
        ?string $skippedReason = null,
        ?string $error = null,
    ): void {
        $this->runs->record($companyId, $taskType, $requested, $tasks, $redispatched, $expired, $skippedReason, $error);
    }
}
