<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use App\Balance\Exception\BalanceLedgerException;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** Изменение одного правила. */
#[OA\Schema(required: ['key', 'accountId'])]
final readonly class BalanceCashRuleChange
{
    /**
     * @param string|null $accountId счёт, `create` — создать отдельный, null — убрать
     */
    public function __construct(
        #[Assert\Regex(pattern: '/^(?:money|category|party|accrual):[a-z0-9_:-]+$/D', message: 'Проверьте правило.')]
        public string $key,
        public ?string $accountId,
    ) {
    }

    /**
     * @param list<self> $changes
     *
     * @return array<string, string>
     */
    public static function map(array $changes): array
    {
        $map = [];
        foreach ($changes as $change) {
            if (isset($map[$change->key])) {
                throw new BalanceLedgerException('Одно правило указано дважды.');
            }
            $map[$change->key] = $change->accountId ?? '';
        }

        return $map;
    }
}
