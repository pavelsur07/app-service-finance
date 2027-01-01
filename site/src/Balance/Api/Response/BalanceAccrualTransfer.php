<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Сверка документов ОПиУ с проводками: расчёт без записи. */
#[OA\Schema(required: ['from', 'date', 'digest', 'matched', 'total', 'missing', 'ready', 'cost', 'manualProfit', 'manual', 'manualAmount', 'manualPartial', 'manualIssues', 'issues'])]
final readonly class BalanceAccrualTransfer
{
    /**
     * @param string $digest присылается при передаче
     * @param int $ready документов передаст один запрос
     * @param string $cost себестоимость, которая не начисляется, в минимальных единицах валюты
     * @param int $manualProfit ручных документов на счёте прибыли: возможен двойной учёт
     * @param int $manual документов открытых месяцев, которые проводят вручную: месяц закрыть не мешают
     * @param string $manualAmount их влияние на прибыль в минимальных единицах валюты
     * @param int $manualPartial у скольких из них влияние известно не полностью
     * @param list<BalanceCashIssue> $manualIssues до 100 таких документов
     * @param list<BalanceCashIssue> $issues до 100 документов с причиной
     */
    public function __construct(
        #[OA\Property(type: 'string', format: 'date')]
        public string $from,
        #[OA\Property(type: 'string', format: 'date')]
        public string $date,
        public string $digest,
        public bool $matched,
        public int $total,
        public int $missing,
        public int $ready,
        public string $cost,
        public int $manualProfit,
        public int $manual,
        public string $manualAmount,
        public int $manualPartial,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashIssue::class)))]
        public array $manualIssues,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashIssue::class)))]
        public array $issues,
    ) {
    }
}
