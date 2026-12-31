<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Отчёт «Баланс» на дату. Суммы — минимальные единицы валюты книги, строкой. */
#[OA\Schema(required: ['today', 'date', 'currency', 'digits', 'initialized', 'startDate', 'started', 'permissions', 'asset', 'passive', 'difference', 'compare', 'drafts', 'sync', 'rows'])]
final readonly class BalanceReportView
{
    /**
     * @param string $today сегодня по Москве
     * @param string|null $currency null — валюта книги не выбрана
     * @param int $digits знаков после запятой у валюты
     * @param bool $initialized учёт начат: проведены начальные остатки
     * @param bool $started на дату отчёта учёт уже вёлся; иначе строк и итогов нет
     * @param array{manage: bool, prepare: bool} $permissions
     * @param string $difference актив минус пассив
     * @param int $drafts черновиков с датой не позже даты отчёта
     * @param BalanceReportSync|null $sync только с правом `manage` и начатым учётом
     * @param list<BalanceReportRow> $rows в порядке «Статей баланса», группа перед вложенными
     */
    public function __construct(
        #[OA\Property(type: 'string', format: 'date')]
        public string $today,
        #[OA\Property(type: 'string', format: 'date')]
        public string $date,
        public ?string $currency,
        public int $digits,
        public bool $initialized,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public ?string $startDate,
        public bool $started,
        #[OA\Property(type: 'object', required: ['manage', 'prepare'], properties: [
            new OA\Property(property: 'manage', type: 'boolean'),
            new OA\Property(property: 'prepare', type: 'boolean'),
        ])]
        public array $permissions,
        public string $asset,
        public string $passive,
        public string $difference,
        public ?BalanceReportCompare $compare,
        public int $drafts,
        public ?BalanceReportSync $sync,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceReportRow::class)))]
        public array $rows,
    ) {
    }
}
