<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Предпросмотр шаблона: ничего не записано. */
#[OA\Schema(required: ['digest', 'ready', 'transfers', 'missing', 'posted', 'outside', 'inflow', 'outflow', 'openings', 'effects', 'issues', 'negative'])]
final readonly class BalanceCashPresetPreview
{
    /**
     * @param string $digest присылается при применении
     * @param int $missing осталось на разборе
     * @param string $inflow поступления без переводов
     * @param list<BalanceCashPresetOpening> $openings
     * @param list<BalanceCashPresetEffect> $effects
     * @param list<BalanceCashIssue> $issues
     * @param list<BalanceCashPresetNegative> $negative разрешение присылается в `allowNegative` при применении
     */
    public function __construct(
        public string $digest,
        public int $ready,
        public int $transfers,
        public int $missing,
        public int $posted,
        public int $outside,
        public string $inflow,
        public string $outflow,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashPresetOpening::class)))]
        public array $openings,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashPresetEffect::class)))]
        public array $effects,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashIssue::class)))]
        public array $issues,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashPresetNegative::class)))]
        public array $negative,
    ) {
    }
}
