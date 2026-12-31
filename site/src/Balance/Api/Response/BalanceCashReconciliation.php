<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Вкладка «Сверка»: расчёт без записи. */
#[OA\Schema(required: ['date', 'digest', 'matched', 'openingOk', 'manual', 'total', 'missing', 'outside', 'unassigned', 'failed', 'processing', 'ready', 'batch', 'replace', 'accounts', 'exchanges', 'issues'])]
final readonly class BalanceCashReconciliation
{
    /**
     * @param string $digest присылается при передаче
     * @param bool $matched остатки и проводки сверены
     * @param bool $openingOk остатки на начало учёта совпали
     * @param bool $manual на денежных счетах есть ручные движения
     * @param int $outside операций вне валюты или периода счёта
     * @param int $unassigned без счёта
     * @param int $failed с ошибкой
     * @param int $processing в обработке
     * @param int $ready можно передать
     * @param int $batch столько передаст один запрос
     * @param int $replace из них со сторно прежнего документа
     * @param list<BalanceCashReconciledAccount> $accounts
     * @param list<BalanceCashExchange> $exchanges
     * @param list<BalanceCashIssue> $issues
     */
    public function __construct(
        #[OA\Property(type: 'string', format: 'date')]
        public string $date,
        public string $digest,
        public bool $matched,
        public bool $openingOk,
        public bool $manual,
        public int $total,
        public int $missing,
        public int $outside,
        public int $unassigned,
        public int $failed,
        public int $processing,
        public int $ready,
        public int $batch,
        public int $replace,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashReconciledAccount::class)))]
        public array $accounts,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashExchange::class)))]
        public array $exchanges,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashIssue::class)))]
        public array $issues,
    ) {
    }
}
