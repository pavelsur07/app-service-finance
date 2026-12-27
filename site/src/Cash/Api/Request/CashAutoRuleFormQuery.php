<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

/** Источник черновика формы правила (GET /api/cash/auto-rules/form) — имена как у страниц new/edit. */
final readonly class CashAutoRuleFormQuery
{
    public function __construct(
        /** Правило для правки; нет — новое правило. */
        public ?string $id = null,
        /** Новое правило: ключ кандидата (64 hex) или id поиска фразы. */
        public ?string $candidate = null,
        /** Новое правило: операция-источник. */
        public ?string $fromTransaction = null,
        /** Новое правило: подтверждённое назначение статьи пакетом. */
        public ?string $fromBatch = null,
        /** Правка: id поиска фразы-исключения для текущей редакции. */
        public ?string $exclusion = null,
    ) {
    }
}
