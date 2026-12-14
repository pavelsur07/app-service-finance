<?php

declare(strict_types=1);

namespace App\Cash\Application\AutoRule;

use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Cash\Exception\CashAutoRuleRunException;
use App\Cash\Infrastructure\Query\CashAutoRuleRunStore;
use App\Cash\Message\EnqueueCashAutoRuleRun;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class EnqueueCashAutoRulesAction
{
    public function __construct(
        private MessageBusInterface $bus,
        private Connection $db,
        private CashAutoRuleRunStore $runs,
    ) {
    }

    public function confirm(string $companyId, string $actorId, string $runId, bool $replaceConfirmed): void
    {
        $this->db->transactional(function () use ($companyId, $actorId, $runId, $replaceConfirmed): void {
            $run = $this->runs->find($companyId, $runId, lock: true);
            if (null === $run || $run['actor_id'] !== $actorId) {
                throw new CashAutoRuleRunException('Предпросмотр недоступен. Проверьте период заново.');
            }
            if (null === $run['confirmed_at']
                && CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED->value === $run['filters']['mode'] && !$replaceConfirmed) {
                throw new CashAutoRuleRunException('Подтвердите замену автоматически назначенных значений.');
            }
            if ([] === $this->runs->pendingAfter($companyId, $runId, '00000000-0000-0000-0000-000000000000')) {
                if (null === $run['confirmed_at']) {
                    throw new CashAutoRuleRunException('В предпросмотре нет изменений для применения.');
                }

                return;
            }

            // Обработчик сначала блокирует уже существующую запись. Он дождётся коммита
            // или увидит прежний предпросмотр при откате после ошибки отправки.
            $this->runs->confirm($companyId, $runId);
            $this->bus->dispatch(new EnqueueCashAutoRuleRun($companyId, $runId));
        });
    }
}
