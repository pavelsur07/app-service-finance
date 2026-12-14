<?php

declare(strict_types=1);

namespace App\Cash\EventSubscriber;

use App\Cash\Infrastructure\Query\CashAutoRuleRunStore;
use App\Cash\Message\ApplyCashAutoRuleRunItem;
use App\Cash\Message\EnqueueCashAutoRuleRun;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final readonly class CashAutoRuleRunFailureSubscriber implements EventSubscriberInterface
{
    public function __construct(private CashAutoRuleRunStore $runs)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageFailedEvent::class => 'onMessageFailed'];
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }
        $message = $event->getEnvelope()->getMessage();
        if ($message instanceof ApplyCashAutoRuleRunItem) {
            $this->runs->finishItem($message->companyId, $message->runId, $message->transactionId, 'failed');
        } elseif ($message instanceof EnqueueCashAutoRuleRun) {
            $this->runs->markDispatchFailed($message->companyId, $message->runId);
        }
    }
}
