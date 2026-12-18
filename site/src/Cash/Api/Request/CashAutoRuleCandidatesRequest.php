<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

/** Кандидаты автоправил (GET /api/cash/auto-rules/candidates); непустой, но не найденный параметр — 404. */
final readonly class CashAutoRuleCandidatesRequest
{
    public function __construct(
        /** UUID задачи поиска фразы — открыть её проверку. */
        public ?string $search = null,
        /** UUID правила — поиск фразы-исключения для его текущей версии. */
        public ?string $rule = null,
    ) {
    }
}
