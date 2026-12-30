<?php

declare(strict_types=1);

namespace App\Balance\MessageHandler;

use App\Balance\Application\ProcessCashPostingAction;
use App\Balance\Message\PostCashMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PostCashMessageHandler
{
    public function __construct(private ProcessCashPostingAction $process)
    {
    }

    public function __invoke(PostCashMessage $message): void
    {
        ($this->process)($message->companyId, $message->sourceId);
    }
}
