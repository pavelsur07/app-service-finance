<?php

declare(strict_types=1);

namespace App\Balance\MessageHandler;

use App\Balance\Application\ProcessAccrualAction;
use App\Balance\Message\PostAccrualMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PostAccrualMessageHandler
{
    public function __construct(private ProcessAccrualAction $process)
    {
    }

    public function __invoke(PostAccrualMessage $message): void
    {
        ($this->process)($message->companyId, $message->sourceId);
    }
}
