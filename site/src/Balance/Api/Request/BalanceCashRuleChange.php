<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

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
        #[Assert\Regex(pattern: '/^(?:money|category|party):[a-z0-9:-]+$/D', message: 'Проверьте правило.')]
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
        return array_map(static fn (self $change): string => $change->accountId ?? '', array_column($changes, null, 'key'));
    }
}
