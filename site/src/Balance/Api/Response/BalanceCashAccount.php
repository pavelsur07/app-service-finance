<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use App\Balance\Application\CashPostingSettings;
use OpenApi\Attributes as OA;

/**
 * Счёт баланса, доступный для проводок ДДС.
 *
 * @phpstan-import-type Choices from CashPostingSettings
 */
#[OA\Schema(required: ['id', 'name', 'article', 'code', 'side', 'use', 'marketplace'])]
final readonly class BalanceCashAccount
{
    /**
     * @param list<array{id:string,name:string}> $articlePath
     * @param string $article путь статьи
     * @param string $use `money` — денежный счёт, `counter` — счёт расчётов
     * @param bool $marketplace счёт площадки: на всю статью не назначается
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $article,
        public string $code,
        #[OA\Property(type: 'string', enum: ['asset', 'passive'])]
        public string $side,
        #[OA\Property(type: 'string', enum: ['money', 'counter'])]
        public string $use,
        public bool $marketplace,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['id', 'name'], properties: [new OA\Property(property: 'id', type: 'string'), new OA\Property(property: 'name', type: 'string')], type: 'object'))]
        public array $articlePath = [],
    ) {
    }

    /**
     * @param Choices $choices
     *
     * @return list<self>
     */
    public static function listOf(array $choices): array
    {
        $rows = [];
        foreach ($choices as $use => $accounts) {
            foreach ($accounts as $account) {
                $rows[] = new self($account->id, $account->name, $account->articlePath, $account->code, $account->isAsset ? 'asset' : 'passive', $use, in_array($account->code, CashPostingSettings::MARKETPLACES, true), $account->articles);
            }
        }

        return $rows;
    }
}
