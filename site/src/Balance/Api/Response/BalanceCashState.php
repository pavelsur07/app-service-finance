<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Книга и автопроведение: шапка экрана «Проводки ДДС». */
#[OA\Schema(required: ['revision', 'enabled', 'mine', 'initialized', 'startDate', 'today', 'currency', 'digits', 'undo'])]
final readonly class BalanceCashState
{
    /**
     * @param int $revision версия настроек: её присылает каждая запись
     * @param bool $mine проведение включил текущий пользователь
     * @param bool $initialized начальные остатки проведены
     * @param string $today сегодня по Москве
     * @param bool $undo последнее применение шаблона ещё можно отменить
     */
    public function __construct(
        public int $revision,
        public bool $enabled,
        public bool $mine,
        public bool $initialized,
        #[OA\Property(type: 'string', format: 'date')]
        public string $startDate,
        #[OA\Property(type: 'string', format: 'date')]
        public string $today,
        public string $currency,
        public int $digits,
        public bool $undo,
    ) {
    }
}
